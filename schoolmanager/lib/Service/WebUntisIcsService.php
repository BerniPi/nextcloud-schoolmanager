<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Service;

use DateTimeImmutable;
use DateTimeZone;
use OCA\SchoolManager\AppInfo\Application;
use OCA\SchoolManager\Db\Course;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\LocalServerException;
use OCP\ICacheFactory;
use OCP\IConfig;
use RuntimeException;
use Throwable;

/**
 * Liest und parst das persönliche WebUntis-ICS-Abo je Lehrkraft, ordnet
 * Unterrichtsstunden und erkannte Prüfungstermine (Schularbeiten, Tests,
 * Überprüfungen, mündliche Prüfungen) den Kursen zu.
 */
class WebUntisIcsService {
	private const CACHE_PREFIX = 'schoolmanager_ics';
	private const CACHE_TTL_SEC = 900;
	private const MAX_ICS_BYTES = 10 * 1024 * 1024;

	public function __construct(
		private readonly IConfig $config,
		private readonly IClientService $clientService,
		private readonly ICacheFactory $cacheFactory,
	) {
	}

	public function getTeacherIcsUrl(string $teacherUid): string {
		if ($teacherUid === '') {
			return '';
		}
		return trim($this->config->getUserValue($teacherUid, Application::APP_ID, 'webuntis_ics_url', ''));
	}

	public function normalizeUrl(string $raw): string {
		$url = trim($raw);
		if ($url === '') {
			return '';
		}
		if (stripos($url, 'webcal://') === 0) {
			$url = 'https://' . substr($url, 9);
		}
		if (preg_match('#^https?://#i', $url) !== 1) {
			throw new RuntimeException('Die WebUntis-ICS-URL muss mit https://, http:// oder webcal:// beginnen.');
		}
		return $url;
	}

	/**
	 * @return array{configured: bool, eventCount: int, examCount: int}
	 */
	public function testAndSaveIcsUrl(string $teacherUid, string $rawUrl): array {
		$normalized = $this->normalizeUrl($rawUrl);
		$previous = $this->getTeacherIcsUrl($teacherUid);
		if ($previous !== '' && $previous !== $normalized) {
			$this->cacheFactory->createDistributed(self::CACHE_PREFIX)->remove(hash('sha256', $previous));
		}
		if ($normalized === '') {
			$this->config->deleteUserValue($teacherUid, Application::APP_ID, 'webuntis_ics_url');
			return [
				'configured' => false,
				'eventCount' => 0,
				'examCount' => 0,
			];
		}

		$rawIcs = $this->fetchIcs($normalized, true);
		$events = $this->parseIcs($rawIcs);
		$this->config->setUserValue($teacherUid, Application::APP_ID, 'webuntis_ics_url', $normalized);

		$examCount = 0;
		foreach ($events as $ev) {
			if ($ev['examKind'] !== null) {
				$examCount++;
			}
		}

		return [
			'configured' => true,
			'eventCount' => count($events),
			'examCount' => $examCount,
		];
	}

