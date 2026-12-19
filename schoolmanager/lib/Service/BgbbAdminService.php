<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Service;

use OCA\SchoolManager\AppInfo\Application;
use OCP\IConfig;
use RuntimeException;

/**
 * Bindet die schulinterne Schülerdatenverwaltung BGBB_Admin über deren Bot-API
 * (/api/v1/bot) an, um Elternkontakte und Stammdaten im Schüler-Infofenster
 * sowie im E-Mail-Verteiler bereitzustellen.
 */
class BgbbAdminService {
	public function __construct(
		private readonly IConfig $config,
	) {
	}

	public function getBaseUrl(): string {
		return rtrim(trim($this->config->getAppValue(Application::APP_ID, 'bgbb_admin_url', '')), '/');
	}

	public function getApiKey(): string {
		return trim($this->config->getAppValue(Application::APP_ID, 'bgbb_admin_api_key', ''));
	}

	public function isConfigured(): bool {
		return $this->getBaseUrl() !== '' && $this->getApiKey() !== '';
	}

	/**
	 * @return array{bgbbAdminUrl: string, hasBgbbAdminApiKey: bool}
	 */
	public function getAdminSettings(): array {
		return [
			'bgbbAdminUrl' => $this->getBaseUrl(),
			'hasBgbbAdminApiKey' => $this->getApiKey() !== '',
		];
	}

	/**
	 * @param array<string, mixed> $params
	 * @return array{bgbbAdminUrl: string, hasBgbbAdminApiKey: bool}
	 */
	public function saveAdminSettings(array $params): array {
		if (array_key_exists('bgbbAdminUrl', $params) && $params['bgbbAdminUrl'] !== null) {
			$url = rtrim(trim((string)$params['bgbbAdminUrl']), '/');
			if ($url !== '' && preg_match('#^https?://#i', $url) !== 1) {
				throw new RuntimeException('BGBB_Admin-URL muss mit http:// oder https:// beginnen.');
			}
			$this->config->setAppValue(Application::APP_ID, 'bgbb_admin_url', $url);
		}

		if (($params['clearBgbbAdminApiKey'] ?? false) === true) {
			$this->config->deleteAppValue(Application::APP_ID, 'bgbb_admin_api_key');
		} elseif (array_key_exists('bgbbAdminApiKey', $params) && $params['bgbbAdminApiKey'] !== null) {
			$key = trim((string)$params['bgbbAdminApiKey']);
			if ($key !== '') {
				$this->config->setAppValue(Application::APP_ID, 'bgbb_admin_api_key', $key);
			}
		}

		return $this->getAdminSettings();
	}

	/**
	 * @return array{ok: bool, hasContactsPermission: bool, message: string}
	 */
	public function testConnection(?string $overrideUrl = null, ?string $overrideKey = null): array {
		$url = $overrideUrl !== null ? rtrim(trim($overrideUrl), '/') : $this->getBaseUrl();
		$key = $overrideKey !== null && trim($overrideKey) !== '' ? trim($overrideKey) : $this->getApiKey();

		if ($url === '' || preg_match('#^https?://#i', $url) !== 1) {
			throw new RuntimeException('Bitte eine gültige BGBB_Admin-URL (http:// oder https://) angeben.');
		}
		if ($key === '') {
			throw new RuntimeException('Bitte einen BGBB_Admin-API-Key angeben.');
		}

		$fields = $this->requestJson($url . '/api/v1/bot/fields', $key);
		$hasContacts = isset($fields['contacts']) || (isset($fields['permissions']) && is_array($fields['permissions']) && in_array('contacts', $fields['permissions'], true));
		if (!$hasContacts && isset($fields['fields']) && is_array($fields['fields'])) {
			foreach ($fields['fields'] as $f) {
				if (is_array($f) && (($f['scope'] ?? '') === 'contacts' || ($f['scope'] ?? '') === 'guardians')) {
					$hasContacts = true;
					break;
				}
			}
		}

		return [
			'ok' => true,
			'hasContactsPermission' => $hasContacts,
			'message' => $hasContacts
				? 'Verbindung zu BGBB_Admin erfolgreich (inkl. Kontakt-Berechtigung).'
				: 'Verbindung zu BGBB_Admin erfolgreich, aber ohne „contacts“-Berechtigung auf dem API-Key.',
		];
	}

