<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAssistant\Settings;

use OCA\TalkAssistant\AppInfo\Application;
use OCA\TalkAssistant\Service\Branding;
use OCA\TalkAssistant\Service\GuestRedirect;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\Settings\ISettings;
use OCP\Util;

/** Shown in Administration > Talk, under Talk's own settings. */
class Admin implements ISettings {
	public function __construct(
		private GuestRedirect $redirect,
		private IInitialState $initialState,
		private Branding $branding,
	) {
	}

	public function getForm(): TemplateResponse {
		$this->initialState->provideInitialState('admin', ['mode' => $this->redirect->mode(), 'branding' => $this->branding->forAdmin()]);
		Util::addScript(Application::APP_ID, Application::APP_ID . '-admin');
		Util::addStyle(Application::APP_ID, Application::APP_ID . '-admin');
		return new TemplateResponse(Application::APP_ID, 'admin');
	}

	public function getSection(): string {
		return 'talk';
	}

	public function getPriority(): int {
		return 95;
	}
}