	/**
	 * @return array{
	 *   configured: bool,
	 *   nextLessons: list<array<string, mixed>>,
	 *   upcomingExams: list<array<string, mixed>>,
	 *   matchedCount: int,
	 *   sampleTitles: list<string>,
	 *   error?: string
	 * }
	 */
	public function getCourseTimetable(string $teacherUid, Course $course): array {
		$url = $this->getTeacherIcsUrl($teacherUid);
		if ($url === '') {
			return [
				'configured' => false,
				'nextLessons' => [],
				'upcomingExams' => [],
				'matchedCount' => 0,
				'sampleTitles' => [],
			];
		}

		try {
			$raw = $this->fetchIcs($url, false);
			$events = $this->parseIcs($raw);
		} catch (RuntimeException $e) {
			return [
				'configured' => true,
				'nextLessons' => [],
				'upcomingExams' => [],
				'matchedCount' => 0,
				'sampleTitles' => [],
				'error' => $e->getMessage(),
			];
		}

		$tz = new DateTimeZone('Europe/Vienna');
		$now = new DateTimeImmutable('now', $tz);
		$nowTs = $now->getTimestamp();
		$todayStartTs = $now->setTime(0, 0, 0)->getTimestamp();
		$examHorizonTs = $now->modify('+120 days')->getTimestamp();

		$matched = $this->filterEventsForCourse($events, $course);

		$nextLessons = [];
		$upcomingExams = [];
		foreach ($matched['lessons'] as $ev) {
			if ($ev['startTs'] >= $nowTs && count($nextLessons) < 6 && $ev['allDay'] === false) {
				$nextLessons[] = $this->formatEvent($ev);
			}
		}
		foreach ($matched['exams'] as $ev) {
			if ($ev['startTs'] >= $todayStartTs && $ev['startTs'] <= $examHorizonTs) {
				$upcomingExams[] = $this->formatEvent($ev);
			}
		}

		return [
			'configured' => true,
			'nextLessons' => $nextLessons,
			'upcomingExams' => $upcomingExams,
			'matchedCount' => count($matched['lessons']),
			'sampleTitles' => $matched['lessons'] === [] ? $this->sampleTitles($events) : [],
		];
	}

	/**
	 * Lädt den Kalender über den Nextcloud-HTTP-Client: Der verweigert Adressen im internen Netz,
	 * auch nach Weiterleitungen. Zwischengespeichert wird nur im Speicher-Cache, nie als Datei.
	 */
	public function fetchIcs(string $url, bool $forceRefresh = false): string {
		$cache = $this->cacheFactory->createDistributed(self::CACHE_PREFIX);
		$cacheKey = hash('sha256', $url);
		if (!$forceRefresh) {
			$cached = $cache->get($cacheKey);
			if (is_string($cached) && $cached !== '') {
				return $cached;
			}
		}

		try {
			$response = $this->clientService->newClient()->get($url, [
				'timeout' => 12,
				'connect_timeout' => 5,
				'headers' => ['Accept' => 'text/calendar, text/plain, */*'],
			]);
			$raw = (string)$response->getBody();
		} catch (LocalServerException) {
			throw new RuntimeException('Diese Adresse liegt im internen Netz und ist nicht erlaubt.');
		} catch (Throwable $e) {
			// Keine Originalmeldung: Sie enthält die geheime Kalender-URL.
			$code = (int)$e->getCode();
			throw new RuntimeException($code >= 400 ? "WebUntis-ICS antwortete mit HTTP {$code}." : 'WebUntis-ICS nicht erreichbar.');
		}
		if (strlen($raw) > self::MAX_ICS_BYTES) {
			throw new RuntimeException('Der Kalender ist zu groß (höchstens 10 MB).');
		}
		if (stripos($raw, 'BEGIN:VCALENDAR') === false) {
			throw new RuntimeException('Die URL liefert keine gültige iCalendar-Datei (BEGIN:VCALENDAR fehlt).');
		}

		$cache->set($cacheKey, $raw, self::CACHE_TTL_SEC);
		return $raw;
	}