	/**
	 * @return array{
	 *   id: int,
	 *   schkz: string|null,
	 *   birthDate: string|null,
	 *   religion: string|null,
	 *   contacts: list<array{
	 *     adressart: string,
	 *     name: string,
	 *     adresse: string,
	 *     emails: list<string>,
	 *     telefon: list<string>,
	 *     erziehungsberechtigt: string,
	 *     schuelerWohntHier: string,
	 *     hauptwohnsitz: string
	 *   }>
	 * }|null
	 */
	public function lookupStudentDetails(?string $schkz, ?string $email): ?array {
		if (!$this->isConfigured()) {
			return null;
		}
		$cleanSchkz = $schkz !== null ? trim($schkz) : '';
		$cleanEmail = $email !== null ? strtolower(trim($email)) : '';
		$query = $cleanSchkz !== '' ? $cleanSchkz : $cleanEmail;
		if ($query === '') {
			return null;
		}

		$baseUrl = $this->getBaseUrl();
		$apiKey = $this->getApiKey();

		$res = $this->requestJson($baseUrl . '/api/v1/bot/query?q=' . rawurlencode($query), $apiKey);
		$results = $res['results'] ?? $res['students'] ?? [];
		if (!is_array($results) || $results === []) {
			return null;
		}

		$match = null;
		foreach ($results as $row) {
			if (!is_array($row)) {
				continue;
			}
			$rowSchkz = trim((string)($row['schkz'] ?? ''));
			if ($cleanSchkz !== '' && strcasecmp($rowSchkz, $cleanSchkz) === 0) {
				$match = $row;
				break;
			}
			$rowEmail = strtolower(trim((string)($row['email'] ?? $row['benutzername'] ?? '')));
			if ($cleanEmail !== '' && $rowEmail !== '' && $rowEmail === $cleanEmail) {
				$match = $row;
				break;
			}
		}

		if ($match === null || !isset($match['id'])) {
			return null;
		}

		$studentId = (int)$match['id'];
		$contactsRes = $this->requestJson($baseUrl . '/api/v1/bot/students/' . $studentId . '/contacts', $apiKey);
		$rawContacts = $contactsRes['contacts'] ?? [];
		$contacts = [];
		if (is_array($rawContacts)) {
			foreach ($rawContacts as $c) {
				if (!is_array($c)) {
					continue;
				}
				$emails = [];
				if (isset($c['emails']) && is_array($c['emails'])) {
					foreach ($c['emails'] as $em) {
						$s = trim((string)$em);
						if ($s !== '') {
							$emails[] = $s;
						}
					}
				}
				$phones = [];
				if (isset($c['telefon']) && is_array($c['telefon'])) {
					foreach ($c['telefon'] as $ph) {
						$s = trim((string)$ph);
						if ($s !== '') {
							$phones[] = $s;
						}
					}
				}
				$contacts[] = [
					'adressart' => trim((string)($c['adressart'] ?? '')),
					'name' => trim((string)($c['name'] ?? '')),
					'adresse' => trim((string)($c['adresse'] ?? '')),
					'emails' => $emails,
					'telefon' => $phones,
					'erziehungsberechtigt' => trim((string)($c['erziehungsberechtigt'] ?? '')),
					'schuelerWohntHier' => trim((string)($c['schueler_wohnt_hier'] ?? '')),
					'hauptwohnsitz' => trim((string)($c['hauptwohnsitz'] ?? '')),
				];
			}
		}

		$birthDate = trim((string)($match['geb_datum'] ?? ''));
		$religion = trim((string)($match['religion'] ?? ''));

		return [
			'id' => $studentId,
			'schkz' => isset($match['schkz']) && $match['schkz'] !== '' ? (string)$match['schkz'] : null,
			'birthDate' => $birthDate !== '' ? $birthDate : null,
			'religion' => ($religion !== '' && $religion !== '- keine Auswahl -') ? $religion : null,
			'contacts' => $contacts,
		];
	}

	/**
	 * Spiegelt die BGBB_Admin-Verteilerlogik: bei Eigenberechtigten zählen nur
	 * deren eigene Adressen, sonst die erziehungsberechtigten Elternzeilen.
	 *
	 * @param list<array{adressart: string, name: string, emails: list<string>, erziehungsberechtigt: string}> $contacts
	 * @return array{emails: list<string>, eigenberechtigt: bool}
	 */
	public function extractParentEmails(array $contacts, ?string $studentEmail): array {
		$eigen = null;
		foreach ($contacts as $c) {
			if (strcasecmp($c['adressart'], 'Eigenberechtigt') === 0) {
				$eigen = $c;
				break;
			}
		}
		if ($eigen !== null) {
			$emails = $eigen['emails'];
			if ($emails === [] && $studentEmail !== null && trim($studentEmail) !== '') {
				$emails = [trim($studentEmail)];
			}
			return ['emails' => array_values(array_unique($emails)), 'eigenberechtigt' => true];
		}

		$emails = [];
		foreach ($contacts as $c) {
			if ($c['erziehungsberechtigt'] === '0' || strcasecmp($c['adressart'], 'Eigen') === 0) {
				continue;
			}
			foreach ($c['emails'] as $em) {
				$emails[] = $em;
			}
		}
		return ['emails' => array_values(array_unique($emails)), 'eigenberechtigt' => false];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function requestJson(string $url, string $apiKey): array {
		$ch = curl_init($url);
		if ($ch === false) {
			throw new RuntimeException('HTTP-Client konnte nicht initialisiert werden.');
		}

		curl_setopt($ch, CURLOPT_HTTPHEADER, [
			'Authorization: Bearer ' . $apiKey,
			'Accept: application/json',
		]);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
		curl_setopt($ch, CURLOPT_TIMEOUT, 10);
		curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);

		$raw = curl_exec($ch);
		$errno = curl_errno($ch);
		$errStr = curl_error($ch);
		$status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
		curl_close($ch);

		if ($errno !== 0 || !is_string($raw)) {
			throw new RuntimeException('BGBB_Admin nicht erreichbar: ' . ($errStr !== '' ? $errStr : 'Verbindungsfehler'));
		}

		$decoded = json_decode($raw, true);
		if ($status < 200 || $status >= 300) {
			$msg = "BGBB_Admin antwortete mit HTTP {$status}";
			if (is_array($decoded) && isset($decoded['error']) && is_string($decoded['error']) && $decoded['error'] !== '') {
				$msg .= ': ' . $decoded['error'];
			}
			throw new RuntimeException($msg);
		}

		if (!is_array($decoded)) {
			throw new RuntimeException('BGBB_Admin hat kein gültiges JSON zurückgegeben.');
		}

		return $decoded;
	}
}
