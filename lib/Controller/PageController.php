<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAssistant\Controller;

use OCA\TalkAssistant\AppInfo\Application;
use OCA\TalkAssistant\Service\MeetingService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IRequest;
use OCP\Util;

class PageController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private MeetingService $meetings,
		private IInitialState $initialState,
	) {
		parent::__construct($appName, $request);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/')]
	public function index(): TemplateResponse {
		$this->initialState->provideInitialState('home', [
			'canCreate' => $this->meetings->canCreate(),
			'talkAvailable' => $this->meetings->isAvailable(),
		]);
		Util::addScript(Application::APP_ID, Application::APP_ID . '-home');
		Util::addStyle(Application::APP_ID, Application::APP_ID . '-home');
		return new TemplateResponse(Application::APP_ID, 'home');
	}
}