	/**
	 * @return list<array{
	 *   summary: string,
	 *   description: string,
	 *   location: string,
	 *   categories: string,
	 *   date: string,
	 *   startTime: string|null,
	 *   endTime: string|null,
	 *   allDay: bool,
	 *   startTs: int,
	 *   examKind: string|null
	 * }>
	 */
	public function parseIcs(string $raw): array {
		$normalized = str_replace(["\r\n", "\r"], "\n", $raw);
		$unfolded = preg_replace("/\n[ \t]/", '', $normalized) ?? $normalized;
		$lines = explode("\n", $unfolded);

		$tz = new DateTimeZone('Europe/Vienna');
		$events = [];
		$inEvent = false;
		$current = [];

		foreach ($lines as $line) {
			$trimmed = trim($line);
			if ($trimmed === 'BEGIN:VEVENT') {
				$inEvent = true;
				$current = [];
				continue;
			}
			if ($trimmed === 'END:VEVENT') {
				$inEvent = false;
				$status = strtoupper(trim((string)($current['STATUS']['value'] ?? '')));
				if ($status !== 'CANCELLED' && isset($current['DTSTART'])) {
					$start = $this->parseIcsDate($current['DTSTART']['value'], $current['DTSTART']['params'], $tz);
					if ($start !== null) {
						$end = isset($current['DTEND'])
							? $this->parseIcsDate($current['DTEND']['value'], $current['DTEND']['params'], $tz)
							: null;
						$summary = $this->unescapeIcsText((string)($current['SUMMARY']['value'] ?? ''));
						$description = $this->unescapeIcsText((string)($current['DESCRIPTION']['value'] ?? ''));
						$location = $this->unescapeIcsText((string)($current['LOCATION']['value'] ?? ''));
						$categories = $this->unescapeIcsText((string)($current['CATEGORIES']['value'] ?? ''));

						$events[] = [
							'summary' => $summary,
							'description' => $description,
							'location' => $location,
							'categories' => $categories,
							'date' => $start['date'],
							'startTime' => $start['allDay'] ? null : $start['time'],
							'endTime' => ($end !== null && !$end['allDay']) ? $end['time'] : null,
							'allDay' => $start['allDay'],
							'startTs' => $start['ts'],
							'examKind' => $this->detectExamKind($summary, $description, $categories),
						];
					}
				}
				continue;
			}
			if (!$inEvent || $line === '') {
				continue;
			}

			$colonPos = strpos($line, ':');
			if ($colonPos === false) {
				continue;
			}
			$propPart = substr($line, 0, $colonPos);
			$valuePart = substr($line, $colonPos + 1);
			$segments = explode(';', $propPart);
			$name = strtoupper(trim($segments[0]));
			$params = [];
			for ($i = 1; $i < count($segments); $i++) {
				$eqPos = strpos($segments[$i], '=');
				if ($eqPos !== false) {
					$pKey = strtoupper(trim(substr($segments[$i], 0, $eqPos)));
					$pVal = trim(substr($segments[$i], $eqPos + 1));
					$params[$pKey] = $pVal;
				}
			}
			$current[$name] = ['value' => trim($valuePart), 'params' => $params];
		}

		usort($events, static fn (array $a, array $b): int => $a['startTs'] <=> $b['startTs']);
		return $events;
	}

	public function detectExamKind(string $summary, string $description, string $categories): ?string {
		$original = $summary . ' ' . $description . ' ' . $categories;
		$haystack = mb_strtolower($original, 'UTF-8');
		// „SA“ nur in Großbuchstaben: „Sa“ ist der Samstag.
		if (preg_match('/schularbeit|\bklausur\b/u', $haystack) === 1 || preg_match('/\bSA\b/u', $original) === 1) {
			return 'schularbeit';
		}
		if (preg_match('/\b(überprüfung|ueberpruefung|mitarbeitsüberprüfung|mü|kurztest|quiz|vokabeltest|diktat)\b/u', $haystack) === 1) {
			return 'ueberpruefung';
		}
		// Auch zusammengesetzt („Mathematiktest“), aber nicht „Protest“ oder „Attest“.
		if (preg_match('/(?<!\bpro)(?<!\bat)test\b|\b(klassenarbeit|lernzielkontrolle|wiederholung)\b/u', $haystack) === 1) {
			return 'test';
		}
		if (preg_match('/\b(mündliche prüfung|muendliche pruefung|prüfung|referat|präsentation)\b/u', $haystack) === 1) {
			return 'muendlich';
		}
		return null;
	}

