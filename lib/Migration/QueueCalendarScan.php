<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAssistant\Migration;

use OCA\TalkAssistant\BackgroundJob\ScanCalendarsJob;
use OCP\BackgroundJob\IJobList;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/** After install or upgrade: scan existing events in the background (cron), not during the upgrade. */
class QueueCalendarScan implements IRepairStep {
	public function __construct(
		private IJobList $jobList,
	) {
	}

	public function getName(): string {
		return 'Queue a scan of calendar events for Talk links';
	}

	public function run(IOutput $output): void {
		$this->jobList->add(ScanCalendarsJob::class);
	}
}
