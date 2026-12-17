<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Controller;

use DateTimeImmutable;
use DateTimeZone;
use OCA\SchoolManager\AppInfo\Application;
use OCA\SchoolManager\Db\Course;
use OCA\SchoolManager\Db\CourseMapper;
use OCA\SchoolManager\Db\CourseStudentMapper;
use OCA\SchoolManager\Db\Observation;
use OCA\SchoolManager\Db\ObservationMapper;
use OCA\SchoolManager\Db\ObservationScore;
use OCA\SchoolManager\Db\ObservationScoreMapper;
use OCA\SchoolManager\Service\CourseAccessService;
use OCA\SchoolManager\Service\GradingService;
use OCA\SchoolManager\Service\RoleService;
use OCA\SchoolManager\Service\StudentService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Überprüfungen: punktuelle Mitarbeitsbeobachtungen (Tafelübung, Stationenarbeit,
 * mündliche Wiederholung …) mit Punkten je Schüler.
 */
class ObservationController extends Controller {
	public function __construct(
		IRequest $request,
		private readonly IUserSession $userSession,
		private readonly RoleService $roleService,
		private readonly CourseMapper $courseMapper,
		private readonly CourseStudentMapper $courseStudentMapper,
		private readonly ObservationMapper $observationMapper,
		private readonly ObservationScoreMapper $observationScoreMapper,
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

		$studentUids = $this->courseStudentMapper->findStudentUidsByCourseId($course->getId());
		$infoByUid = [];
		foreach ($this->studentService->resolveRosterByKeys($studentUids) as $row) {
			$infoByUid[$row['uid']] = $row;
		}

		$observations = [];
		foreach ($this->observationMapper->findByCourseId($course->getId()) as $observation) {
			$scoresByUid = [];
			foreach ($this->observationScoreMapper->findByObservationId($observation->getId()) as $score) {
				$scoresByUid[$score->getStudentUid()] = $score;
			}

			$students = [];
			foreach ($studentUids as $studentUid) {
				$info = $infoByUid[$studentUid] ?? null;
				$score = $scoresByUid[$studentUid] ?? null;
				$students[] = [
					'studentUid' => $studentUid,
					'displayName' => $info['displayName'] ?? $studentUid,
					'points' => $score?->getPoints(),
					'note' => $score?->getNote(),
				];
			}

			$observations[] = array_merge($observation->toArray(), ['students' => $students]);
		}

		return new JSONResponse([
			'observations' => $observations,
			'gradeLabels' => GradingService::GRADE_LABELS,
		]);
	}

	#[NoAdminRequired]
	public function create(int $id): JSONResponse {
		$course = $this->requireOwnCourse($id);
		if ($course instanceof JSONResponse) {
			return $course;
		}

		$title = trim((string)$this->request->getParam('title', ''));
		$date = trim((string)$this->request->getParam('date', ''));
		$maxPoints = $this->request->getParam('maxPoints', null);
		$descriptionRaw = $this->request->getParam('description', null);
		$noteRaw = $this->request->getParam('note', null);

		if ($title === '' || mb_strlen($title) > 255) {
			return new JSONResponse(['error' => 'Titel erforderlich (max. 255 Zeichen).'], Http::STATUS_BAD_REQUEST);
		}
		$parsedDate = $this->parseDate($date);
		if ($parsedDate === null) {
			return new JSONResponse(['error' => 'Gültiges Datum (Jahr-Monat-Tag) erforderlich.'], Http::STATUS_BAD_REQUEST);
		}
		if (!is_numeric($maxPoints) || (float)$maxPoints <= 0 || (float)$maxPoints > 1000) {
			return new JSONResponse(['error' => 'Maximalpunkte müssen zwischen 0,1 und 1000 liegen.'], Http::STATUS_BAD_REQUEST);
		}

		$observation = new Observation();
		$observation->setCourseId($course->getId());
		$observation->setTitle($title);
		$observation->setDate($parsedDate);
		$observation->setMaxPoints((float)$maxPoints);
		$observation->setDescription($this->cleanText($descriptionRaw, 2000));
		$observation->setNote($this->cleanText($noteRaw, 2000));
		$observation->setCreatedAt((int)(microtime(true) * 1000));

		$saved = $this->observationMapper->insert($observation);

		return new JSONResponse(['observation' => $saved->toArray()], Http::STATUS_CREATED);
	}

