<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Controller;

use DateTimeImmutable;
use DateTimeZone;
use OCA\SchoolManager\AppInfo\Application;
use OCA\SchoolManager\Db\Course;
use OCA\SchoolManager\Db\CourseMapper;
use OCA\SchoolManager\Db\CourseStudentMapper;
use OCA\SchoolManager\Db\ParticipationEntry;
use OCA\SchoolManager\Db\ParticipationEntryMapper;
use OCA\SchoolManager\Service\CourseAccessService;
use OCA\SchoolManager\Service\RoleService;
use OCA\SchoolManager\Service\StudentService;
use OCA\SchoolManager\Service\GradingService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Weekly Mitarbeit (+ / ~ / −) per course and ISO calendar week.
 * Toggle rule (like Notenmanager): same value again deletes the entry,
 * a different value replaces it, otherwise a new entry is created.
 */
class ParticipationController extends Controller {
	private const ALLOWED_VALUES = [
		ParticipationEntry::VALUE_PLUS,
		ParticipationEntry::VALUE_TILDE,
		ParticipationEntry::VALUE_MINUS,
	];

	public function __construct(
		IRequest $request,
		private readonly IUserSession $userSession,
		private readonly RoleService $roleService,
		private readonly CourseMapper $courseMapper,
		private readonly CourseStudentMapper $courseStudentMapper,
		private readonly ParticipationEntryMapper $participationMapper,
		private readonly StudentService $studentService,
		private readonly GradingService $gradingService,
		private readonly CourseAccessService $courseAccessService,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	public function index(int $id): JSONResponse {
		$course = $this->requireOwnCourse($id);
		if ($course instanceof JSONResponse) {
			return $course;
		}

		$date = $this->resolveDateParam();
		$week = $this->isoWeek($date);

		return new JSONResponse($this->buildWeekPayload($course, $week['weekNumber'], $week['year'], $date));
	}

	#[NoAdminRequired]
	public function matrix(int $id): JSONResponse {
		$course = $this->requireOwnCourse($id);
		if ($course instanceof JSONResponse) {
			return $course;
		}

		$endDateRaw = trim((string)($this->request->getParam('endDate') ?? ''));
		$endParsed = $endDateRaw !== '' ? DateTimeImmutable::createFromFormat('!Y-m-d', $endDateRaw) : false;
		$endDate = $endParsed !== false ? $endParsed->format('Y-m-d') : $this->todayVienna();

		$weeksCount = (int)$this->request->getParam('weeks', 8);
		$weeksCount = max(4, min(26, $weeksCount));
		$mode = (string)$this->request->getParam('mode', 'window');
		if ($mode !== 'all') {
			$mode = 'window';
		}

		$entries = $this->participationMapper->findByCourse($course->getId());
		$byStudentWeek = [];
		$weekTotalsByKey = [];
		$earliestStart = null;
		foreach ($entries as $entry) {
			$key = sprintf('%d-W%02d', $entry->getYear(), $entry->getWeekNumber());
			$byStudentWeek[$entry->getStudentUid()][$key] = [
				'value' => $entry->getValue(),
				'comment' => $entry->getComment(),
				'entryDate' => $entry->getEntryDate(),
			];
			if (!isset($weekTotalsByKey[$key])) {
				$weekTotalsByKey[$key] = ['plus' => 0, 'tilde' => 0, 'minus' => 0];
			}
			if (isset($weekTotalsByKey[$key][$entry->getValue()])) {
				$weekTotalsByKey[$key][$entry->getValue()]++;
			}
			// Mitternacht wie isoWeekStart() – sonst fällt im Modus „alle“ die aktuelle Woche weg.
			$isoStart = (new DateTimeImmutable('today', new DateTimeZone('Europe/Vienna')))
				->setISODate($entry->getYear(), $entry->getWeekNumber(), 1);
			if ($earliestStart === null || $isoStart < $earliestStart) {
				$earliestStart = $isoStart;
			}
		}

		$currentMonday = $this->isoWeekStart($this->todayVienna());
		$currentWeekInfo = $this->isoWeek($this->todayVienna());
		$currentKey = sprintf('%d-W%02d', $currentWeekInfo['year'], $currentWeekInfo['weekNumber']);

		$weekStarts = [];
		if ($mode === 'all') {
			$minStart = $currentMonday->modify('-7 weeks');
			$start = ($earliestStart !== null && $earliestStart < $minStart) ? $earliestStart : $minStart;
			$capStart = $currentMonday->modify('-51 weeks');
			if ($start < $capStart) {
				$start = $capStart;
			}
			for ($d = $start; $d <= $currentMonday; $d = $d->modify('+7 days')) {
				$weekStarts[] = $d;
			}
		} else {
			$endMonday = $this->isoWeekStart($endDate);
			for ($i = $weeksCount - 1; $i >= 0; $i--) {
				$weekStarts[] = $endMonday->modify("-{$i} weeks");
			}
		}

		$weeks = [];
		foreach ($weekStarts as $ws) {
			$wn = (int)$ws->format('W');
			$wy = (int)$ws->format('o');
			$key = sprintf('%d-W%02d', $wy, $wn);
			$we = $ws->modify('+6 days');
			$weeks[] = [
				'key' => $key,
				'weekNumber' => $wn,
				'weekYear' => $wy,
				'date' => $ws->format('Y-m-d'),
				'weekStart' => $ws->format('Y-m-d'),
				'weekEnd' => $we->format('Y-m-d'),
				'isCurrentWeek' => $key === $currentKey,
				'totals' => $weekTotalsByKey[$key] ?? ['plus' => 0, 'tilde' => 0, 'minus' => 0],
			];
		}

		$studentUids = $this->courseStudentMapper->findStudentUidsByCourseId($course->getId());
		$infoByUid = [];
		foreach ($this->studentService->resolveRosterByKeys($studentUids) as $row) {
			$infoByUid[$row['uid']] = $row;
		}
		$totalsByUid = $this->participationMapper->countGroupedByStudent($course->getId());
		$courseTotals = $this->participationMapper->countByCourse($course->getId());

		$students = [];
		foreach ($studentUids as $studentUid) {
			$info = $infoByUid[$studentUid] ?? null;
			$totals = $totalsByUid[$studentUid] ?? ['plus' => 0, 'tilde' => 0, 'minus' => 0];
			$entryMap = $byStudentWeek[$studentUid] ?? [];
			$students[] = [
				'studentUid' => $studentUid,
				'displayName' => $info['displayName'] ?? $studentUid,
				'email' => $info['email'] ?? null,
				'totals' => $totals,
				'score' => $this->gradingService->calculateParticipationScore($totals),
				'entries' => (object)$entryMap,
			];
		}

		return new JSONResponse([
			'courseId' => $course->getId(),
			'weeks' => $weeks,
			'totals' => $courseTotals,
			'courseScore' => $this->gradingService->calculateParticipationScore($courseTotals),
			'students' => $students,
		]);
	}

	#[NoAdminRequired]
	public function set(int $id): JSONResponse {
		$course = $this->requireOwnCourse($id);
		if ($course instanceof JSONResponse) {
			return $course;
		}

		$studentUid = trim((string)$this->request->getParam('studentUid', ''));
		$value = $this->request->getParam('value', null);
		$commentRaw = $this->request->getParam('comment', null);
		// Automatisch gespeicherte Kommentare dürfen den Eintrag nie wegschalten.
		$commentOnly = filter_var($this->request->getParam('commentOnly', false), FILTER_VALIDATE_BOOLEAN);

		if ($studentUid === '' || !$this->courseStudentMapper->isStudentInCourse($course->getId(), $studentUid)) {
			return new JSONResponse(['error' => 'Schüler gehört nicht zu diesem Unterricht.'], Http::STATUS_BAD_REQUEST);
		}

		$date = $this->resolveDateParam();
		$week = $this->isoWeek($date);
		$existing = $this->participationMapper->findByCourseStudentWeek(
			$course->getId(),
			$studentUid,
			$week['weekNumber'],
			$week['year'],
		);

		if ($value === null || $value === '') {
			// Explicit removal.
			if ($existing !== null) {
				$this->participationMapper->deleteById($existing->getId());
			}
		} elseif (in_array((string)$value, self::ALLOWED_VALUES, true)) {
			$comment = is_string($commentRaw) ? trim($commentRaw) : '';
			$comment = $comment !== '' ? mb_substr($comment, 0, 512) : null;

			if ($existing !== null && $existing->getValue() === (string)$value) {
				if ($comment !== ($existing->getComment() ?? null)) {
					// Comment-only edit: keep the entry, update the comment.
					$existing->setComment($comment);
					$existing->setEntryDate($date);
					$this->participationMapper->update($existing);
				} elseif (!$commentOnly) {
					// Same value and same comment again → toggle off (Notenmanager rule).
					$this->participationMapper->deleteById($existing->getId());
				}
			} elseif ($existing !== null) {
				$existing->setValue((string)$value);
				$existing->setComment($comment);
				$existing->setEntryDate($date);
				$this->participationMapper->update($existing);
			} else {
				$entry = new ParticipationEntry();
				$entry->setCourseId($course->getId());
				$entry->setStudentUid($studentUid);
				$entry->setEntryDate($date);
				$entry->setWeekNumber($week['weekNumber']);
				$entry->setYear($week['year']);
				$entry->setValue((string)$value);
				$entry->setComment($comment);
				$entry->setCreatedAt((int)(microtime(true) * 1000));
				$this->participationMapper->insert($entry);
			}
		} else {
			return new JSONResponse(['error' => 'Ungültiger Mitarbeitswert.'], Http::STATUS_BAD_REQUEST);
		}

		return new JSONResponse($this->buildWeekPayload($course, $week['weekNumber'], $week['year'], $date));
	}

	/**
	 * @return array<string, mixed>
	 */
	private function buildWeekPayload(Course $course, int $weekNumber, int $weekYear, string $focusDate): array {
		$studentUids = $this->courseStudentMapper->findStudentUidsByCourseId($course->getId());
		$infoByUid = [];
		foreach ($this->studentService->resolveRosterByKeys($studentUids) as $row) {
			$infoByUid[$row['uid']] = $row;
		}

		$entriesByUid = [];
		foreach ($this->participationMapper->findByCourseWeek($course->getId(), $weekNumber, $weekYear) as $entry) {
			$entriesByUid[$entry->getStudentUid()] = $entry;
		}
		$totalsByUid = $this->participationMapper->countGroupedByStudent($course->getId());
		$courseTotals = $this->participationMapper->countByCourse($course->getId());

		$students = [];
		foreach ($studentUids as $studentUid) {
			$info = $infoByUid[$studentUid] ?? null;
			$entry = $entriesByUid[$studentUid] ?? null;
			$totals = $totalsByUid[$studentUid] ?? ['plus' => 0, 'tilde' => 0, 'minus' => 0];
			$students[] = [
				'studentUid' => $studentUid,
				'displayName' => $info['displayName'] ?? $studentUid,
				'email' => $info['email'] ?? null,
				'value' => $entry?->getValue(),
				'comment' => $entry?->getComment(),
				'entryDate' => $entry?->getEntryDate(),
				'totals' => $totals,
				'score' => $this->gradingService->calculateParticipationScore($totals),
			];
		}

		$weekStart = $this->isoWeekStart($focusDate);
		$weekEnd = $weekStart->modify('+6 days');
		$currentWeek = $this->isoWeek($this->todayVienna());

		return [
			'courseId' => $course->getId(),
			'weekNumber' => $weekNumber,
			'weekYear' => $weekYear,
			'weekStart' => $weekStart->format('Y-m-d'),
			'weekEnd' => $weekEnd->format('Y-m-d'),
			'isCurrentWeek' => $currentWeek['weekNumber'] === $weekNumber && $currentWeek['year'] === $weekYear,
			'totals' => $courseTotals,
			'courseScore' => $this->gradingService->calculateParticipationScore($courseTotals),
			'students' => $students,
		];
	}

	/**
	 * @return Course|JSONResponse
	 */
	private function requireOwnCourse(int $id): Course|JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen die Mitarbeit erfassen.'], Http::STATUS_FORBIDDEN);
		}

