<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Service;

use OCA\SchoolManager\AppInfo\Application;
use OCP\IConfig;
use RuntimeException;

/**
 * Eigene Notenschlüssel-Vorlagen einer Lehrkraft (Prozent- oder Punktegrenzen).
 * Gespeichert als JSON in den Benutzereinstellungen. Arbeiten kopieren den
 * Schlüssel, Löschen einer Vorlage verändert daher keine bestehende Arbeit.
 */
class GradingScaleService {
	private const CONFIG_KEY = 'grading_scales';
	private const MAX_TEMPLATES = 50;

	public function __construct(
		private readonly IConfig $config,
		private readonly GradingService $gradingService,
	) {
	}

	/**
	 * Own templates first, then the built-in ones.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function getTemplates(string $uid): array {
		return array_merge($this->getOwnTemplates($uid), $this->gradingService->getBuiltinTemplates());
	}

	/**
	 * Vorlagen für einen Unterricht: die eigenen, dann die der Leitung (für Co-Lehrkräfte, dort
	 * nicht löschbar → isOwn false), dann die eingebauten.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function getTemplatesForCourse(string $uid, string $ownerUid): array {
		$fromOwner = $uid === $ownerUid ? [] : array_map(
			static fn (array $t): array => ['isOwn' => false] + $t,
			$this->getOwnTemplates($ownerUid),
		);
		return array_merge($this->getOwnTemplates($uid), $fromOwner, $this->gradingService->getBuiltinTemplates());
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function getTemplateForCourse(string $uid, string $ownerUid, string $templateId): ?array {
		foreach ($this->getTemplatesForCourse($uid, $ownerUid) as $template) {
			if ($template['id'] === $templateId) {
				return $template;
			}
		}
		return null;
	}

	/**
	 * Saves an own template; an existing own template with the same name is replaced.
	 *
	 * @return array<string, mixed> the saved template
	 * @throws RuntimeException with a user-facing message
	 */
	public function save(string $uid, string $name, mixed $scale, ?float $maxPoints): array {
		$name = trim($name);
		if ($name === '' || mb_strlen($name) > 100) {
			throw new RuntimeException('Bitte einen Namen für die Vorlage angeben (max. 100 Zeichen).');
		}

		$validation = $this->gradingService->validateScale($scale, $maxPoints);
		if (!$validation['valid']) {
			throw new RuntimeException($validation['error'] ?? 'Ungültiger Notenschlüssel.');
		}
		$normalized = $validation['normalizedScale'];

		$templates = $this->getOwnTemplates($uid);
		$index = count($templates);
		foreach ($templates as $i => $existing) {
			if (mb_strtolower($existing['name']) === mb_strtolower($name)) {
				$index = $i;
				break;
			}
		}
		if ($index >= self::MAX_TEMPLATES) {
			throw new RuntimeException('Es sind höchstens ' . self::MAX_TEMPLATES . ' eigene Vorlagen möglich.');
		}

		$isPoints = GradingService::isPointScale($normalized);
		$template = [
			'id' => $templates[$index]['id'] ?? 'own-' . bin2hex(random_bytes(6)),
			'name' => $name,
			'description' => '',
			'scale' => $normalized,
			'isDefault' => false,
			'isOwn' => true,
			'maxPoints' => $isPoints ? $maxPoints : null,
		];
		$templates[$index] = $template;
		$this->store($uid, $templates);

		return $template;
	}

	public function delete(string $uid, string $templateId): bool {
		$templates = $this->getOwnTemplates($uid);
		$remaining = array_values(array_filter($templates, static fn(array $t): bool => $t['id'] !== $templateId));
		if (count($remaining) === count($templates)) {
			return false;
		}
		$this->store($uid, $remaining);
		return true;
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	private function getOwnTemplates(string $uid): array {
		$decoded = json_decode($this->config->getUserValue($uid, Application::APP_ID, self::CONFIG_KEY, '[]'), true);
		if (!is_array($decoded)) {
			return [];
		}
		return array_values(array_filter(
			$decoded,
			static fn(mixed $t): bool => is_array($t) && isset($t['id'], $t['name'], $t['scale']) && is_array($t['scale'])
		));
	}

	/**
	 * @param array<int, array<string, mixed>> $templates
	 */
	private function store(string $uid, array $templates): void {
		$this->config->setUserValue(
			$uid,
			Application::APP_ID,
			self::CONFIG_KEY,
			json_encode($templates, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)
		);
	}
}
