<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAssistant\Middleware;

use OCA\TalkAssistant\Exception\GuestRedirectException;
use OCA\TalkAssistant\Service\GuestRedirect;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Middleware;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;

/**
 * Global middleware (NC 26+): a guest opening a plain Talk meeting link, such as the one the
 * Calendar puts in an event, goes through the guided path first. Only Talk's
 * PageController::showCall (GET /call/{token}) is touched; signed-in users, Talk's recording
 * page, password forms and our own hand-off (?assistalk=1) are left alone.
 */
class GuestRedirectMiddleware extends Middleware {
	public const PARAM = 'assistalk';
	private const TALK_PAGE = 'OCA\\Talk\\Controller\\PageController';

	public function __construct(
		private IRequest $request,
		private IUserSession $userSession,
		private GuestRedirect $policy,
		private IURLGenerator $urlGenerator,
	) {
	}

	public function beforeController($controller, $methodName): void {
		if ($methodName !== 'showCall' || !is_a($controller, self::TALK_PAGE)) {
			return;
		}
		if ($this->request->getMethod() !== 'GET'
			|| $this->userSession->isLoggedIn()
			|| $this->request->getParam(self::PARAM) !== null) {
			return;
		}
		$token = (string)$this->request->getParam('token', '');
		if ($this->policy->appliesTo($token)) {
			throw new GuestRedirectException($token);
		}
	}

	public function afterException($controller, $methodName, \Exception $exception): Response {
		if (!$exception instanceof GuestRedirectException) {
			throw $exception;
		}
		$url = $this->urlGenerator->linkToRoute('talk_assistant.public.prejoin', ['token' => $exception->token]);
		// Keep Talk's own parameters (e-mail invitations carry ?email=…&access=…): passed back on hand-off.
		$query = (string)parse_url($this->request->getRequestUri(), PHP_URL_QUERY);
		return new RedirectResponse($url . ($query !== '' ? '?' . $query : ''));
	}
}
