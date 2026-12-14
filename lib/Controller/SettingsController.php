<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAssistant\Controller;

use OCA\TalkAssistant\Service\GuestRedirect;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/** Admin only (no NoAdminRequired attribute). */
class SettingsController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private GuestRedirect $redirect,
	) {
		parent::__construct($appName, $request);
	}

	#[FrontpageRoute(verb: 'PUT', url: '/api/settings')]
	public function update(string $guestRedirect): JSONResponse {
		if (!in_array($guestRedirect, GuestRedirect::MODES, true)) {
			return new JSONResponse(['error' => 'invalid'], Http::STATUS_BAD_REQUEST);
		}
		$this->redirect->setMode($guestRedirect);
		return new JSONResponse(['guestRedirect' => $guestRedirect]);
	}
}
