<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAssistant\Controller;

use OCA\TalkAssistant\AppInfo\Application;
use OCA\TalkAssistant\Service\MeetingService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\Defaults;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\Util;

class PublicController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private IUserSession $userSession,
		private IInitialState $initialState,
		private MeetingService $meetings,
		private Defaults $defaults,
	) {
		parent::__construct($appName, $request);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 30, period: 60)]
	#[FrontpageRoute(verb: 'GET', url: '/m/{token}')]
	public function prejoin(string $token): TemplateResponse {
		$user = $this->userSession->getUser();
		// Same format Talk accepts; existence is checked client-side (no broker lookup by token).
		$valid = preg_match('/^[a-z0-9]{4,30}$/', $token) === 1;
		$this->initialState->provideInitialState('prejoin', [
			'token' => $valid ? $token : null,
			'userDisplayName' => $user?->getDisplayName(),
			'meeting' => $valid ? $this->meetings->findPublic($token) : null,
			'instanceName' => $this->defaults->getName(),
		]);
		Util::addScript(Application::APP_ID, Application::APP_ID . '-prejoin');
		Util::addStyle(Application::APP_ID, Application::APP_ID . '-prejoin');
		return new TemplateResponse(Application::APP_ID, 'prejoin', [], TemplateResponse::RENDER_AS_BASE);
	}
}
