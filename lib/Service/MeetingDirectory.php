<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAssistant\Service;

use OCP\IURLGenerator;
use OCP\IUserManager;

/**
 * One view of "a meeting", whatever made its link: AssisTalk, a calendar event, or Talk alone.
 */
class MeetingDirectory {
	public function __construct(
		private MeetingService $meetings,
		private CalendarLinks $calendarLinks,
		private TalkRooms $rooms,
		private IUserManager $userManager,
		private IURLGenerator $urlGenerator,
	) {
	}

	/**
	 * What a guest may see before joining: AssisTalk's own record, else the calendar event the
	 * link came from (public events only), else the Talk conversation name and owner.
	 *
	 * @return array{title: string, organizer: ?string, start: ?int, end: ?int}|null
	 */
	public function describe(string $token): ?array {
		$own = $this->meetings->findPublic($token);
		if ($own !== null) {
			return $own;
		}
		$room = $this->rooms->find($token);
		if ($room === null || $room['type'] !== TalkRooms::TYPE_PUBLIC) {
			return null;
		}
		$event = $this->calendarLinks->bestFor($token);
		$title = $event['title'] ?? null;
		if ($title === null || $title === '') {
			$title = $room['name'];
		}
		if ($title === '') {
			return null;
		}
		$organizer = $event !== null
			? $this->userManager->getDisplayName($event['owner'])
			: $this->rooms->ownerName($room['id']);
		return ['title' => $title, 'organizer' => $organizer, 'start' => $event['start'] ?? null, 'end' => $event['end'] ?? null];
	}

	public function guestUrl(string $token): string {
		return $this->urlGenerator->linkToRouteAbsolute('talk_assistant.public.prejoin', ['token' => $token]);
	}

	/**
	 * The signed-in user's meetings for the Meetings page: created here or found in their calendars,
	 * still to come, recurring, or permanent; only public conversations that still exist.
	 *
	 * @return list<array{token: string, title: string, start: ?int, end: ?int, recurring: bool, source: string, url: string}>
	 */
	public function upcoming(string $uid): array {
		$since = time() - 3 * 3600; // a meeting that started a moment ago still shows
		$byToken = [];
		foreach ($this->meetings->listFor($uid) as $m) {
			$room = $this->rooms->find($m['token']);
			if ($room === null || $room['type'] !== TalkRooms::TYPE_PUBLIC) {
				continue;
			}
			$permanent = $room['objectType'] === '';
			$keep = $m['start'] !== null ? ($m['end'] ?? $m['start']) >= $since : ($permanent || $m['createdAt'] >= $since);
			if ($keep) {
				$byToken[$m['token']] = ['token' => $m['token'], 'title' => $m['title'], 'start' => $m['start'], 'end' => $m['end'], 'recurring' => $permanent, 'source' => 'assistalk'];
			}
		}
		foreach ($this->calendarLinks->upcomingFor($uid, $since) as $e) {
			if (isset($byToken[$e['token']]) && $byToken[$e['token']]['start'] !== null) {
				continue;
			}
			$room = $this->rooms->find($e['token']);
			if ($room === null || $room['type'] !== TalkRooms::TYPE_PUBLIC) {
				continue;
			}
			$byToken[$e['token']] = [
				'token' => $e['token'],
				'title' => $e['title'] ?? $room['name'],
				'start' => $e['start'],
				'end' => $e['end'],
				'recurring' => $e['recurring'],
				'source' => 'calendar',
			];
		}
		$list = array_values($byToken);
		usort($list, static fn (array $a, array $b): int => [$a['start'] === null, $a['start']] <=> [$b['start'] === null, $b['start']]);
		return array_map(fn (array $m): array => $m + ['url' => $this->guestUrl($m['token'])], array_slice($list, 0, 30));
	}

	/** Only the conversation's owner or moderators prepare invitations for it. */
	public function canInvite(string $uid, string $token): bool {
		$room = $this->rooms->find($token);
		return $room !== null && $room['type'] === TalkRooms::TYPE_PUBLIC && $this->rooms->isHost($room['id'], $uid);
	}
}
