<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Service;

use OCA\SchoolManager\AppInfo\Application;
use OCP\IConfig;
use RuntimeException;

/**
 * Eigene Notenarten-Vorlagen einer Lehrkraft (freies Label + Default-Gewichtung
 * in Prozent). Gespeichert als JSON in den Benutzereinstellungen, analog zu den
 * Notenschlüssel-Vorlagen. Die Zuweisung zu einem Kurs kopiert die Vorlage
 * (Snapshot); spätere Änderungen an einer Vorlage verändern daher bestehende
 * Kurse und deren Arbeiten nicht.
 */
class CustomGradeTypeService {
	private const CONFIG_KEY = 'custom_grade_types';
	private const MAX_TEMPLATES = 50;

	public function __construct(
		private readonly IConfig $config,
	) {
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	public function getTemplates(string $uid): array {
		return $this->getOwnTemplates($uid);
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function getTemplate(string $uid, string $typeKey): ?array {
		foreach ($this->getTemplates($uid) as $template) {
			if ($template['id'] === $typeKey) {
				return $template;
			}
		}
		return null;
	}

	/**
	 * Speichert eine eigene Vorlage; mit typeKey wird eine bestehende Vorlage
	 * aktualisiert, sonst wird bei gleichem Namen (case-insensitive) ersetzt
	 * oder neu angelegt.
	 *
	 * @return array<string, mixed> die gespeicherte Vorlage
	 * @throws RuntimeException mit einer nutzerorientierten Meldung
	 */
	public function save(string $uid, string $label, mixed $weight, ?string $typeKey = null): array {
		$label = trim($label);
		if ($label === '' || mb_strlen($label) > 100) {
			throw new RuntimeException('Bitte einen Namen für die Notenart angeben (max. 100 Zeichen).');
		}
		$weightValue = $this->normalizeWeight($weight);

		$templates = $this->getOwnTemplates($uid);
		$index = null;
		if ($typeKey !== null && $typeKey !== '') {
			foreach ($templates as $i => $existing) {
				if ($existing['id'] === $typeKey) {
					$index = $i;
					break;
				}
			}
			if ($index === null) {
				throw new RuntimeException('Die Notenart-Vorlage wurde nicht gefunden.');
			}
		} else {
			foreach ($templates as $i => $existing) {
				if (mb_strtolower($existing['label']) === mb_strtolower($label)) {
					$index = $i;
					break;
				}
			}
		}

		if ($index === null) {
			if (count($templates) >= self::MAX_TEMPLATES) {
				throw new RuntimeException('Es sind höchstens ' . self::MAX_TEMPLATES . ' eigene Notenarten möglich.');
			}
			$templates[] = [
				'id' => 'ct-' . bin2hex(random_bytes(6)),
				'label' => $label,
				'weight' => $weightValue,
			];
			// Neue Vorlage steht am Ende der Liste; ohne dieses Update bliebe
			// $index null und der Rücklauf unten würde auf "" zeigen (500).
			$index = count($templates) - 1;
		} else {
			$templates[$index] = [
				'id' => $templates[$index]['id'],
				'label' => $label,
				'weight' => $weightValue,
			];
		}
		$this->store($uid, $templates);

		return $templates[$index];
	}

	public function delete(string $uid, string $typeKey): bool {
		$templates = $this->getOwnTemplates($uid);
		$remaining = array_values(array_filter($templates, static fn(array $t): bool => $t['id'] !== $typeKey));
		if (count($remaining) === count($templates)) {
			return false;
		}
		$this->store($uid, $remaining);
		return true;
	}

	private function normalizeWeight(mixed $weight): float {
		if (!is_numeric($weight) || (float)$weight < 0 || (float)$weight > 100) {
			throw new RuntimeException('Die Gewichtung muss zwischen 0 und 100 liegen.');
		}
		return (float)$weight;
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
			static fn(mixed $t): bool => is_array($t) && isset($t['id'], $t['label']) && is_numeric($t['weight'] ?? null)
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