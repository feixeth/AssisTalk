<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAssistant\Command;

use OCA\TalkAssistant\Service\CalendarLinks;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** occ talk_assistant:scan-calendars — find Talk links in existing events (also run once after install). */
class ScanCalendars extends Command {
	public function __construct(
		private CalendarLinks $links,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('talk_assistant:scan-calendars')
			->setDescription('Find public Talk links in existing calendar events, so guests opening them get the guided path');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$count = $this->links->scanAll();
		$output->writeln("Calendar events with a Talk link: $count");
		return self::SUCCESS;
	}
}
