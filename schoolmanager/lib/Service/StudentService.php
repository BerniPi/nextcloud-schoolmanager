<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Service;

use OCA\SchoolManager\Db\Student;
use OCA\SchoolManager\Db\StudentMapper;
use OCP\IUser;
use OCP\IUserManager;

class StudentService {
	/** @var array{schkz: array<string, string>, email: array<string, string>}|null */
	private ?array $activeKeyIndex = null;

	public function __construct(
		private readonly StudentMapper $studentMapper,
		private readonly RoleService $roleService,
		private readonly IUserManager $userManager,
		private readonly StudentKeyMigrationService $keyMigrationService,
	) {
	}

	/**
	 * Resolves the canonical student key for a logged-in Nextcloud user.
	 * Matches by nc_uid first, then by lowercase e-mail (auto-linking nc_uid on first M365 login).
	 * Falls back to the Nextcloud UID if no imported student matches.
	 *
	 * Security: users may be able to change their own e-mail address, so it is no proof of
	 * identity. An existing link is never overwritten, and a student is only auto-linked if
	 * exactly one account uses the address (see findNcUidByEmail()). To re-link a student to
	 * a new account, an admin deactivates the student and the CSV list is imported again.
	 */
	public function resolveStudentKeyForUser(IUser $user): string {
		$uid = $user->getUID();
		$byUid = $this->studentMapper->findByNcUid($uid);
		if ($byUid !== null && $byUid->getIsActive() === 1) {
			return $byUid->getStudentKey();
		}

		$email = strtolower(trim((string)$user->getEMailAddress()));
		if ($email !== '') {
			$byEmail = $this->studentMapper->findByEmail($email);
			if (
				$byEmail !== null
				&& $byEmail->getIsActive() === 1
				&& ($byEmail->getNcUid() === null || $byEmail->getNcUid() === '')
				&& $this->findNcUidByEmail($email) === $uid
			) {
				$this->keyMigrationService->link($byEmail, $uid);
				return $byEmail->getStudentKey();
			}
		}

		return $uid;
	}

	/**
	 * Resolves a mixed list of student keys ("s:<id>" and/or Nextcloud UIDs) for roster display.
	 *
	 * @param string[] $keys
	 * @return array<int, array{uid: string, displayName: string, email: string|null, className: string|null, linked: bool}>
	 */
	public function resolveRosterByKeys(array $keys): array {
		$studentIds = [];
		$ncUids = [];

		foreach (array_unique($keys) as $key) {
			$parsedId = StudentMapper::parseStudentId($key);
			if ($parsedId !== null) {
				$studentIds[] = $parsedId;
			} elseif ($key !== '') {
				$ncUids[] = $key;
			}
		}

		$result = [];
		if ($studentIds !== []) {
			foreach ($this->studentMapper->findByIds($studentIds) as $st) {
				$result[] = [
					'uid' => $st->getStudentKey(),
					'displayName' => $st->getDisplayName(),
					'email' => $st->getEmail(),
					'className' => $st->getClassName(),
					'linked' => $st->getNcUid() !== null && $st->getNcUid() !== '',
				];
			}
		}

		if ($ncUids !== []) {
			foreach ($this->roleService->getStudentsByUids($ncUids) as $st) {
				$result[] = [
					'uid' => $st['uid'],
					'displayName' => $st['displayName'],
					'email' => $st['email'],
					'className' => null,
					'linked' => true,
				];
			}
		}

		usort($result, static fn(array $a, array $b): int => strnatcasecmp($a['displayName'], $b['displayName']));
		return $result;
	}

	/**
	 * Ordnet Schüler aus BGBB_Admin den aktiven importierten Schülern zu: zuerst über die
	 * Schülerkennzahl, sonst über die vom Admin importierte, eindeutige E-Mail-Adresse.
	 *
	 * @param list<array{schkz: string, email: string}> $students
	 * @return list<string> Schülerschlüssel „s:<id>“
	 */
	public function findKeysBySchkzOrEmail(array $students): array {
		if ($students === []) {
			return [];
		}
		if ($this->activeKeyIndex === null) {
			$index = ['schkz' => [], 'email' => []];
			foreach ($this->studentMapper->findAllActive() as $st) {
				$values = ['schkz' => trim((string)$st->getSchkz()), 'email' => strtolower(trim($st->getEmail()))];
				foreach ($values as $field => $value) {
					if ($value !== '') {
						// Mehrfach vorhanden = nicht eindeutig
						$index[$field][$value] = isset($index[$field][$value]) ? '' : $st->getStudentKey();
					}
				}
			}
			$this->activeKeyIndex = $index;
		}

		$keys = [];
		foreach ($students as $student) {
			$key = $this->activeKeyIndex['schkz'][trim($student['schkz'])] ?? '';
			if ($key === '') {
				$key = $this->activeKeyIndex['email'][strtolower(trim($student['email']))] ?? '';
			}
			if ($key !== '') {
				$keys[$key] = true;
			}
		}
		return array_keys($keys);
	}

