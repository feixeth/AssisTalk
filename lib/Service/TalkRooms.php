<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAssistant\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * Read-only look into Talk's own tables, for what OCP\Talk\IBroker cannot tell
 * (it has no lookup by token). Columns used: talk_rooms.id/token/type/object_type/name,
 * talk_attendees.room_id/actor_type/actor_id/participant_type: unchanged from Talk 14 to 25.
 * presence() also reads talk_rooms.active_since/lobby_state and talk_sessions.attendee_id/in_call/last_ping.
 * Every method fails closed: any error means "unknown", and callers then leave Talk alone.
 */
class TalkRooms {
	public const TYPE_PUBLIC = 3;
	private const OWNER = 1;
	/** Owner, moderator, guest moderator: the people hosting the meeting */
	private const HOSTS = [1, 2, 6];
	/** Talk pings every 30 s while the page is open; older sessions are leftovers */
	private const PING_TIMEOUT = 90;

	/** @var array<string, array{id: int, type: int, objectType: string, name: string}|null> */
	private array $cache = [];

	public function __construct(
		private IDBConnection $db,
		private IUserManager $userManager,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @return array{id: int, type: int, objectType: string, name: string}|null
	 */
	public function find(string $token): ?array {
		if (array_key_exists($token, $this->cache)) {
			return $this->cache[$token];
		}
		$room = null;
		try {
			$query = $this->db->getQueryBuilder();
			$query->select('id', 'type', 'object_type', 'name')
				->from('talk_rooms')
				->where($query->expr()->eq('token', $query->createNamedParameter($token)))
				->setMaxResults(1);
			$result = $query->executeQuery();
			$row = $result->fetch();
			$result->closeCursor();
			if ($row !== false) {
				$room = [
					'id' => (int)$row['id'],
					'type' => (int)$row['type'],
					'objectType' => (string)($row['object_type'] ?? ''),
					'name' => (string)($row['name'] ?? ''),
				];
			}
		} catch (\Throwable $e) {
			$this->logger->warning('talk_assistant: could not read Talk rooms', ['exception' => $e]);
		}
		return $this->cache[$token] = $room;
	}

	/** Display name of the conversation owner (who created it, e.g. from the Calendar), if a user. */
	public function ownerName(int $roomId): ?string {
		try {
			$query = $this->db->getQueryBuilder();
			$query->select('actor_id')
				->from('talk_attendees')
				->where($query->expr()->eq('room_id', $query->createNamedParameter($roomId)))
				->andWhere($query->expr()->eq('actor_type', $query->createNamedParameter('users')))
				->andWhere($query->expr()->eq('participant_type', $query->createNamedParameter(self::OWNER)))
				->setMaxResults(1);
			$result = $query->executeQuery();
			$uid = $result->fetchOne();
			$result->closeCursor();
			return $uid !== false ? $this->userManager->getDisplayName((string)$uid) : null;
		} catch (\Throwable $e) {
			$this->logger->warning('talk_assistant: could not read Talk attendees', ['exception' => $e]);
			return null;
		}
	}

	/** Owner or moderator of the conversation (Talk attendee types 1, 2). */
	public function isHost(int $roomId, string $uid): bool {
		try {
			$query = $this->db->getQueryBuilder();
			$query->select('id')
				->from('talk_attendees')
				->where($query->expr()->eq('room_id', $query->createNamedParameter($roomId)))
				->andWhere($query->expr()->eq('actor_type', $query->createNamedParameter('users')))
				->andWhere($query->expr()->eq('actor_id', $query->createNamedParameter($uid)))
				->andWhere($query->expr()->in('participant_type', $query->createNamedParameter([1, 2], IQueryBuilder::PARAM_INT_ARRAY)))
				->setMaxResults(1);
			$result = $query->executeQuery();
			$found = $result->fetchOne() !== false;
			$result->closeCursor();
			return $found;
		} catch (\Throwable $e) {
			$this->logger->warning('talk_assistant: could not read Talk attendees', ['exception' => $e]);
			return false;
		}
	}

	/**
	 * Who is in the call right now, for a public conversation, read without joining it.
	 * Host names only (owner and moderators: the organizer side); other participants are counted.
	 * Anyone with the link sees all of this in Talk once they join.
	 *
	 * @return array{active: bool, hosts: list<string>, others: int, lobby: bool}|null null when unknown
	 */
	public function presence(string $token): ?array {
		$room = $this->find($token);
		if ($room === null || $room['type'] !== self::TYPE_PUBLIC) {
			return null;
		}
		try {
			$query = $this->db->getQueryBuilder();
			$query->select('active_since', 'lobby_state')
				->from('talk_rooms')
				->where($query->expr()->eq('id', $query->createNamedParameter($room['id'])));
			$result = $query->executeQuery();
			$row = $result->fetch();
			$result->closeCursor();
			if ($row === false) {
				return null;
			}

			$query = $this->db->getQueryBuilder();
			$query->selectDistinct(['a.id', 'a.actor_type', 'a.actor_id', 'a.display_name', 'a.participant_type'])
				->from('talk_sessions', 's')
				->innerJoin('s', 'talk_attendees', 'a', $query->expr()->eq('s.attendee_id', 'a.id'))
				->where($query->expr()->eq('a.room_id', $query->createNamedParameter($room['id'])))
				->andWhere($query->expr()->gt('s.in_call', $query->createNamedParameter(0)))
				->andWhere($query->expr()->gt('s.last_ping', $query->createNamedParameter(time() - self::PING_TIMEOUT)));
			$result = $query->executeQuery();
			$hosts = [];
			$others = 0;
			while ($attendee = $result->fetch()) {
				if (in_array((int)$attendee['participant_type'], self::HOSTS, true)) {
					$name = $attendee['actor_type'] === 'users'
						? $this->userManager->getDisplayName((string)$attendee['actor_id'])
						: (string)$attendee['display_name'];
					if ($name !== null && $name !== '' && count($hosts) < 3) {
						$hosts[] = $name;
						continue;
					}
				}
				$others++;
			}
			$result->closeCursor();
			return [
				// someone is really in the call (pinged in the last 90 s); active_since alone can stay set
				// after everyone left without hanging up (closed tab, lost connection)
				'active' => $hosts !== [] || $others > 0,
				'hosts' => $hosts,
				'others' => $others,
				'lobby' => (int)$row['lobby_state'] === 1,
			];
		} catch (\Throwable $e) {
			$this->logger->warning('talk_assistant: could not read Talk call state', ['exception' => $e]);
			return null;
		}
	}
}
