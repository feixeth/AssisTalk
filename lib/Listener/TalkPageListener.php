<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAssistant\Listener;

use OCA\TalkAssistant\AppInfo\Application;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Util;

/**
 * Loads the small TalkAssistant helper on Talk's pages. The script does nothing
 * unless TalkAssistant's pre-join page left a one-shot flag for that conversation.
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