	/**
	 * Resolves a student key ("s:<id>" or Nextcloud UID) to a Nextcloud UID for notifications.
	 * Returns null if an imported student has not logged in yet.
	 */
	public function resolveNotificationUid(string $studentKey): ?string {
		$parsedId = StudentMapper::parseStudentId($studentKey);
		if ($parsedId !== null) {
			$student = $this->studentMapper->findById($parsedId);
			if ($student === null || $student->getIsActive() !== 1) {
				return null;
			}
			$ncUid = $student->getNcUid();
			return ($ncUid !== null && $ncUid !== '') ? $ncUid : null;
		}

		return $studentKey !== '' ? $studentKey : null;
	}

	/**
	 * Filters an array of student keys ("s:<id>" or Nextcloud UIDs) to valid active entries.
	 *
	 * @param mixed[] $rawKeys
	 * @return string[]
	 */
	public function filterValidStudentKeys(array $rawKeys): array {
		$studentIds = [];
		$ncCandidates = [];

		foreach ($rawKeys as $raw) {
			if (!is_string($raw)) {
				continue;
			}
			$key = trim($raw);
			if ($key === '') {
				continue;
			}
			$parsedId = StudentMapper::parseStudentId($key);
			if ($parsedId !== null) {
				$studentIds[] = $parsedId;
			} else {
				$ncCandidates[] = $key;
			}
		}

		$valid = [];
		if ($studentIds !== []) {
			foreach ($this->studentMapper->findByIds(array_values(array_unique($studentIds))) as $st) {
				if ($st->getIsActive() === 1) {
					$valid[$st->getStudentKey()] = true;
				}
			}
		}

		if ($ncCandidates !== []) {
			$keysByNcUid = $this->getLinkedKeysByNcUid();
			foreach ($this->roleService->filterValidStudentUids($ncCandidates) as $uid) {
				// Verknüpfte Schüler immer unter ihrem "s:<id>"-Schlüssel führen.
				$valid[$keysByNcUid[$uid] ?? $uid] = true;
			}
		}

		return array_map('strval', array_keys($valid));
	}

	/**
	 * @return array<array-key, string> student key by Nextcloud UID of active linked students
	 */
	private function getLinkedKeysByNcUid(): array {
		$keys = [];
		foreach ($this->studentMapper->findAllActive() as $student) {
			$ncUid = (string)$student->getNcUid();
			if ($ncUid !== '') {
				$keys[$ncUid] = $student->getStudentKey();
			}
		}
		return $keys;
	}

	/**
	 * Returns imported classes (from sm_students) plus any Nextcloud class groups that have students.
	 *
	 * @return array<int, array{id: string, displayName: string, studentCount: int, students: array<int, array{uid: string, displayName: string, email: string|null}>}>
	 */
	public function getClassGroupsWithStudents(): array {
		$imported = $this->studentMapper->findAllActive();
		$byClass = [];
		$knownNcUids = [];

		foreach ($imported as $st) {
			$cls = $st->getClassName();
			if (!isset($byClass[$cls])) {
				$byClass[$cls] = [];
			}
			$byClass[$cls][] = [
				'uid' => $st->getStudentKey(),
				'displayName' => $st->getDisplayName(),
				'email' => $st->getEmail(),
			];
			if ($st->getNcUid() !== null && $st->getNcUid() !== '') {
				$knownNcUids[$st->getNcUid()] = $st->getStudentKey();
			}
		}

		$groups = [];
		foreach ($byClass as $cls => $students) {
			$groups[] = [
				'id' => 'csv:' . $cls,
				'displayName' => $cls,
				'studentCount' => count($students),
				'students' => $students,
			];
		}

		usort($groups, static fn(array $a, array $b): int => strnatcasecmp($a['displayName'], $b['displayName']));

		foreach ($this->roleService->getClassGroupsWithStudents() as $ncGroup) {
			if ($ncGroup['studentCount'] > 0) {
				// Verknüpfte Schüler mit demselben Schlüssel wie in der importierten Klasse anbieten.
				$groupStudents = array_map(static function (array $st) use ($knownNcUids): array {
					$st['uid'] = $knownNcUids[$st['uid']] ?? $st['uid'];
					return $st;
				}, $ncGroup['students']);
				$groups[] = [
					'id' => 'nc:' . $ncGroup['id'],
					'displayName' => $ncGroup['displayName'] . ' (NC-Gruppe)',
					'studentCount' => $ncGroup['studentCount'],
					'students' => $groupStudents,
				];
				foreach ($ncGroup['students'] as $st) {
					$knownNcUids[$st['uid']] ??= $st['uid'];
				}
			}
		}

		$ungrouped = array_values(array_filter(
			$this->roleService->getAllNonTeacherUsers(),
			static fn(array $u): bool => !isset($knownNcUids[$u['uid']])
		));

		if ($ungrouped !== []) {
			$groups[] = [
				'id' => 'nc:__other__',
				'displayName' => 'Nextcloud-Benutzer',
				'studentCount' => count($ungrouped),
				'students' => $ungrouped,
			];
		}

		return $groups;
	}

