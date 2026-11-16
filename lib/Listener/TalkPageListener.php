<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\QuickMeet\Listener;

use OCA\QuickMeet\AppInfo\Application;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Util;

/**
 * Loads the small QuickMeet helper on Talk's pages. The script does nothing
 * unless QuickMeet's pre-join page left a one-shot flag for that conversation.
 *
 * @template-implements IEventListener<BeforeTemplateRenderedEvent>
 */
class TalkPageListener implements IEventListener {
	public function handle(Event $event): void {
		if ($event instanceof BeforeTemplateRenderedEvent && $event->getResponse()->getApp() === 'spreed') {
			Util::addScript(Application::APP_ID, Application::APP_ID . '-talk');
		}
	}
}
