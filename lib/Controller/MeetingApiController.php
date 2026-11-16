<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\QuickMeet\Controller;

use OCA\QuickMeet\Service\MeetingService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

class MeetingApiController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private MeetingService $meetings,
		private IUserSession $userSession,
	) {
		parent::__construct($appName, $request);
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 3600)]
	#[FrontpageRoute(verb: 'POST', url: '/api/meetings')]
	public function create(): JSONResponse {
		if (!$this->meetings->isAvailable()) {
			return new JSONResponse(['error' => 'talk_unavailable'], Http::STATUS_SERVICE_UNAVAILABLE);
		}
		return new JSONResponse($this->meetings->create($this->userSession->getUser()), Http::STATUS_CREATED);
	}
}
