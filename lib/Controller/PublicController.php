<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAssistant\Controller;

use OCA\TalkAssistant\AppInfo\Application;
use OCA\TalkAssistant\Service\Branding;
use OCA\TalkAssistant\Service\MeetingDirectory;
use OCA\TalkAssistant\Service\TalkRooms;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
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
		private MeetingDirectory $directory,
		private Branding $branding,
		private TalkRooms $rooms,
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
			'meeting' => $valid ? $this->directory->describe($token) : null,
			'brand' => $this->branding->forGuests(),
			'mode' => 'join',
		]);
		Util::addScript(Application::APP_ID, Application::APP_ID . '-prejoin');
		Util::addStyle(Application::APP_ID, Application::APP_ID . '-prejoin');
		return new TemplateResponse(Application::APP_ID, 'prejoin', [], TemplateResponse::RENDER_AS_BASE);
	}

	/**
	 * "Test my microphone and camera" before the day: the same guided steps, without a meeting.
	 * Works for any meeting, so organizers can send one link to everyone.
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 30, period: 60)]
	#[FrontpageRoute(verb: 'GET', url: '/test')]
	public function test(): TemplateResponse {
		$this->initialState->provideInitialState('prejoin', [
			'token' => null,
			'userDisplayName' => null, // signed-in users get the guided test too
			'meeting' => null,
			'brand' => $this->branding->forGuests(),
			'mode' => 'test',
		]);
		Util::addScript(Application::APP_ID, Application::APP_ID . '-prejoin');
		Util::addStyle(Application::APP_ID, Application::APP_ID . '-prejoin');
		return new TemplateResponse(Application::APP_ID, 'prejoin', [], TemplateResponse::RENDER_AS_BASE);
	}

	/**
	 * Who is already in the call, polled by the guest page ("Ms Martin is waiting for you").
	 * Public conversations only; {"known": false} when Talk cannot tell.
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 20, period: 60)]
	#[FrontpageRoute(verb: 'GET', url: '/api/m/{token}/presence')]
	public function presence(string $token): JSONResponse {
		$presence = preg_match('/^[a-z0-9]{4,30}$/', $token) === 1 ? $this->rooms->presence($token) : null;
		$response = new JSONResponse($presence === null ? ['known' => false] : ['known' => true] + $presence);
		$response->cacheFor(0);
		return $response;
	}
}