	/**
	 * Termine eines Unterrichts. Ein Termin muss Fach UND Klasse (oder die Schülergruppe) nennen;
	 * ohne Treffer bleibt die Liste leer, statt fremde Stunden derselben Klasse zu zeigen.
	 *
	 * Fach: das WebUntis-Kürzel der Verknüpfung oder das Fach wie eingegeben.
	 *
	 * @param list<array<string, mixed>> $events
	 * @return array{lessons: list<array<string, mixed>>, exams: list<array<string, mixed>>}
	 */
	public function filterEventsForCourse(array $events, Course $course): array {
		$subjectName = trim($course->getSubject());
		$subjects = array_values(array_filter([trim((string)$course->getUntisSubject()), $subjectName], static fn (string $s): bool => $s !== ''));
		$group = trim((string)$course->getUntisGroup());
		$classes = $course->getUntisClassList();
		if ($classes === []) {
			$classes = $this->classesFromLabel($course->getGroupId());
		}

		$withGroup = [];
		$allClasses = [];
		$anyClass = [];
		/** @var list<array{event: array<string, mixed>, exact: bool, foreignGroup: bool}> $exams */
		$exams = [];
		$hasRegularLesson = false;
		// Es gibt normale Stunden, die genau die Gruppe bzw. alle Klassen nennen.
		$hasExactLesson = false;
		foreach ($events as $ev) {
			$text = $ev['summary'] . ' ' . $ev['description'] . ' ' . $ev['categories'];
			$hasGroup = $group !== '' && $this->containsToken($text, $group);
			$hits = count(array_filter($classes, fn (string $c): bool => $this->containsToken($text, $c)));
			if (!$hasGroup && $hits === 0) {
				continue;
			}
			$isExam = $ev['examKind'] !== null;
			$hasSubject = array_filter($subjects, fn (string $s): bool => $this->containsToken($text, $s)) !== []
				// Prüfungstitel dürfen das ausgeschriebene Fach auch zusammengesetzt nennen („Mathematiktest“).
				|| ($isExam && mb_strlen($subjectName, 'UTF-8') >= 4 && mb_stripos($text, $subjectName, 0, 'UTF-8') !== false);
			if (!$hasSubject) {
				continue;
			}
			$exact = $hasGroup || ($hits > 0 && $hits === count($classes));
			if ($isExam) {
				$exams[] = ['event' => $ev, 'exact' => $exact, 'foreignGroup' => $group !== '' && !$hasGroup && $this->namesOtherGroup($text, $classes)];
			} else {
				$hasRegularLesson = true;
				$hasExactLesson = $hasExactLesson || $exact;
			}
			$anyClass[] = $ev;
			if ($hasGroup) {
				$withGroup[] = $ev;
			}
			if ($hits > 0 && $hits === count($classes)) {
				$allClasses[] = $ev;
			}
		}

		// Nur Prüfungen, keine einzige normale Stunde: Das Fachkürzel fehlt → Hinweis statt falscher „nächster Stunde“.
		$lessons = $hasRegularLesson ? ($withGroup ?: ($allClasses ?: $anyClass)) : [];
		// Prüfungen anderer Gruppen weglassen. Nennt eine Prüfung nur einen Teil der Klassen, gehört sie zu
		// einem anderen Unterricht, sofern der Kalender die eigenen Stunden mit allen Klassen führt.
		$ownExams = array_filter($exams, static fn (array $e): bool => !$e['foreignGroup'] && ($e['exact'] || !$hasExactLesson));
		return ['lessons' => $lessons, 'exams' => array_values(array_column($ownExams, 'event'))];
	}

	/**
	 * Nennt der Text eine Schülergruppe dieser Klassen („3b_INF1“, „4b4e_RK“)? Nur aufrufen, wenn die eigene fehlt.
	 *
	 * @param list<string> $classes
	 */
	private function namesOtherGroup(string $text, array $classes): bool {
		preg_match_all('/[\p{L}\p{N}]+(?:_[\p{L}\p{N}]+)+/u', $text, $matches);
		foreach ($matches[0] as $token) {
			foreach ($classes as $class) {
				if (mb_stripos($token, $class, 0, 'UTF-8') !== false) {
					return true;
				}
			}
		}
		return false;
	}

