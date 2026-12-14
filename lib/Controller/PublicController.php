<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAssistant\Controller;

use OCA\TalkAssistant\AppInfo\Application;
use OCA\TalkAssistant\Service\MeetingService;
use OCA\TalkAssistant\Service\TalkRooms;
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
			'meeting' => $valid ? ($this->meetings->findPublic($token) ?? $this->fromTalk($token)) : null,
			'instanceName' => $this->defaults->getName(),
		]);
		Util::addScript(Application::APP_ID, Application::APP_ID . '-prejoin');
		Util::addStyle(Application::APP_ID, Application::APP_ID . '-prejoin');
		return new TemplateResponse(Application::APP_ID, 'prejoin', [], TemplateResponse::RENDER_AS_BASE);
	}

	/**
	 * A public meeting not created here (e.g. from the Calendar): its Talk name and owner.
	 * Anyone with the link can join and see them anyway; private conversations show nothing.
	 *
	 * @return array{title: string, organizer: ?string, start: null, end: null}|null
	 */
	private function fromTalk(string $token): ?array {
		$room = $this->rooms->find($token);
		if ($room === null || $room['type'] !== TalkRooms::TYPE_PUBLIC || $room['name'] === '') {
			return null;
		}
		return ['title' => $room['name'], 'organizer' => $this->rooms->ownerName($room['id']), 'start' => null, 'end' => null];
	}
}
