<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Service;

use DateTimeImmutable;
use DateTimeZone;
use OCA\SchoolManager\AppInfo\Application;
use OCA\SchoolManager\Db\Course;
use OCP\IConfig;
use RuntimeException;

/**
 * Liest und parst das persönliche WebUntis-ICS-Abo je Lehrkraft, ordnet
 * Unterrichtsstunden und erkannte Prüfungstermine (Schularbeiten, Tests,
 * Überprüfungen, mündliche Prüfungen) den Kursen zu.
 */
class WebUntisIcsService {
	private const CACHE_TTL_SEC = 900;

	public function __construct(
		private readonly IConfig $config,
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
	 * @return array{configured: bool, icsUrl: string, eventCount: int, examCount: int}
	 */
	public function testAndSaveIcsUrl(string $teacherUid, string $rawUrl): array {
		$normalized = $this->normalizeUrl($rawUrl);
		if ($normalized === '') {
			$this->config->deleteUserValue($teacherUid, Application::APP_ID, 'webuntis_ics_url');
			return [
				'configured' => false,
				'icsUrl' => '',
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
			'icsUrl' => $normalized,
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
		foreach ($matched as $ev) {
			if ($ev['startTs'] >= $nowTs && count($nextLessons) < 6 && $ev['allDay'] === false) {
				$nextLessons[] = $this->formatEvent($ev);
			}
			if ($ev['examKind'] !== null && $ev['startTs'] >= $todayStartTs && $ev['startTs'] <= $examHorizonTs) {
				$upcomingExams[] = $this->formatEvent($ev);
			}
		}

		return [
			'configured' => true,
			'nextLessons' => $nextLessons,
			'upcomingExams' => $upcomingExams,
			'matchedCount' => count($matched),
		];
	}

	public function fetchIcs(string $url, bool $forceRefresh = false): string {
		$cacheFile = sys_get_temp_dir() . '/sm_ics_' . hash('sha256', $url) . '.cache';
		if (!$forceRefresh && is_file($cacheFile)) {
			$mtime = @filemtime($cacheFile);
			if ($mtime !== false && (time() - $mtime) < self::CACHE_TTL_SEC) {
				$cached = @file_get_contents($cacheFile);
				if (is_string($cached) && $cached !== '') {
					return $cached;
				}
			}
		}

		$ch = curl_init($url);
		if ($ch === false) {
			throw new RuntimeException('HTTP-Client konnte nicht initialisiert werden.');
		}
		curl_setopt($ch, CURLOPT_HTTPHEADER, ['Accept: text/calendar, text/plain, */*']);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
		curl_setopt($ch, CURLOPT_TIMEOUT, 12);
		curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);

		$raw = curl_exec($ch);
		$errno = curl_errno($ch);
		$errStr = curl_error($ch);
		$status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
		curl_close($ch);

		if ($errno !== 0 || !is_string($raw)) {
			throw new RuntimeException('WebUntis-ICS nicht erreichbar: ' . ($errStr !== '' ? $errStr : 'Verbindungsfehler'));
		}
		if ($status < 200 || $status >= 300) {
			throw new RuntimeException("WebUntis-ICS antwortete mit HTTP {$status}.");
		}
		if (stripos($raw, 'BEGIN:VCALENDAR') === false) {
			throw new RuntimeException('Die URL liefert keine gültige iCalendar-Datei (BEGIN:VCALENDAR fehlt).');
		}

		@file_put_contents($cacheFile, $raw);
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
		$haystack = mb_strtolower($summary . ' ' . $description . ' ' . $categories, 'UTF-8');
		if (preg_match('/\b(schularbeit|klausur|sa)\b/u', $haystack) === 1 || str_contains($haystack, 'schularbeit')) {
			return 'schularbeit';
		}
		if (preg_match('/\b(überprüfung|ueberpruefung|mitarbeitsüberprüfung|mü|kurztest|quiz|vokabeltest|diktat)\b/u', $haystack) === 1) {
			return 'ueberpruefung';
		}
		if (preg_match('/\b(test|klassenarbeit|lernzielkontrolle|wiederholung)\b/u', $haystack) === 1) {
			return 'test';
		}
		if (preg_match('/\b(mündliche prüfung|muendliche pruefung|prüfung|referat|präsentation)\b/u', $haystack) === 1) {
			return 'muendlich';
		}
		return null;
	}

	/**
	 * @param list<array<string, mixed>> $events
	 * @return list<array<string, mixed>>
	 */
	private function filterEventsForCourse(array $events, Course $course): array {
		$groupTokens = array_values(array_filter(
			preg_split('/[\s,~\/]+/', mb_strtolower($course->getGroupId(), 'UTF-8')) ?: [],
			static fn (string $t): bool => mb_strlen($t, 'UTF-8') >= 2,
		));
		$subjectLower = mb_strtolower(trim($course->getSubject()), 'UTF-8');
		$subjectPrefix = mb_strlen($subjectLower, 'UTF-8') >= 3 ? mb_substr($subjectLower, 0, 3, 'UTF-8') : $subjectLower;

		$strictMatches = [];
		$classMatches = [];

		foreach ($events as $ev) {
			$text = mb_strtolower($ev['summary'] . ' ' . $ev['description'], 'UTF-8');
			$matchesClass = $groupTokens === [];
			foreach ($groupTokens as $tok) {
				if (preg_match('/(^|[^a-z0-9äöüß])' . preg_quote($tok, '/') . '([^a-z0-9äöüß]|$)/u', $text) === 1) {
					$matchesClass = true;
					break;
				}
			}
			if (!$matchesClass) {
				continue;
			}
			$classMatches[] = $ev;

			$matchesSubject = $subjectLower === ''
				|| str_contains($text, $subjectLower)
				|| ($subjectPrefix !== '' && preg_match('/\b' . preg_quote($subjectPrefix, '/') . '/u', $text) === 1);
			if ($matchesSubject) {
				$strictMatches[] = $ev;
			}
		}

		return $strictMatches !== [] ? $strictMatches : $classMatches;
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
