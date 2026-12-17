<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Controller;

use OCA\SchoolManager\AppInfo\Application;
use OCA\SchoolManager\Db\Course;
use OCA\SchoolManager\Db\CourseMapper;
use OCA\SchoolManager\Db\CourseStudentMapper;
use OCA\SchoolManager\Db\HueEventMapper;
use OCA\SchoolManager\Db\HueRound;
use OCA\SchoolManager\Db\HueRoundMapper;
use OCA\SchoolManager\Db\HueSubmission;
use OCA\SchoolManager\Db\HueSubmissionFile;
use OCA\SchoolManager\Db\HueSubmissionFileMapper;
use OCA\SchoolManager\Db\HueSubmissionMapper;
use OCA\SchoolManager\Service\HueFileService;
use OCA\SchoolManager\Service\HueGradingService;
use OCA\SchoolManager\Service\NotificationService;
use OCA\SchoolManager\Service\RoleService;
use OCA\SchoolManager\Service\StudentService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IConfig;
use OCP\IRequest;
use RuntimeException;

/**
 * Stateless HÜ-KI-API (/api/hue/*), compatible with Notenmanager's x-hue-api-key contract.
 */
class HueApiController extends Controller {
	public function __construct(
		IRequest $request,
		private readonly IConfig $config,
		private readonly RoleService $roleService,
		private readonly CourseMapper $courseMapper,
		private readonly CourseStudentMapper $courseStudentMapper,
		private readonly HueRoundMapper $roundMapper,
		private readonly HueSubmissionMapper $submissionMapper,
		private readonly HueSubmissionFileMapper $submissionFileMapper,
		private readonly HueEventMapper $eventMapper,
		private readonly HueFileService $fileService,
		private readonly HueGradingService $gradingService,
		private readonly NotificationService $notificationService,
		private readonly StudentService $studentService,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[PublicPage]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function rounds(?int $courseId = null): JSONResponse {
		if ($err = $this->checkApiKey()) {
			return $err;
		}

		$courses = $this->courseMapper->findAll();
		$courseMap = [];
		foreach ($courses as $c) {
			$courseMap[$c->getId()] = $c;
		}

		$rounds = $courseId !== null
			? $this->roundMapper->findByCourseIds([$courseId])
			: $this->roundMapper->findAll();

		$result = [];
		foreach ($rounds as $round) {
			$course = $courseMap[$round->getCourseId()] ?? null;
			if ($course === null) {
				continue;
			}
			$result[] = $this->serializeSummary($round, $course);
		}

		return new JSONResponse(['rounds' => $result]);
	}

	#[PublicPage]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function roundDetails(int $id): JSONResponse {
		if ($err = $this->checkApiKey()) {
			return $err;
		}

		$round = $this->roundMapper->findById($id);
		if ($round === null) {
			return new JSONResponse(['error' => 'Runde nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}
		$course = $this->courseMapper->findById($round->getCourseId());
		if ($course === null) {
			return new JSONResponse(['error' => 'Unterricht nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}

		$studentUids = $this->courseStudentMapper->findStudentUidsByCourseId($course->getId());
		$students = $this->studentService->resolveRosterByKeys($studentUids);
		$submissions = $this->submissionMapper->findByRoundId($round->getId());
		$subByUid = [];
		foreach ($submissions as $sub) {
			$subByUid[$sub->getStudentUid()] = $sub;
		}

		$rows = [];
		foreach ($students as $st) {
			$sub = $subByUid[$st['uid']] ?? null;
			if ($sub === null) {
				$sub = new HueSubmission();
				$sub->setRoundId($round->getId());
				$sub->setStudentUid($st['uid']);
				/** @var HueSubmission $sub */
				$sub = $this->submissionMapper->insert($sub);
			}
			$fileEntities = $this->submissionFileMapper->findBySubmissionId($sub->getId());
			$files = array_map(static fn(HueSubmissionFile $f): array => $f->toArray(), $fileEntities);
			$rows[] = [
				'submissionId' => $sub->getId(),
				'studentUid' => $st['uid'],
				'displayName' => $st['displayName'],
				'email' => $st['email'],
				'fileName' => $sub->getFileName(),
				'uploadedAt' => $sub->getUploadedAt(),
				'files' => $files,
				'late' => $this->gradingService->isLate($sub->getUploadedAt(), $round->getDueDate(), $round->getDueTime()),
				'grade' => $sub->getGrade(),
				'comment' => $sub->getComment(),
				'gradedAt' => $sub->getGradedAt(),
			];
		}

		return new JSONResponse([
			'round' => $this->serializeSummary($round, $course),
			'submissions' => $rows,
			'gradingPolicy' => $this->gradingService->getGradingPolicy($round->getMaxPoints()),
		]);
	}

	#[PublicPage]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function angabe(int $id): DataDownloadResponse|JSONResponse {
		if ($err = $this->checkApiKey()) {
			return $err;
		}

		$round = $this->roundMapper->findById($id);
		if ($round === null || $round->getAngabeFilePath() === null) {
			return new JSONResponse(['error' => 'Für diese Runde ist keine Angabe hinterlegt.'], Http::STATUS_NOT_FOUND);
		}

		try {
			$content = $this->fileService->readFile($round->getAngabeFilePath(), $round->getAngabeFileId());
			$fileName = $round->getAngabeFileName() ?: 'angabe';
			return new DataDownloadResponse($content, $fileName, $this->fileService->contentTypeForFileName($fileName));
		} catch (RuntimeException) {
			return new JSONResponse(['error' => 'Angabe-Datei ist auf dem Server nicht vorhanden.'], Http::STATUS_NOT_FOUND);
		}
	}

	#[PublicPage]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function submissionFile(int $id): DataDownloadResponse|JSONResponse {
		if ($err = $this->checkApiKey()) {
			return $err;
		}

		$submission = $this->submissionMapper->findById($id);
		if ($submission === null || $submission->getFilePath() === null) {
			return new JSONResponse(['error' => 'Abgabe oder Abgabe-Datei nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}

		try {
			$content = $this->fileService->readFile($submission->getFilePath(), $submission->getFileId());
			$fileName = $submission->getFileName() ?: 'abgabe';
			return new DataDownloadResponse($content, $fileName, $this->fileService->contentTypeForFileName($fileName));
		} catch (RuntimeException) {
			return new JSONResponse(['error' => 'Abgabe-Datei ist auf dem Server nicht vorhanden.'], Http::STATUS_NOT_FOUND);
		}
	}

	#[PublicPage]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function submissionFileById(int $fileId): DataDownloadResponse|JSONResponse {
		if ($err = $this->checkApiKey()) {
			return $err;
		}

		$file = $this->submissionFileMapper->findById($fileId);
		if ($file === null) {
			return new JSONResponse(['error' => 'Abgabe-Datei nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}

		try {
			$content = $this->fileService->readFile($file->getFilePath(), $file->getFileId());
			$fileName = $file->getFileName() ?: 'abgabe';
			return new DataDownloadResponse($content, $fileName, $this->fileService->contentTypeForFileName($fileName));
		} catch (RuntimeException) {
			return new JSONResponse(['error' => 'Abgabe-Datei ist auf dem Server nicht vorhanden.'], Http::STATUS_NOT_FOUND);
		}
	}

	#[PublicPage]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function gradeSubmission(int $id): JSONResponse {
		if ($err = $this->checkApiKey()) {
			return $err;
		}

		$gradeRaw = $this->request->getParam('grade');
		$commentRaw = $this->request->getParam('comment');

		$submission = $this->submissionMapper->findById($id);
		if ($submission === null) {
			return new JSONResponse(['error' => 'Abgabe nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}
		$round = $this->roundMapper->findById($submission->getRoundId());
		if ($round === null) {
			return new JSONResponse(['error' => 'Runde nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}
		$course = $this->courseMapper->findById($round->getCourseId());
		$maxPoints = $round->getMaxPoints();

		$grade = null;
		if ($maxPoints > 0) {
			$normalizedGrade = is_string($gradeRaw) ? str_replace(',', '.', trim($gradeRaw)) : $gradeRaw;
			if (!is_numeric($normalizedGrade)) {
				return new JSONResponse(['error' => "grade muss eine Zahl zwischen 0 und {$maxPoints} sein."], Http::STATUS_BAD_REQUEST);
			}
			$grade = round((float)$normalizedGrade, 2);
			if ($grade < 0 || $grade > $maxPoints) {
				return new JSONResponse(['error' => "grade muss zwischen 0 und {$maxPoints} liegen."], Http::STATUS_BAD_REQUEST);
			}
		}

		$comment = null;
		if ($commentRaw !== null) {
			if (!is_string($commentRaw)) {
				return new JSONResponse(['error' => 'comment muss ein String sein.'], Http::STATUS_BAD_REQUEST);
			}
			$trimmed = trim($commentRaw);
			if (mb_strlen($trimmed) > HueGradingService::COMMENT_MAX_LENGTH) {
				return new JSONResponse(['error' => 'comment darf höchstens 1000 Zeichen lang sein.'], Http::STATUS_BAD_REQUEST);
			}
			$comment = $trimmed !== '' ? $trimmed : null;
		}

		$submission->setGrade($grade);
		$submission->setComment($comment);
		$submission->setGradedAt((int)(microtime(true) * 1000));
		$submission->setGradedBy(null);
		/** @var HueSubmission $updated */
		$updated = $this->submissionMapper->update($submission);

		$baseDetail = $maxPoints > 0 ? "{$grade}/{$maxPoints} Punkte" : 'Geprüft (ohne Punkte)';
		$detail = $baseDetail . ($comment !== null ? ' · ' . $comment : '');
		$this->eventMapper->logEvent($round->getId(), $updated->getStudentUid(), 'graded', 'KI-Bewertung', $detail);

		// KI-Bewertung speichert als Entwurf; Benachrichtigung erst bei expliziter Rückgabe durch Lehrkraft
		if ($course !== null && $updated->getReturnedAt() !== null) {
			$this->notificationService->notifySubmissionGraded($course, $round, $updated->getStudentUid(), $grade);
		}

		return new JSONResponse([
			'ok' => true,
			'submission' => [
				'submissionId' => $updated->getId(),
				'roundId' => $updated->getRoundId(),
				'studentUid' => $updated->getStudentUid(),
				'fileName' => $updated->getFileName(),
				'uploadedAt' => $updated->getUploadedAt(),
				'late' => $this->gradingService->isLate($updated->getUploadedAt(), $round->getDueDate(), $round->getDueTime()),
				'grade' => $updated->getGrade(),
				'comment' => $updated->getComment(),
				'gradedAt' => $updated->getGradedAt(),
			],
		]);
	}

	private function checkApiKey(): ?JSONResponse {
		$configuredKey = trim($this->config->getAppValue(Application::APP_ID, 'hue_api_key', ''));
		if ($configuredKey === '') {
			return new JSONResponse(['error' => 'HÜ-KI-API ist nicht konfiguriert (hue_api_key fehlt).'], Http::STATUS_SERVICE_UNAVAILABLE);
		}

		$providedKey = trim((string)$this->request->getHeader('x-hue-api-key'));
		if ($providedKey === '' || !hash_equals($configuredKey, $providedKey)) {
			return new JSONResponse(['error' => 'Ungültiger API-Key.'], Http::STATUS_UNAUTHORIZED);
		}

		return null;
	}

	private function serializeSummary(HueRound $round, Course $course): array {
		$studentUids = $this->courseStudentMapper->findStudentUidsByCourseId($course->getId());
		$students = $this->studentService->resolveRosterByKeys($studentUids);
		$submissions = $this->submissionMapper->findByRoundId($round->getId());
		$subByUid = [];
		foreach ($submissions as $sub) {
			$subByUid[$sub->getStudentUid()] = $sub;
		}

		$uploaded = 0;
		$graded = 0;
		$late = 0;
		foreach ($students as $st) {
			$sub = $subByUid[$st['uid']] ?? null;
			if ($sub !== null && $sub->getFilePath() !== null) {
				$uploaded++;
				if ($this->gradingService->isLate($sub->getUploadedAt(), $round->getDueDate(), $round->getDueTime())) {
					$late++;
				}
			}
			if ($sub !== null && $sub->getGrade() !== null) {
				$graded++;
			}
		}

		return [
			'id' => $round->getId(),
			'courseId' => $course->getId(),
			'groupId' => $course->getGroupId(),
			'className' => $course->getGroupId(),
			'courseSubject' => $course->getSubject(),
			'title' => $round->getTitle(),
			'dueDate' => $round->getDueDate(),
			'dueTime' => $round->getDueTime(),
			'description' => $round->getDescription(),
			'maxPoints' => $round->getMaxPoints(),
			'allowLate' => $round->isAllowLate(),
			'createdAt' => $round->getCreatedAt(),
			'hasAngabe' => $round->getAngabeFilePath() !== null,
			'stats' => [
				'students' => count($students),
				'uploaded' => $uploaded,
				'graded' => $graded,
				'ungraded' => count($students) - $graded,
				'late' => $late,
			],
		];
	}
}
