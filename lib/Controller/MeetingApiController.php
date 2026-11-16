<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAssistant\Controller;

use OCA\TalkAssistant\Service\MeetingService;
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

	/**
	 * @param string $title optional meeting title shown to guests
	 * @param int|null $start optional start, Unix seconds
	 * @param int|null $end optional end, Unix seconds
	 * @param bool $permanent keep the link working (no Talk "event" room, never expires)
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 3600)]
	#[FrontpageRoute(verb: 'POST', url: '/api/meetings')]
	public function create(string $title = '', ?int $start = null, ?int $end = null, bool $permanent = false): JSONResponse {
		if (!$this->meetings->isAvailable()) {
			return new JSONResponse(['error' => 'talk_unavailable'], Http::STATUS_SERVICE_UNAVAILABLE);
		}
		if (!$this->meetings->canCreate()) {
			return new JSONResponse(['error' => 'not_allowed'], Http::STATUS_FORBIDDEN);
		}
		$toDate = static fn (?int $ts) => $ts !== null && $ts > 0 ? (new \DateTimeImmutable())->setTimestamp($ts) : null;
		return new JSONResponse(
			$this->meetings->create($this->userSession->getUser(), $title, $toDate($start), $toDate($end), $permanent),
			Http::STATUS_CREATED,
		);
	}
}
