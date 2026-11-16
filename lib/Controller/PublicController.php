<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\QuickMeet\Controller;

use OCA\QuickMeet\AppInfo\Application;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\Util;

class PublicController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private IUserSession $userSession,
		private IInitialState $initialState,
	) {
		parent::__construct($appName, $request);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 30, period: 60)]
	#[FrontpageRoute(verb: 'GET', url: '/m/{token}')]
	public function prejoin(string $token): TemplateResponse {
		$user = $this->userSession->getUser();
		$this->initialState->provideInitialState('prejoin', [
			// Same format Talk accepts; existence is checked client-side (no broker lookup by token).
			'token' => preg_match('/^[a-z0-9]{4,30}$/', $token) === 1 ? $token : null,
			'userDisplayName' => $user?->getDisplayName(),
		]);
		Util::addScript(Application::APP_ID, Application::APP_ID . '-prejoin');
		Util::addStyle(Application::APP_ID, Application::APP_ID . '-prejoin');
		return new TemplateResponse(Application::APP_ID, 'prejoin', [], TemplateResponse::RENDER_AS_BASE);
	}
}
