<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAssistant\Exception;

/** Thrown by GuestRedirectMiddleware to turn Talk's page into a redirect. */
class GuestRedirectException extends \Exception {
	public function __construct(
		public readonly string $token,
	) {
		parent::__construct('talk_assistant guest redirect');
	}
}
