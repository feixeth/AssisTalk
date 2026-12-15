<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAssistant\AppInfo;

use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCA\TalkAssistant\Listener\CalendarListener;
use OCA\TalkAssistant\Listener\CleanupListener;
use OCA\TalkAssistant\Listener\TalkPageListener;
use OCA\TalkAssistant\Middleware\GuestRedirectMiddleware;
use OCP\User\Events\UserDeletedEvent;

class Application extends App implements IBootstrap {
	public const APP_ID = 'talk_assistant';

	public function __construct() {
		parent::__construct(self::APP_ID);
	}

	public function register(IRegistrationContext $context): void {
		$context->registerEventListener(BeforeTemplateRenderedEvent::class, TalkPageListener::class);
		$context->registerEventListener(UserDeletedEvent::class, CleanupListener::class);
		$context->registerEventListener(CleanupListener::TALK_ROOM_DELETED, CleanupListener::class);
		foreach (CalendarListener::events() as $calendarEvent) {
			$context->registerEventListener($calendarEvent, CalendarListener::class);
		}
		// Global (second argument): it has to see Talk's own /call/{token} page.
		$context->registerMiddleware(GuestRedirectMiddleware::class, true);
	}

	public function boot(IBootContext $context): void {
	}
}
