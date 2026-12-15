<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAssistant\Service;

use OCA\TalkAssistant\AppInfo\Application;
use OCP\Defaults;
use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\IConfig;
use OCP\IURLGenerator;

/**
 * The organisation shown to guests (guest pages, invitation text, PDF guide): name, colour, logo.
 * Each falls back to Nextcloud's own (Theming) when the admin leaves it empty.
 * The logo is a PNG or JPEG checked with getimagesize(), stored in the app's data folder.
 */
class Branding {
	private const NAME = 'brand_name';
	private const COLOR = 'brand_color';
	private const LOGO_MIME = 'brand_logo_mime';
	private const LOGO_VERSION = 'brand_logo_version';
	private const FOLDER = 'branding';
	private const FILE = 'logo';
	public const MAX_BYTES = 1048576;
	public const MAX_NAME = 80;
	private const MIMES = [IMAGETYPE_PNG => 'image/png', IMAGETYPE_JPEG => 'image/jpeg'];

	public function __construct(
		private IConfig $config,
		private Defaults $defaults,
		private IAppData $appData,
		private IURLGenerator $urlGenerator,
	) {
	}

	/** Empty: not set, Nextcloud's name is used. */
	public function customName(): string {
		return $this->config->getAppValue(Application::APP_ID, self::NAME, '');
	}

	public function name(): string {
		$name = $this->customName();
		return $name !== '' ? $name : $this->defaults->getName();
	}

	/** Empty: not set, Nextcloud's primary colour is used. */
	public function customColor(): string {
		return $this->config->getAppValue(Application::APP_ID, self::COLOR, '');
	}

	public function color(): string {
		$color = $this->customColor();
		if ($color !== '') {
			return $color;
		}
		$theme = $this->defaults->getColorPrimary();
		return self::validColor($theme) ? strtolower($theme) : '#0e6e6b';
	}

	public static function validColor(string $color): bool {
		return preg_match('/^#[0-9a-fA-F]{6}$/', $color) === 1;
	}

	public function save(string $name, string $color): void {
		$this->config->setAppValue(Application::APP_ID, self::NAME, mb_substr(trim($name), 0, self::MAX_NAME));
		$this->config->setAppValue(Application::APP_ID, self::COLOR, strtolower($color));
	}

	public function logoUrl(): ?string {
		$version = $this->config->getAppValue(Application::APP_ID, self::LOGO_VERSION, '');
		if ($version === '') {
			return null;
		}
		return $this->urlGenerator->linkToRoute('talk_assistant.branding.logo', ['v' => $version]);
	}

	/**
	 * @return string|null error code: 'size', 'type'
	 */
	public function setLogo(string $tmpPath): ?string {
		$size = @filesize($tmpPath);
		if ($size === false || $size === 0 || $size > self::MAX_BYTES) {
			return 'size';
		}
		$info = @getimagesize($tmpPath);
		if ($info === false || !isset(self::MIMES[$info[2]]) || $info[0] < 16 || $info[1] < 16 || $info[0] > 4000 || $info[1] > 4000) {
			return 'type';
		}
		try {
			$folder = $this->appData->getFolder(self::FOLDER);
		} catch (NotFoundException) {
			$folder = $this->appData->newFolder(self::FOLDER);
		}
		$content = (string)file_get_contents($tmpPath);
		if ($folder->fileExists(self::FILE)) {
			$folder->getFile(self::FILE)->putContent($content);
		} else {
			$folder->newFile(self::FILE, $content);
		}
		$this->config->setAppValue(Application::APP_ID, self::LOGO_MIME, self::MIMES[$info[2]]);
		$this->config->setAppValue(Application::APP_ID, self::LOGO_VERSION, (string)time());
		return null;
	}

	public function removeLogo(): void {
		try {
			$this->appData->getFolder(self::FOLDER)->getFile(self::FILE)->delete();
		} catch (NotFoundException) {
		}
		$this->config->deleteAppValue(Application::APP_ID, self::LOGO_MIME);
		$this->config->deleteAppValue(Application::APP_ID, self::LOGO_VERSION);
	}

	/** @return array{0: ISimpleFile, 1: string}|null the file and its MIME type */
	public function logo(): ?array {
		$mime = $this->config->getAppValue(Application::APP_ID, self::LOGO_MIME, '');
		if (!in_array($mime, self::MIMES, true)) {
			return null;
		}
		try {
			return [$this->appData->getFolder(self::FOLDER)->getFile(self::FILE), $mime];
		} catch (NotFoundException) {
			return null;
		}
	}

	/** @return array{name: string, color: string, logoUrl: ?string, custom: bool} what guest pages and invitations use */
	public function forGuests(): array {
		return [
			'name' => $this->name(),
			'color' => $this->color(),
			'logoUrl' => $this->logoUrl(),
			// the organisation's own name (not just "Nextcloud"): signs the invitation text
			'custom' => $this->customName() !== '',
		];
	}

	/** @return array{name: string, color: string, logoUrl: ?string, defaultName: string, defaultColor: string} for the admin form */
	public function forAdmin(): array {
		$color = $this->customColor();
		return [
			'name' => $this->customName(),
			'color' => $color,
			'logoUrl' => $this->logoUrl(),
			'defaultName' => $this->defaults->getName(),
			'defaultColor' => self::validColor($this->defaults->getColorPrimary()) ? strtolower($this->defaults->getColorPrimary()) : '#0e6e6b',
		];
	}
}
