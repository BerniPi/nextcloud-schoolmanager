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
	/** Höchstzahl je Abfrage in BGBB_Admin */
	private const PARENT_EMAILS_CHUNK = 300;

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
		$hasContacts = ($fields['has_contacts_permission'] ?? false) === true;

		return [
			'ok' => true,
			'hasContactsPermission' => $hasContacts,
			'message' => $hasContacts
				? 'Verbindung zu BGBB_Admin erfolgreich (inkl. Kontakt-Berechtigung).'
				: 'Verbindung zu BGBB_Admin erfolgreich, aber ohne „contacts“-Berechtigung auf dem API-Key.',
		];
	}

	/**
	 * Kontaktdaten eines Schülers. Geburtsdatum und Religion werden bewusst nicht weitergegeben.
	 *
	 * @param string $actor abrufende Lehrkraft (Header x-bot-user, wird von BGBB_Admin noch nicht ausgewertet)
	 * @return array{contacts: list<array{
	 *   adressart: string,
	 *   name: string,
	 *   adresse: string,
	 *   emails: list<string>,
	 *   telefon: list<string>,
	 *   erziehungsberechtigt: string,
	 *   schuelerWohntHier: string,
	 *   hauptwohnsitz: string
	 * }>}|null
	 */
	public function lookupStudentDetails(?string $schkz, ?string $email, string $actor): ?array {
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
		$contactsRes = $this->requestJson($baseUrl . '/api/v1/bot/students/' . $studentId . '/contacts', $apiKey, $actor);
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

		return ['contacts' => $contacts];
	}

	/**
	 * Eltern-E-Mails aller angefragten Schüler in einer Abfrage. Wer angeschrieben wird (ab 18 die
	 * Schüler selbst, sonst nur Erziehungsberechtigte), entscheidet BGBB_Admin.
	 *
	 * @param list<array{schkz: string, email: string}> $students
	 * @return list<array{eigenberechtigt: bool, emails: list<string>}> in der Reihenfolge der Anfrage
	 */
	public function fetchParentEmails(array $students, string $actor): array {
		$out = [];
		foreach (array_chunk($students, self::PARENT_EMAILS_CHUNK) as $chunk) {
			$res = $this->requestJson($this->getBaseUrl() . '/api/v1/bot/parent-emails', $this->getApiKey(), $actor, ['students' => $chunk]);
			$rows = $res['students'] ?? null;
			if (!is_array($rows) || count($rows) !== count($chunk)) {
				throw new RuntimeException('BGBB_Admin hat eine unerwartete Antwort geliefert.');
			}
			foreach (array_values($rows) as $row) {
				$emails = array_map(static fn (mixed $e): string => trim((string)$e), (array)($row['emails'] ?? []));
				$out[] = [
					'eigenberechtigt' => ($row['eigenberechtigt'] ?? false) === true,
					'emails' => array_values(array_unique(array_filter($emails, static fn (string $e): bool => $e !== ''))),
				];
			}
		}
		return $out;
	}

	/**
	 * @return list<array{code: string, name: string, email: string}> aktive Lehrkräfte
	 */
	public function fetchTeachers(): array {
		$res = $this->requestJson($this->getBaseUrl() . '/api/v1/bot/teachers', $this->getApiKey());
		$out = [];
		foreach ((array)($res['teachers'] ?? []) as $row) {
			$code = is_array($row) ? trim((string)($row['kuerzel'] ?? '')) : '';
			if ($code !== '') {
				$out[] = [
					'code' => $code,
					'name' => trim((string)($row['name'] ?? '')),
					'email' => strtolower(trim((string)($row['email'] ?? ''))),
				];
			}
		}
		return $out;
	}

	/**
	 * Laufende und künftige WebUntis-Unterrichte einer Lehrkraft im aktiven Schuljahr von BGBB_Admin,
	 * ohne dort ausgeblendete Fächer (z. B. Sprechstunde).
	 *
	 * @return array{schoolYear: string|null, lessons: list<array{subject: string, subjectName: string, classes: list<string>, classLabel: string, group: string, studentsKnown: bool, unmatchedCount: int, students: list<array{schkz: string, email: string}>}>}
	 */
	public function fetchTeacherLessons(string $code): array {
		$res = $this->requestJson($this->getBaseUrl() . '/api/v1/bot/untis/lessons?include_students=true&teacher=' . rawurlencode($code), $this->getApiKey());
		if (!is_array($res['unterrichte'] ?? null)) {
			throw new RuntimeException('BGBB_Admin hat eine unerwartete Antwort geliefert.');
		}
		$today = date('Y-m-d');
		$lessons = [];
		foreach ($res['unterrichte'] as $row) {
			$subject = is_array($row) ? trim((string)($row['fach'] ?? '')) : '';
			if ($subject === '' || ($row['ausgeblendet'] ?? false) === true) {
				continue;
			}
			$until = trim((string)($row['bis'] ?? ''));
			if ($until !== '' && $until < $today) {
				continue;
			}
			$students = [];
			foreach ((array)($row['schueler'] ?? []) as $st) {
				if (is_array($st)) {
					$students[] = ['schkz' => trim((string)($st['schkz'] ?? '')), 'email' => trim((string)($st['email'] ?? ''))];
				}
			}
			$classes = array_values(array_filter(
				array_map(static fn (mixed $c): string => trim((string)$c), (array)($row['klassen'] ?? [])),
				static fn (string $c): bool => $c !== '',
			));
			$lessons[] = [
				'subject' => $subject,
				'subjectName' => trim((string)($row['fachname'] ?? '')) ?: $subject,
				'classes' => $classes,
				'classLabel' => implode('/', $classes),
				'group' => trim((string)($row['gruppe'] ?? '')),
				// Ohne Quelle sind die Mitglieder der Gruppe in BGBB_Admin nicht importiert.
				'studentsKnown' => ($row['schueler_quelle'] ?? null) !== null,
				'unmatchedCount' => max(0, (int)($row['nicht_zugeordnet'] ?? 0)),
				'students' => $students,
			];
		}
		$year = trim((string)($res['schuljahr'] ?? ''));
		return ['schoolYear' => $year !== '' ? $year : null, 'lessons' => $lessons];
	}

	/**
	 * Vom Admin bestätigte Zuordnung Nextcloud-Konto → Lehrerkürzel. Bewusst nicht direkt über die
	 * E-Mail-Adresse: Die können Benutzer selbst ändern.
	 *
	 * @return array<string, string>
	 */
	public function getTeacherCodes(): array {
		$raw = json_decode($this->config->getAppValue(Application::APP_ID, 'teacher_codes', '{}'), true);
		return is_array($raw) ? array_map('strval', $raw) : [];
	}

	/**
	 * @param array<string, string> $codes
	 */
	public function setTeacherCodes(array $codes): void {
		$this->config->setAppValue(Application::APP_ID, 'teacher_codes', json_encode((object)$codes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
	}

	public function getTeacherCode(string $uid): string {
		return $this->getTeacherCodes()[$uid] ?? '';
	}

	/**
	 * @param string $actor Lehrkraft, für die abgerufen wird (Header x-bot-user)
	 * @param array<string, mixed>|null $body gesetzt = POST
	 * @return array<string, mixed>
	 */
	private function requestJson(string $url, string $apiKey, string $actor = '', ?array $body = null): array {
		$ch = curl_init($url);
		if ($ch === false) {
			throw new RuntimeException('HTTP-Client konnte nicht initialisiert werden.');
		}

		$headers = ['Authorization: Bearer ' . $apiKey, 'Accept: application/json'];
		if ($actor !== '') {
			$headers[] = 'x-bot-user: ' . rawurlencode($actor);
		}
		if ($body !== null) {
			$headers[] = 'Content-Type: application/json';
			curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
		}
		curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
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
		// Ältere BGBB_Admin-Versionen kennen neue Abfragen nicht: 404 ohne JSON-Fehler bzw. HTML-Seite, bei POST „write“ nötig.
		$apiError = is_array($decoded) && is_string($decoded['error'] ?? null) ? $decoded['error'] : '';
		$unknownRoute = ($status === 404 && $apiError === '')
			|| ($status === 200 && !is_array($decoded))
			|| ($status === 403 && $body !== null && str_contains($apiError, '"write"'));
		if ($unknownRoute) {
			throw new RuntimeException('BGBB_Admin kennt diese Abfrage nicht. Bitte die URL prüfen oder BGBB_Admin aktualisieren.');
		}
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
