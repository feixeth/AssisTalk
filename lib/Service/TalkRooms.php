<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAssistant\Service;

use OCP\IDBConnection;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * Read-only look into Talk's own tables, for what OCP\Talk\IBroker cannot tell
 * (it has no lookup by token). Columns used: talk_rooms.id/token/type/object_type/name,
 * talk_attendees.room_id/actor_type/actor_id/participant_type: unchanged from Talk 14 to 25.
 * Every method fails closed: any error means "unknown", and callers then leave Talk alone.
 */
class TalkRooms {
	public const TYPE_PUBLIC = 3;
	private const OWNER = 1;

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
}