		$course = $this->courseMapper->findById($id);
		if ($course === null || !$this->courseAccessService->canTeachCourse($course, $uid)) {
			return new JSONResponse(['error' => 'Unterricht nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}
		return $course;
	}

	private function resolveDateParam(): string {
		$raw = trim((string)($this->request->getParam('date') ?? ''));
		if ($raw === '') {
			return $this->todayVienna();
		}
		$parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $raw);
		if ($parsed === false) {
			return $this->todayVienna();
		}
		return $parsed->format('Y-m-d');
	}

	/**
	 * @return array{weekNumber: int, year: int}
	 */
	private function isoWeek(string $date): array {
		$d = new DateTimeImmutable($date, new DateTimeZone('Europe/Vienna'));
		return [
			'weekNumber' => (int)$d->format('W'),
			'year' => (int)$d->format('o'),
		];
	}

	private function isoWeekStart(string $date): DateTimeImmutable {
		$d = new DateTimeImmutable($date, new DateTimeZone('Europe/Vienna'));
		$dow = (int)$d->format('N');
		return $d->modify('-' . ($dow - 1) . ' days');
	}

	private function todayVienna(): string {
		return (new DateTimeImmutable('now', new DateTimeZone('Europe/Vienna')))->format('Y-m-d');
	}
}