	#[NoAdminRequired]
	public function update(int $id): JSONResponse {
		$observation = $this->requireOwnObservation($id);
		if ($observation instanceof JSONResponse) {
			return $observation;
		}

		$title = trim((string)$this->request->getParam('title', ''));
		$date = trim((string)$this->request->getParam('date', $observation->getDate()));
		$maxPoints = $this->request->getParam('maxPoints', $observation->getMaxPoints());
		// Missing params keep the existing texts; an empty string clears them.
		$descriptionRaw = $this->request->getParam('description', $observation->getDescription());
		$noteRaw = $this->request->getParam('note', $observation->getNote());

		if ($title === '' || mb_strlen($title) > 255) {
			return new JSONResponse(['error' => 'Titel erforderlich (max. 255 Zeichen).'], Http::STATUS_BAD_REQUEST);
		}
		$parsedDate = $this->parseDate($date);
		if ($parsedDate === null) {
			return new JSONResponse(['error' => 'Gültiges Datum (Jahr-Monat-Tag) erforderlich.'], Http::STATUS_BAD_REQUEST);
		}
		if (!is_numeric($maxPoints) || (float)$maxPoints <= 0 || (float)$maxPoints > 1000) {
			return new JSONResponse(['error' => 'Maximalpunkte müssen zwischen 0,1 und 1000 liegen.'], Http::STATUS_BAD_REQUEST);
		}

		$observation->setTitle($title);
		$observation->setDate($parsedDate);
		$observation->setMaxPoints((float)$maxPoints);
		$observation->setDescription($this->cleanText($descriptionRaw, 2000));
		$observation->setNote($this->cleanText($noteRaw, 2000));
		$this->observationMapper->update($observation);

		return new JSONResponse(['observation' => $observation->toArray()]);
	}

	#[NoAdminRequired]
	public function destroy(int $id): JSONResponse {
		$observation = $this->requireOwnObservation($id);
		if ($observation instanceof JSONResponse) {
			return $observation;
		}

		$this->observationScoreMapper->deleteByObservationId($observation->getId());
		$this->observationMapper->delete($observation);

		return new JSONResponse(['ok' => true]);
	}

	#[NoAdminRequired]
	public function score(int $id): JSONResponse {
		$observation = $this->requireOwnObservation($id);
		if ($observation instanceof JSONResponse) {
			return $observation;
		}

		$studentUid = trim((string)$this->request->getParam('studentUid', ''));
		$pointsRaw = $this->request->getParam('points', null);
		$noteRaw = $this->request->getParam('note', null);

		if ($studentUid === '' || !$this->courseStudentMapper->isStudentInCourse($observation->getCourseId(), $studentUid)) {
			return new JSONResponse(['error' => 'Schüler gehört nicht zu diesem Unterricht.'], Http::STATUS_BAD_REQUEST);
		}
		if (!is_numeric($pointsRaw) || (float)$pointsRaw < 0 || (float)$pointsRaw > $observation->getMaxPoints()) {
			return new JSONResponse([
				'error' => 'Punkte müssen zwischen 0 und ' . rtrim(rtrim(number_format($observation->getMaxPoints(), 2, ',', ''), '0'), ',') . ' liegen.',
			], Http::STATUS_BAD_REQUEST);
		}

		$existing = $this->observationScoreMapper->findByObservationStudent($observation->getId(), $studentUid);
		if ($existing === null) {
			$existing = new ObservationScore();
			$existing->setObservationId($observation->getId());
			$existing->setStudentUid($studentUid);
		}
		$existing->setPoints(round((float)$pointsRaw, 2));
		$existing->setNote($this->cleanText($noteRaw, 2000));

		if ($existing->getId() > 0) {
			$this->observationScoreMapper->update($existing);
		} else {
			$this->observationScoreMapper->insert($existing);
		}

		return new JSONResponse(['ok' => true, 'score' => $existing->toArray()]);
	}

	/**
	 * @return Course|JSONResponse
	 */
	private function requireOwnCourse(int $id): Course|JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen Überprüfungen verwalten.'], Http::STATUS_FORBIDDEN);
		}

		$course = $this->courseMapper->findById($id);
		if ($course === null || !$this->courseAccessService->canTeachCourse($course, $uid)) {
			return new JSONResponse(['error' => 'Unterricht nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}
		return $course;
	}

	/**
	 * @return Observation|JSONResponse
	 */
	private function requireOwnObservation(int $id): Observation|JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen Überprüfungen verwalten.'], Http::STATUS_FORBIDDEN);
		}

		$observation = $this->observationMapper->findById($id);
		if ($observation === null) {
			return new JSONResponse(['error' => 'Überprüfung nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}

		$course = $this->courseMapper->findById($observation->getCourseId());
		if ($course === null || !$this->courseAccessService->canTeachCourse($course, $uid)) {
			return new JSONResponse(['error' => 'Unterricht nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}
		return $observation;
	}

	private function parseDate(string $raw): ?string {
		if ($raw === '') {
			return null;
		}
		$parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $raw);
		if ($parsed === false) {
			return null;
		}
		return $parsed->format('Y-m-d');
	}

	private function cleanText(mixed $raw, int $maxLength): ?string {
		$text = is_string($raw) ? trim($raw) : '';
		return $text !== '' ? mb_substr($text, 0, $maxLength) : null;
	}
}
