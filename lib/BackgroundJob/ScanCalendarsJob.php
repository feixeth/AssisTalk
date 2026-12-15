<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAssistant\BackgroundJob;

use OCA\TalkAssistant\Service\CalendarLinks;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;

/** One-off scan of existing events, queued at install/upgrade (see Migration\QueueCalendarScan). */
class ScanCalendarsJob extends QueuedJob {
	public function __construct(
		ITimeFactory $time,
		private CalendarLinks $links,
	) {
		parent::__construct($time);
	}

	protected function run($argument): void {
		$this->links->scanAll();
	}
}
