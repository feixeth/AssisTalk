<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAssistant\Service;

use OCA\TalkAssistant\AppInfo\Application;
use OCP\IConfig;

/**
 * Which plain Talk links (/call/{token}) send guests through the guided path first.
 * Default mode: Talk "event" rooms (Calendar, AssisTalk) and instant meetings, plus any public
 * conversation linked from a calendar event or created with AssisTalk.
 */
class GuestRedirect {
	public const KEY = 'guest_redirect';
	/** Meetings: Calendar, AssisTalk and Talk's own instant meetings (default). */
	public const MODE_MEETINGS = 'meetings';
	/** Every public conversation (not file or password-share conversations). */
	public const MODE_ALL = 'all';
	/** Only AssisTalk links. */
	public const MODE_OFF = 'off';
	public const MODES = [self::MODE_MEETINGS, self::MODE_ALL, self::MODE_OFF];

	private const MEETING_TYPES = ['event', 'instant_meeting'];
	private const ALL_TYPES = ['', 'event', 'instant_meeting'];

	public function __construct(
		private IConfig $config,
		private TalkRooms $rooms,
		private MeetingService $meetings,
		private CalendarLinks $calendarLinks,
	) {
	}

	public function mode(): string {
		$mode = $this->config->getAppValue(Application::APP_ID, self::KEY, self::MODE_MEETINGS);
		return in_array($mode, self::MODES, true) ? $mode : self::MODE_MEETINGS;
	}

	public function setMode(string $mode): void {
		if (!in_array($mode, self::MODES, true)) {
			throw new \InvalidArgumentException('Unknown mode');
		}
		$this->config->setAppValue(Application::APP_ID, self::KEY, $mode);
	}

	public function appliesTo(string $token): bool {
		$mode = $this->mode();
		if ($mode === self::MODE_OFF || preg_match('/^[a-z0-9]{4,30}$/', $token) !== 1) {
			return false;
		}
		$room = $this->rooms->find($token);
		if ($room === null || $room['type'] !== TalkRooms::TYPE_PUBLIC) {
			return false;
		}
		if (in_array($room['objectType'], $mode === self::MODE_ALL ? self::ALL_TYPES : self::MEETING_TYPES, true)) {
			return true;
		}
		// Ordinary public conversations used as meetings: linked from a calendar event (existing
		// conversation picked in the Calendar, Talk's "Schedule a meeting", a pasted link), or
		// created here with a permanent link.
		return $this->calendarLinks->isKnown($token) || $this->meetings->findPublic($token) !== null;
	}
}
