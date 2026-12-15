<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAssistant\Service;

use OCP\IDBConnection;
use Psr\Log\LoggerInterface;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\Reader;

/**
 * Public Talk links found in calendar events, wherever they were put: the Calendar's "Talk
 * conversation" button (new or existing conversation), Talk's "Schedule a meeting", appointment
 * bookings, a link pasted into an event from Thunderbird, Outlook or a phone.
 * Read-only for the events themselves: nothing is ever written to a calendar.
 */
class CalendarLinks {
	private const TABLE = 'talk_assistant_cal_links';
	/** …/call/{token} with or without index.php; Talk's token format */
	private const LINK = '~/call/([a-z0-9]{4,30})(?![a-z0-9])~';

	public function __construct(
		private IDBConnection $db,
		private TalkRooms $rooms,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Replace what we know about one calendar object.
	 *
	 * @param string $principalUri the calendar owner, e.g. principals/users/alice
	 */
	public function sync(int $calendarId, string $objectUri, string $calendarData, string $principalUri): void {
		$this->forgetObject($calendarId, $objectUri);
		if (!str_contains($calendarData, '/call/') || !str_starts_with($principalUri, 'principals/users/')) {
			return; // most events: nothing to parse
		}
		$owner = substr($principalUri, strlen('principals/users/'));
		try {
			$rows = $this->extract($calendarData);
		} catch (\Throwable $e) {
			$this->logger->info('talk_assistant: unreadable calendar object ' . $objectUri, ['exception' => $e]);
			return;
		}
		foreach ($rows as $row) {
			$room = $this->rooms->find($row['token']);
			if ($room === null || $room['type'] !== TalkRooms::TYPE_PUBLIC) {
				continue; // another server's link, a private conversation, or a deleted one
			}
			$query = $this->db->getQueryBuilder();
			$query->insert(self::TABLE)->values([
				'token' => $query->createNamedParameter($row['token']),
				'calendar_id' => $query->createNamedParameter($calendarId),
				'object_uri' => $query->createNamedParameter($objectUri),
				'owner_uid' => $query->createNamedParameter($owner),
				'title' => $query->createNamedParameter($row['title']),
				'starts_at' => $query->createNamedParameter($row['start']),
				'ends_at' => $query->createNamedParameter($row['end']),
				'recurring' => $query->createNamedParameter($row['recurring'] ? 1 : 0),
				'updated_at' => $query->createNamedParameter(time()),
			])->executeStatement();
		}
	}

	/**
	 * @return list<array{token: string, title: ?string, start: ?int, end: ?int, recurring: bool}>
	 */
	private function extract(string $calendarData): array {
		$calendar = Reader::read($calendarData, Reader::OPTION_FORGIVING);
		if (!$calendar instanceof VCalendar) {
			return [];
		}
		$found = [];
		foreach ($calendar->select('VEVENT') as $event) {
			/** @var VEvent $event */
			if (isset($event->{'RECURRENCE-ID'})) {
				continue; // an exception of a recurring event: the master is enough
			}
			$text = '';
			foreach (['LOCATION', 'DESCRIPTION', 'URL', 'X-ALT-DESC'] as $property) {
				foreach ($event->select($property) as $value) {
					$text .= ' ' . $value->getValue();
				}
			}
			if (!preg_match_all(self::LINK, $text, $matches)) {
				continue;
			}
			$class = strtoupper((string)($event->CLASS ?? 'PUBLIC'));
			$shown = $class === 'PUBLIC'; // private and confidential events: no title or time for guests
			$start = isset($event->DTSTART) ? $event->DTSTART->getDateTime()->getTimestamp() : null;
			$end = null;
			if (isset($event->DTEND)) {
				$end = $event->DTEND->getDateTime()->getTimestamp();
			} elseif ($start !== null && isset($event->DURATION)) {
				$end = $event->DTSTART->getDateTime()->add($event->DURATION->getDateInterval())->getTimestamp();
			}
			foreach (array_unique($matches[1]) as $token) {
				$found[] = [
					'token' => $token,
					'title' => $shown && isset($event->SUMMARY) ? mb_substr(trim((string)$event->SUMMARY), 0, 255) : null,
					'start' => $start,
					'end' => $end,
					'recurring' => isset($event->RRULE) || isset($event->RDATE),
				];
			}
		}
		return $found;
	}

	public function forgetObject(int $calendarId, string $objectUri): void {
		$query = $this->db->getQueryBuilder();
		$query->delete(self::TABLE)
			->where($query->expr()->eq('calendar_id', $query->createNamedParameter($calendarId)))
			->andWhere($query->expr()->eq('object_uri', $query->createNamedParameter($objectUri)))
			->executeStatement();
	}

	public function forgetUser(string $uid): void {
		$query = $this->db->getQueryBuilder();
		$query->delete(self::TABLE)
			->where($query->expr()->eq('owner_uid', $query->createNamedParameter($uid)))
			->executeStatement();
	}

	public function forgetToken(string $token): void {
		$query = $this->db->getQueryBuilder();
		$query->delete(self::TABLE)
			->where($query->expr()->eq('token', $query->createNamedParameter($token)))
			->executeStatement();
	}

	public function isKnown(string $token): bool {
		$query = $this->db->getQueryBuilder();
		$query->select('id')->from(self::TABLE)
			->where($query->expr()->eq('token', $query->createNamedParameter($token)))
			->setMaxResults(1);
		$result = $query->executeQuery();
		$known = $result->fetchOne() !== false;
		$result->closeCursor();
		return $known;
	}

	/**
	 * The event a guest most likely got the link from: the next one to come, else the latest.
	 * Private events only lend their owner, never their title or time.
	 *
	 * @return array{title: ?string, owner: string, start: ?int, end: ?int, recurring: bool}|null
	 */
	public function bestFor(string $token): ?array {
		$query = $this->db->getQueryBuilder();
		$query->select('title', 'owner_uid', 'starts_at', 'ends_at', 'recurring')->from(self::TABLE)
			->where($query->expr()->eq('token', $query->createNamedParameter($token)))
			->setMaxResults(50);
		$result = $query->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		if ($rows === []) {
			return null;
		}
		$now = time() - 3600;
		usort($rows, static function (array $a, array $b) use ($now): int {
			// upcoming first (soonest first), then past (latest first), then no date
			$rank = static fn (array $r): array => $r['starts_at'] === null
				? [2, 0]
				: ((int)$r['starts_at'] >= $now ? [0, (int)$r['starts_at']] : [1, -(int)$r['starts_at']]);
			return $rank($a) <=> $rank($b);
		});
		$row = $rows[0];
		$shown = $row['title'] !== null;
		return [
			'title' => $row['title'],
			'owner' => (string)$row['owner_uid'],
			'start' => $shown && $row['starts_at'] !== null && !$row['recurring'] ? (int)$row['starts_at'] : null,
			'end' => $shown && $row['ends_at'] !== null && !$row['recurring'] ? (int)$row['ends_at'] : null,
			'recurring' => (bool)$row['recurring'],
		];
	}

	/**
	 * A user's meetings from their calendars, for the Meetings page.
	 *
	 * @return list<array{token: string, title: ?string, start: ?int, end: ?int, recurring: bool}>
	 */
	public function upcomingFor(string $uid, int $since): array {
		$query = $this->db->getQueryBuilder();
		$query->select('token', 'title', 'starts_at', 'ends_at', 'recurring')->from(self::TABLE)
			->where($query->expr()->eq('owner_uid', $query->createNamedParameter($uid)))
			->andWhere($query->expr()->orX(
				$query->expr()->gte('starts_at', $query->createNamedParameter($since)),
				$query->expr()->eq('recurring', $query->createNamedParameter(1)),
			))
			->orderBy('starts_at', 'ASC')
			->setMaxResults(100);
		$result = $query->executeQuery();
		$out = [];
		while ($row = $result->fetch()) {
			$out[] = [
				'token' => (string)$row['token'],
				'title' => $row['title'] !== null ? (string)$row['title'] : null,
				'start' => $row['starts_at'] !== null ? (int)$row['starts_at'] : null,
				'end' => $row['ends_at'] !== null ? (int)$row['ends_at'] : null,
				'recurring' => (bool)$row['recurring'],
			];
		}
		$result->closeCursor();
		return $out;
	}

	/**
	 * All existing events, once (install or upgrade): events created before the app was there.
	 * Streams calendar objects and only parses those mentioning /call/.
	 *
	 * @return int calendar objects with a Talk link
	 */
	public function scanAll(): int {
		$query = $this->db->getQueryBuilder();
		$query->select('o.calendarid', 'o.uri', 'o.calendardata', 'c.principaluri')
			->from('calendarobjects', 'o')
			->innerJoin('o', 'calendars', 'c', $query->expr()->eq('o.calendarid', 'c.id'))
			->where($query->expr()->eq('o.calendartype', $query->createNamedParameter(0)))
			->andWhere($query->expr()->eq('o.componenttype', $query->createNamedParameter('VEVENT')))
			->andWhere($query->expr()->isNull('o.deleted_at'));
		$result = $query->executeQuery();
		$count = 0;
		while ($row = $result->fetch()) {
			$data = $row['calendardata'];
			if (is_resource($data)) {
				$data = stream_get_contents($data);
			}
			if (!is_string($data) || !str_contains($data, '/call/')) {
				continue;
			}
			$this->sync((int)$row['calendarid'], (string)$row['uri'], $data, (string)$row['principaluri']);
			$count++;
		}
		$result->closeCursor();
		return $count;
	}
}
