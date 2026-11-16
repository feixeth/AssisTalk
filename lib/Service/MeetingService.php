<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\QuickMeet\Service;

use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\Talk\IBroker;

/**
 * All Talk-specific server code lives here.
 */
class MeetingService {
	public function __construct(
		private IBroker $broker,
		private IL10N $l10n,
		private IURLGenerator $urlGenerator,
	) {
	}

	public function isAvailable(): bool {
		return $this->broker->hasBackend();
	}

	/**
	 * @return array{token: string, url: string, name: string}
	 */
	public function create(IUser $owner): array {
		$name = $this->l10n->t('%s\'s meeting', [$owner->getDisplayName()]);
		$options = $this->broker->newConversationOptions()->setPublic();
		// Marks the room as an event so Talk expires it (retention_event_rooms, default 28 days of inactivity).
		// Available since NC 32.0.9 / 33.0.3 / 34.0.0.
		if (method_exists($options, 'setMeetingDate')) {
			$now = new \DateTimeImmutable();
			$options = $options->setMeetingDate($now, $now);
		}
		$token = $this->broker->createConversation($name, [$owner], $options)->getId();

		return [
			'token' => $token,
			'url' => $this->urlGenerator->linkToRouteAbsolute('quickmeet.public.prejoin', ['token' => $token]),
			'name' => $name,
		];
	}
}
