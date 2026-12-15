<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAssistant\Controller;

use OCA\TalkAssistant\Service\Branding;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\FileDisplayResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;

/** The organisation shown to guests. Settings are admin only (no NoAdminRequired attribute); the logo is public. */
class BrandingController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private Branding $branding,
	) {
		parent::__construct($appName, $request);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 120, period: 60)]
	#[FrontpageRoute(verb: 'GET', url: '/branding/logo')]
	public function logo(): Response {
		$logo = $this->branding->logo();
		if ($logo === null) {
			return new Response(Http::STATUS_NOT_FOUND);
		}
		[$file, $mime] = $logo;
		$response = new FileDisplayResponse($file, Http::STATUS_OK, ['Content-Type' => $mime, 'X-Content-Type-Options' => 'nosniff']);
		$response->cacheFor(86400); // the URL carries a version
		return $response;
	}

	#[FrontpageRoute(verb: 'PUT', url: '/api/settings/branding')]
	public function update(string $name = '', string $color = ''): JSONResponse {
		if ($color !== '' && !Branding::validColor($color)) {
			return new JSONResponse(['error' => 'color'], Http::STATUS_BAD_REQUEST);
		}
		if (mb_strlen(trim($name)) > Branding::MAX_NAME) {
			return new JSONResponse(['error' => 'name'], Http::STATUS_BAD_REQUEST);
		}
		$this->branding->save($name, $color);
		return new JSONResponse($this->branding->forAdmin());
	}

	#[FrontpageRoute(verb: 'POST', url: '/api/settings/logo')]
	public function uploadLogo(): JSONResponse {
		$file = $this->request->getUploadedFile('logo');
		if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$file['tmp_name'])) {
			return new JSONResponse(['error' => 'upload'], Http::STATUS_BAD_REQUEST);
		}
		$error = $this->branding->setLogo((string)$file['tmp_name']);
		if ($error !== null) {
			return new JSONResponse(['error' => $error], Http::STATUS_BAD_REQUEST);
		}
		return new JSONResponse($this->branding->forAdmin());
	}

	#[FrontpageRoute(verb: 'DELETE', url: '/api/settings/logo')]
	public function removeLogo(): JSONResponse {
		$this->branding->removeLogo();
		return new JSONResponse($this->branding->forAdmin());
	}
}