	/**
	 * Parses and upserts a CSV student list (supports ; , and tab delimiters, UTF-8 BOM, flexible headers).
	 *
	 * @return array{imported: int, updated: int, skipped: int, linked: int, totalActive: int, errors: string[], migrated?: int}
	 */
	public function parseAndImportCsv(string $csvContent): array {
		$content = preg_replace('/^\xEF\xBB\xBF/', '', $csvContent) ?? $csvContent;
		$lines = preg_split('/\r\n|\n|\r/', trim($content)) ?: [];

		$nonEmptyLines = array_values(array_filter($lines, static fn(string $l): bool => trim($l) !== ''));
		if (count($nonEmptyLines) < 2) {
			return [
				'imported' => 0,
				'updated' => 0,
				'skipped' => 0,
				'linked' => 0,
				'totalActive' => count($this->studentMapper->findAllActive()),
				'errors' => ['Die CSV-Datei muss eine Kopfzeile und mindestens eine Datenzeile enthalten.'],
			];
		}

		$delimiter = $this->detectDelimiter($nonEmptyLines[0]);
		$headers = array_map(
			static fn(?string $h): string => strtolower(trim((string)$h)),
			str_getcsv($nonEmptyLines[0], $delimiter)
		);

		$colFirst = $this->findColumnIndex($headers, ['vorname', 'firstname', 'first_name']);
		$colLast = $this->findColumnIndex($headers, ['nachname', 'familienname', 'lastname', 'last_name']);
		$colClass = $this->findColumnIndex($headers, ['klasse', 'kl', 'class', 'classname', 'class_name']);
		$colEmail = $this->findColumnIndex($headers, ['email', 'e-mail', 'mail', 'benutzername', 'upn', 'username']);
		$colSchkz = $this->findColumnIndex($headers, ['schkz', 'schuelerkennzahl', 'schülerkennzahl']);

		$missing = [];
		if ($colFirst === null) $missing[] = 'Vorname';
		if ($colLast === null) $missing[] = 'Nachname';
		if ($colClass === null) $missing[] = 'Klasse';
		if ($colEmail === null) $missing[] = 'E-Mail';

		if ($missing !== []) {
			return [
				'imported' => 0,
				'updated' => 0,
				'skipped' => 0,
				'linked' => 0,
				'totalActive' => count($this->studentMapper->findAllActive()),
				'errors' => ['Fehlende Spalten in der Kopfzeile: ' . implode(', ', $missing) . '.'],
			];
		}

		$imported = 0;
		$updated = 0;
		$skipped = 0;
		$linked = 0;
		$errors = [];
		$nowMs = (int)(microtime(true) * 1000);

		for ($i = 1; $i < count($nonEmptyLines); $i++) {
			$row = str_getcsv($nonEmptyLines[$i], $delimiter);
			$lineNum = $i + 1;

			$firstName = trim((string)($row[$colFirst] ?? ''));
			$lastName = trim((string)($row[$colLast] ?? ''));
			$className = trim((string)($row[$colClass] ?? ''));
			$email = strtolower(trim((string)($row[$colEmail] ?? '')));
			$schkz = $colSchkz !== null ? trim((string)($row[$colSchkz] ?? '')) : '';

			if ($firstName === '' || $lastName === '' || $className === '' || $email === '' || !str_contains($email, '@')) {
				$skipped++;
				$errors[] = "Zeile {$lineNum}: Vorname, Nachname, Klasse oder gültige E-Mail fehlt.";
				continue;
			}

			$existing = null;
			if ($schkz !== '') {
				$existing = $this->studentMapper->findBySchkz($schkz);
			}
			if ($existing === null) {
				$existing = $this->studentMapper->findByEmail($email);
			}

			$matchedNcUid = $this->findNcUidByEmail($email);

			if ($existing === null) {
				$student = new Student();
				$student->setFirstName(mb_substr($firstName, 0, 128));
				$student->setLastName(mb_substr($lastName, 0, 128));
				$student->setClassName(mb_substr($className, 0, 64));
				$student->setEmail(mb_substr($email, 0, 255));
				$student->setSchkz($schkz !== '' ? mb_substr($schkz, 0, 64) : null);
				$student->setNcUid($matchedNcUid);
				$student->setIsActive(1);
				$student->setCreatedAt($nowMs);
				$this->studentMapper->insert($student);
				$imported++;
				if ($matchedNcUid !== null) {
					$linked++;
				}
			} else {
				// Avoid unique email conflict if schkz matched a student whose email changed to one already used
				$emailConflict = $this->studentMapper->findByEmail($email);
				if ($emailConflict !== null && $emailConflict->getId() !== $existing->getId()) {
					$skipped++;
					$errors[] = "Zeile {$lineNum}: E-Mail {$email} ist bereits einem anderen Schüler zugeordnet.";
					continue;
				}

				$existing->setFirstName(mb_substr($firstName, 0, 128));
				$existing->setLastName(mb_substr($lastName, 0, 128));
				$existing->setClassName(mb_substr($className, 0, 64));
				$existing->setEmail(mb_substr($email, 0, 255));
				if ($schkz !== '') {
					$existing->setSchkz(mb_substr($schkz, 0, 64));
				}
				if (($existing->getNcUid() === null || $existing->getNcUid() === '') && $matchedNcUid !== null) {
					$existing->setNcUid($matchedNcUid);
					$linked++;
				}
				$existing->setIsActive(1);
				$this->studentMapper->update($existing);
				$updated++;
			}
		}

		// Schüler, die bisher über ihr Nextcloud-Konto geführt wurden, behalten
		// Kurse, Abgaben und Noten unter ihrem neuen Schlüssel.
		$migration = $this->keyMigrationService->migrateLinkedStudents();
		if ($migration['conflicts'] > 0) {
			array_unshift($errors, "{$migration['conflicts']} ältere Einträge wurden nicht übernommen, weil es unter dem importierten Schüler bereits neuere gibt (Details im Nextcloud-Protokoll).");
		}

		return [
			'imported' => $imported,
			'updated' => $updated,
			'skipped' => $skipped,
			'linked' => $linked,
			'totalActive' => count($this->studentMapper->findAllActive()),
			'errors' => array_slice($errors, 0, 20),
			'migrated' => $migration['students'],
		];
	}

