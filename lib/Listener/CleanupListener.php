<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAssistant\Listener;

use OCA\TalkAssistant\Service\CalendarLinks;
use OCA\TalkAssistant\Service\MeetingService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserDeletedEvent;

/**
 * Keeps the meetings table in step with Talk and with user accounts.
 * Talk's RoomDeletedEvent (OCA\Talk\Events, documented for other apps, same in Talk 18-25) is
 * matched by name so this app still loads when Talk is missing or renames its classes.
 *
 * @template-implements IEventListener<Event>
 */
class CleanupListener implements IEventListener {
	public const TALK_ROOM_DELETED = 'OCA\\Talk\\Events\\RoomDeletedEvent';

	public function __construct(
		private MeetingService $meetings,
		private CalendarLinks $calendarLinks,
	) {
	}

	public function handle(Event $event): void {
		if ($event instanceof UserDeletedEvent) {
			$this->meetings->forgetUser($event->getUser()->getUID());
			$this->calendarLinks->forgetUser($event->getUser()->getUID());
			return;
		}
		if (is_a($event, self::TALK_ROOM_DELETED) && method_exists($event, 'getRoom')) {
			$room = $event->getRoom();
			if (is_object($room) && method_exists($room, 'getToken')) {
				$this->meetings->forgetRoom((string)$room->getToken());
				$this->calendarLinks->forgetToken((string)$room->getToken());
			}
		}
	}
}
