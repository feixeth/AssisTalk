<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAssistant\Listener;

use OCA\TalkAssistant\Service\CalendarLinks;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;

/**
 * Watches calendar objects for public Talk links (see CalendarLinks). Events are matched by class
 * name: OCP\Calendar\Events on NC 32+, the same classes in OCA\DAV\Events on NC 30-31; both have
 * getCalendarId(), getCalendarData() and getObjectData(). Never throws: a calendar write must
 * not fail because of this app.
 *
 * @template-implements IEventListener<Event>
 */
class CalendarListener implements IEventListener {
	private const NAMESPACES = ['OCP\\Calendar\\Events\\', 'OCA\\DAV\\Events\\'];
	private const SYNC = ['CalendarObjectCreatedEvent', 'CalendarObjectUpdatedEvent', 'CalendarObjectRestoredEvent'];
	private const FORGET = ['CalendarObjectDeletedEvent', 'CalendarObjectMovedToTrashEvent'];
	private const MOVED = 'CalendarObjectMovedEvent';

	public function __construct(
		private CalendarLinks $links,
		private LoggerInterface $logger,
	) {
	}

	/** @return list<string> every event class name to register */
	public static function events(): array {
		$names = [];
		foreach (self::NAMESPACES as $namespace) {
			foreach ([...self::SYNC, ...self::FORGET, self::MOVED] as $short) {
				$names[] = $namespace . $short;
			}
		}
		return $names;
	}

	public function handle(Event $event): void {
		try {
			$short = substr(strrchr($event::class, '\\') ?: '', 1);
			$object = method_exists($event, 'getObjectData') ? $event->getObjectData() : [];
			$uri = (string)($object['uri'] ?? '');
			if ($uri === '') {
				return;
			}
			if ($short === self::MOVED) {
				$this->links->forgetObject($event->getSourceCalendarId(), $uri);
				$this->sync($event->getTargetCalendarId(), $uri, $object, $event->getTargetCalendarData());
			} elseif (in_array($short, self::FORGET, true)) {
				$this->links->forgetObject($event->getCalendarId(), $uri);
			} elseif (in_array($short, self::SYNC, true)) {
				$this->sync($event->getCalendarId(), $uri, $object, $event->getCalendarData());
			}
		} catch (\Throwable $e) {
			$this->logger->warning('talk_assistant: could not read a calendar change', ['exception' => $e]);
		}
	}

	private function sync(int $calendarId, string $uri, array $object, array $calendar): void {
		$data = $object['calendardata'] ?? '';
		if (is_resource($data)) {
			$data = stream_get_contents($data);
		}
		$this->links->sync($calendarId, $uri, (string)$data, (string)($calendar['principaluri'] ?? ''));
	}
}