	/**
	 * Returns the only enabled student account using this e-mail address, or null if the
	 * address is ambiguous or the account is already linked to an imported student.
	 */
	private function findNcUidByEmail(string $email): ?string {
		$matches = $this->userManager->getByEmail($email);
		if (count($matches) === 1) {
			$user = $matches[0];
			if (
				$user instanceof IUser
				&& $user->isEnabled()
				&& !$this->roleService->isTeacher($user->getUID())
				&& $this->studentMapper->findByNcUid($user->getUID()) === null
			) {
				return $user->getUID();
			}
		}
		return null;
	}

	private function detectDelimiter(string $headerLine): string {
		$counts = [
			';' => substr_count($headerLine, ';'),
			',' => substr_count($headerLine, ','),
			"\t" => substr_count($headerLine, "\t"),
		];
		arsort($counts);
		$best = array_key_first($counts);
		return ($best !== null && $counts[$best] > 0) ? $best : ';';
	}

	/**
	 * @param string[] $headers
	 * @param string[] $candidates
	 */
	private function findColumnIndex(array $headers, array $candidates): ?int {
		foreach ($headers as $idx => $header) {
			$clean = preg_replace('/[^a-z0-9äöüß_-]/u', '', $header) ?? $header;
			if (in_array($clean, $candidates, true)) {
				return $idx;
			}
		}
		return null;
	}
}