	/** Ganzes Wort, ohne Groß/Klein: „PH“ in „PH 3B“, aber nicht in „PHIL 3B“. */
	private function containsToken(string $text, string $token): bool {
		return preg_match('/(?<![\p{L}\p{N}])' . preg_quote($token, '/') . '(?![\p{L}\p{N}])/iu', $text) === 1;
	}

	/**
	 * Klassen aus der frei eingegebenen Bezeichnung: „3B Gr. 1“ → 3B, „7A/7B WPF“ → 7A, 7B.
	 * Ohne Klassenmuster gilt die ganze Bezeichnung.
	 *
	 * @return list<string>
	 */
	private function classesFromLabel(string $label): array {
		if (preg_match_all('/(?<![\p{L}\p{N}])\d{1,2}\p{L}{1,6}(?![\p{L}\p{N}])/u', $label, $m) > 0) {
			return array_values(array_unique($m[0]));
		}
		return trim($label) !== '' ? [trim($label)] : [];
	}

	/**
	 * Einige Termintitel als Hilfe, wenn kein Termin zum Unterricht passt.
	 *
	 * @param list<array<string, mixed>> $events
	 * @return list<string>
	 */
	private function sampleTitles(array $events): array {
		$titles = array_filter(array_column($events, 'summary'), static fn (string $s): bool => $s !== '');
		return array_slice(array_values(array_unique($titles)), 0, 8);
	}

	/**
	 * @param array<string, string> $params
	 * @return array{date: string, time: string, allDay: bool, ts: int}|null
	 */
	private function parseIcsDate(string $value, array $params, DateTimeZone $targetTz): ?array {
		$clean = trim($value);
		$isDateOnly = ($params['VALUE'] ?? '') === 'DATE' || preg_match('/^\d{8}$/', $clean) === 1;
		if ($isDateOnly && preg_match('/^(\d{4})(\d{2})(\d{2})$/', $clean, $m) === 1) {
			$dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', "{$m[1]}-{$m[2]}-{$m[3]} 00:00:00", $targetTz);
			if ($dt === false) {
				return null;
			}
			return [
				'date' => $dt->format('Y-m-d'),
				'time' => '00:00',
				'allDay' => true,
				'ts' => $dt->getTimestamp(),
			];
		}

		if (preg_match('/^(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})(Z?)$/', $clean, $m) === 1) {
			$isUtc = $m[7] === 'Z';
			$sourceTz = $isUtc ? new DateTimeZone('UTC') : $this->resolveTz($params['TZID'] ?? '', $targetTz);
			$dt = DateTimeImmutable::createFromFormat(
				'Y-m-d H:i:s',
				"{$m[1]}-{$m[2]}-{$m[3]} {$m[4]}:{$m[5]}:{$m[6]}",
				$sourceTz,
			);
			if ($dt === false) {
				return null;
			}
			$local = $dt->setTimezone($targetTz);
			return [
				'date' => $local->format('Y-m-d'),
				'time' => $local->format('H:i'),
				'allDay' => false,
				'ts' => $local->getTimestamp(),
			];
		}

		return null;
	}

	private function resolveTz(string $tzid, DateTimeZone $fallback): DateTimeZone {
		if ($tzid === '') {
			return $fallback;
		}
		try {
			return new DateTimeZone($tzid);
		} catch (\Throwable) {
			return $fallback;
		}
	}

	private function unescapeIcsText(string $text): string {
		return trim(str_replace(['\\n', '\\N', '\\,', '\\;', '\\\\'], ["\n", "\n", ',', ';', '\\'], $text));
	}

	/**
	 * @param array<string, mixed> $ev
	 * @return array<string, mixed>
	 */
	private function formatEvent(array $ev): array {
		return [
			'summary' => $ev['summary'],
			'description' => $ev['description'],
			'location' => $ev['location'],
			'date' => $ev['date'],
			'startTime' => $ev['startTime'],
			'endTime' => $ev['endTime'],
			'allDay' => $ev['allDay'],
			'examKind' => $ev['examKind'],
		];
	}
}
