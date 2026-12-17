<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Service;

use OCA\SchoolManager\AppInfo\Application;
use OCP\IConfig;

/**
 * Anzeigename der App in Nextcloud (Menü, Seitentitel, Benachrichtigungen).
 *
 * Projektname ist „Unterrichtsmanager“; je Installation wählt der Admin, wie die
 * App im Menü heißt (z. B. „Unterricht“ oder „Kurse“). Die technische App-ID bleibt
 * `schoolmanager` (URLs, Datenbank, Einstellungen hängen daran).
 */
class BrandingService {
	public const PROJECT_NAME = 'Unterrichtsmanager';
	public const DEFAULT_LABEL = 'Unterricht';
	public const MAX_LABEL_LENGTH = 40;

	public function __construct(
		private readonly IConfig $config,
	) {
	}

	public function getAppLabel(): string {
		$label = trim($this->config->getAppValue(Application::APP_ID, 'app_label', ''));
		return $label !== '' ? $label : self::DEFAULT_LABEL;
	}

	/**
	 * @throws \InvalidArgumentException bei leerem oder zu langem Namen
	 */
	public function setAppLabel(string $label): string {
		$clean = trim(preg_replace('/\s+/u', ' ', $label) ?? '');
		if ($clean === '' || mb_strlen($clean) > self::MAX_LABEL_LENGTH) {
			throw new \InvalidArgumentException('Der Name muss 1–' . self::MAX_LABEL_LENGTH . ' Zeichen lang sein.');
		}
		$this->config->setAppValue(Application::APP_ID, 'app_label', $clean);
		return $clean;
	}
}
