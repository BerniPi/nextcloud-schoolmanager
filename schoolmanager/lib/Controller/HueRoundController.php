<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Controller;

use OCA\SchoolManager\AppInfo\Application;
use OCA\SchoolManager\Db\Course;
use OCA\SchoolManager\Db\CourseMapper;
use OCA\SchoolManager\Db\CourseStudentMapper;
use OCA\SchoolManager\Db\HueEvent;
use OCA\SchoolManager\Db\HueEventMapper;
use OCA\SchoolManager\Db\HueRound;
use OCA\SchoolManager\Db\HueRoundMapper;
use OCA\SchoolManager\Db\HueSubmission;
use OCA\SchoolManager\Db\HueSubmissionFile;
use OCA\SchoolManager\Db\HueSubmissionFileMapper;
use OCA\SchoolManager\Db\HueSubmissionMapper;
use OCA\SchoolManager\Service\AiReviewService;
use OCA\SchoolManager\Service\CourseAccessService;
use OCA\SchoolManager\Service\HueFileService;
use OCA\SchoolManager\Service\HueGradingService;
use OCA\SchoolManager\Service\NotificationService;
use OCA\SchoolManager\Service\RoleService;
use OCA\SchoolManager\Service\StudentService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\IUserSession;
use RuntimeException;

class HueRoundController extends Controller {
	private const AI_RETURNED_ERROR = 'Die Hausübung wurde bereits zurückgegeben. Die KI-Vorkontrolle würde die sichtbare Bewertung überschreiben.';

	public function __construct(
		IRequest $request,
		private readonly IUserSession $userSession,
		private readonly IUserManager $userManager,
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
		private readonly AiReviewService $aiReviewService,
		private readonly CourseAccessService $courseAccessService,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	public function index(?int $courseId = null): JSONResponse {
		$user = $this->userSession->getUser();
		$uid = $user?->getUID() ?? '';
		if ($uid === '' || $user === null) {
			return new JSONResponse(['error' => 'Nicht angemeldet.'], Http::STATUS_UNAUTHORIZED);
		}

		$isTeacher = $this->roleService->isTeacher($uid);
		$studentKey = $isTeacher ? '' : $this->studentService->resolveStudentKeyForUser($user);
		if ($isTeacher) {
			$courses = $this->courseAccessService->findCoursesForTeacher($uid);
		} else {
			$courses = $this->courseMapper->findByIds($this->courseStudentMapper->findCourseIdsByStudentUid($studentKey));
		}

		$courseMap = [];
		foreach ($courses as $c) {
			$courseMap[$c->getId()] = $c;
		}

		if ($courseId !== null) {
			if (!isset($courseMap[$courseId])) {
				return new JSONResponse(['rounds' => []]);
			}
			$rounds = $this->roundMapper->findByCourseIds([$courseId]);
		} else {
			$rounds = $this->roundMapper->findByCourseIds(array_keys($courseMap));
		}

		$result = [];
		foreach ($rounds as $round) {
			$course = $courseMap[$round->getCourseId()];
			if ($isTeacher) {
				$result[] = $this->serializeRoundForTeacher($round, $course);
			} else {
				$result[] = $this->serializeRoundForStudent($round, $course, $studentKey);
			}
		}

		return new JSONResponse(['rounds' => $result]);
	}

	#[NoAdminRequired]
	public function matrix(int $id): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen die Hausübungs-Übersicht abrufen.'], Http::STATUS_FORBIDDEN);
		}

		$course = $this->courseMapper->findById($id);
		if ($course === null || !$this->courseAccessService->canTeachCourse($course, $uid)) {
			return new JSONResponse(['error' => 'Unterricht nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}

		$rounds = array_reverse($this->roundMapper->findByCourseIds([$course->getId()]));
		$roundIds = array_map(static fn (HueRound $r): int => $r->getId(), $rounds);
		$submissionsByRoundStudent = [];
		foreach ($this->submissionMapper->findByRoundIds($roundIds) as $sub) {
			$submissionsByRoundStudent[$sub->getRoundId()][$sub->getStudentUid()] = $sub;
		}

		$studentUids = $this->courseStudentMapper->findStudentUidsByCourseId($course->getId());
		$roster = $this->studentService->resolveRosterByKeys($studentUids);
		$nowMs = (int)(microtime(true) * 1000);

		$roundPayloads = [];
		$roundIsPastDue = [];
		$roundStats = [];
		foreach ($rounds as $round) {
			$deadlineMs = $this->gradingService->deadlineMs($round->getDueDate(), $round->getDueTime());
			$isPastDue = $deadlineMs > 0 && $deadlineMs < $nowMs;
			$roundIsPastDue[$round->getId()] = $isPastDue;
			$roundStats[$round->getId()] = [
				'submittedCount' => 0,
				'missingCount' => 0,
				'overdueCount' => 0,
				'gradedCount' => 0,
				'unreturnedCount' => 0,
			];
			$roundPayloads[] = [
				'id' => $round->getId(),
				'title' => $round->getTitle(),
				'dueDate' => $round->getDueDate(),
				'dueTime' => $round->getDueTime(),
				'maxPoints' => $round->getMaxPoints(),
				'isPastDue' => $isPastDue,
				'submittedCount' => 0,
				'missingCount' => 0,
				'overdueCount' => 0,
				'gradedCount' => 0,
				'unreturnedCount' => 0,
			];
		}

		$students = [];
		foreach ($roster as $row) {
			$studentUid = $row['uid'];
			$missingCount = 0;
			$overdueCount = 0;
			$submittedCount = 0;
			$lateCount = 0;
			$pointsEarned = 0;
			$pointsPossible = 0;
			$cells = [];

			foreach ($rounds as $round) {
				$rid = $round->getId();
				$maxPoints = $round->getMaxPoints();
				$isPastDue = $roundIsPastDue[$rid];
				/** @var HueSubmission|null $sub */
				$sub = $submissionsByRoundStudent[$rid][$studentUid] ?? null;

				$uploadedAt = $sub?->getUploadedAt();
				$grade = $sub?->getGrade();
				$gradedAt = $sub?->getGradedAt();
				$isLate = $uploadedAt !== null && $this->gradingService->isLate($uploadedAt, $round->getDueDate(), $round->getDueTime());
				// „nicht gemacht“ (x/-/n/f) zählt wie 0 Punkte. Eine eingetragene 0 heißt „gemacht, aber
				// 0 Punkte“ und gilt – wie jede Punkteeintragung bzw. „geprüft“ ohne Abgabe – als erledigt.
				$notDone = $maxPoints > 0 && $sub?->getNotDone() === 1;
				$isManuallyDone = !$notDone && ($maxPoints > 0 ? $grade !== null : $gradedAt !== null);

				// „fehlt“ = als nicht gemacht eingetragen (zählt wie 0 Punkte). „offen“ (intern 'overdue') =
				// Frist vorbei, aber noch nicht beurteilt – nur ein Hinweis, zählt nicht in der Note.
				if ($notDone) {
					$status = 'missing';
					$missingCount++;
					$roundStats[$rid]['missingCount']++;
				} elseif ($uploadedAt === null && !$isManuallyDone && $isPastDue) {
					$status = 'overdue';
					$overdueCount++;
					$roundStats[$rid]['overdueCount']++;
				} elseif ($maxPoints > 0 && $grade !== null) {
					$status = 'graded';
				} elseif ($maxPoints <= 0 && $gradedAt !== null) {
					$status = 'checked';
				} elseif ($uploadedAt !== null && $isLate) {
					$status = 'late';
				} elseif ($uploadedAt !== null) {
					$status = 'submitted';
				} else {
					$status = 'open';
				}

				if ($uploadedAt !== null) {
					$submittedCount++;
					$roundStats[$rid]['submittedCount']++;
					if ($isLate) {
						$lateCount++;
					}
				}
				if ($gradedAt !== null || $grade !== null) {
					$roundStats[$rid]['gradedCount']++;
				}
				// Wie returnAll(): bewertet bzw. geprüft, aber noch nicht zurückgegeben.
				$isReviewed = $maxPoints > 0 ? $grade !== null : $gradedAt !== null;
				if ($isReviewed && $sub?->getReturnedAt() === null) {
					$roundStats[$rid]['unreturnedCount']++;
				}
				if ($maxPoints > 0 && $grade !== null) {
					$pointsEarned += $grade;
					$pointsPossible += $maxPoints;
				}

				$cells[(string)$rid] = [
					'status' => $status,
					'grade' => $grade,
					'notDone' => $notDone,
					'comment' => $sub?->getComment(),
					'maxPoints' => $maxPoints,
					'isLate' => $isLate,
					'uploadedAt' => $uploadedAt,
					'gradedAt' => $gradedAt,
					'returnedAt' => $sub?->getReturnedAt(),
				];
			}

			$students[] = [
				'studentUid' => $studentUid,
				'displayName' => $row['displayName'],
				'email' => $row['email'],
				'missingCount' => $missingCount,
				'overdueCount' => $overdueCount,
				'submittedCount' => $submittedCount,
				'lateCount' => $lateCount,
				'pointsEarned' => $pointsEarned,
				'pointsPossible' => $pointsPossible,
				'cells' => (object)$cells,
			];
		}

		foreach ($roundPayloads as &$rp) {
			$rid = $rp['id'];
			$rp['submittedCount'] = $roundStats[$rid]['submittedCount'];
			$rp['missingCount'] = $roundStats[$rid]['missingCount'];
			$rp['overdueCount'] = $roundStats[$rid]['overdueCount'];
			$rp['gradedCount'] = $roundStats[$rid]['gradedCount'];
			$rp['unreturnedCount'] = $roundStats[$rid]['unreturnedCount'];
		}
		unset($rp);

		return new JSONResponse([
			'courseId' => $course->getId(),
			'rounds' => $roundPayloads,
			'students' => $students,
		]);
	}

	#[NoAdminRequired]
	public function create(): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen HÜ-Runden anlegen.'], Http::STATUS_FORBIDDEN);
		}

		$courseId = (int)$this->request->getParam('courseId', 0);
		$title = trim((string)$this->request->getParam('title', ''));
		$dueDate = trim((string)$this->request->getParam('dueDate', ''));
		$dueTimeRaw = trim((string)$this->request->getParam('dueTime', ''));
		$descriptionRaw = trim((string)$this->request->getParam('description', ''));
		$maxPointsRaw = $this->request->getParam('maxPoints', HueGradingService::MAX_POINTS);

		$course = $this->courseMapper->findById($courseId);
		if ($course === null || !$this->courseAccessService->canTeachCourse($course, $uid)) {
			return new JSONResponse(['error' => 'Unterricht nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}

		if ($title === '' || mb_strlen($title) > 255) {
			return new JSONResponse(['error' => 'Titel erforderlich (max. 255 Zeichen).'], Http::STATUS_BAD_REQUEST);
		}
		if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dueDate)) {
			return new JSONResponse(['error' => 'Fälligkeitsdatum im Format YYYY-MM-DD erforderlich.'], Http::STATUS_BAD_REQUEST);
		}
		$normalizedMax = is_string($maxPointsRaw) ? str_replace(',', '.', trim($maxPointsRaw)) : $maxPointsRaw;
		if (!is_numeric($normalizedMax)) {
			return new JSONResponse(['error' => 'Maximalpunkte müssen eine Zahl sein.'], Http::STATUS_BAD_REQUEST);
		}
		$maxPoints = round((float)$normalizedMax, 2);
		if ($maxPoints < 0 || $maxPoints > 1000) {
			return new JSONResponse(['error' => 'Maximalpunkte müssen zwischen 0 und 1000 liegen.'], Http::STATUS_BAD_REQUEST);
		}
		$dueTime = null;
		if ($dueTimeRaw !== '') {
			if (!preg_match('/^\d{2}:\d{2}$/', $dueTimeRaw)) {
				return new JSONResponse(['error' => 'Uhrzeit im Format HH:MM erforderlich.'], Http::STATUS_BAD_REQUEST);
			}
			$dueTime = $dueTimeRaw;
		}

		// Manuell geführte HÜ (z. B. auf Papier, direkt in der Tabelle angelegt): Frist darf in der
		// Vergangenheit liegen, und es geht keine „Neue Hausübung“-Benachrichtigung hinaus.
		$manualEntry = filter_var($this->request->getParam('manualEntry', false), FILTER_VALIDATE_BOOLEAN);
		$deadlineMs = $this->gradingService->deadlineMs($dueDate, $dueTime);
		if ($deadlineMs <= 0 || (!$manualEntry && $deadlineMs < (int)(microtime(true) * 1000))) {
			return new JSONResponse(['error' => 'Das Abgabedatum darf beim Erstellen nicht in der Vergangenheit liegen.'], Http::STATUS_BAD_REQUEST);
		}

		$round = new HueRound();
		$round->setCourseId($course->getId());
		$round->setTitle($title);
		$round->setDueDate($dueDate);
		$round->setDueTime($dueTime);
		$round->setDescription($descriptionRaw !== '' ? $descriptionRaw : null);
		$solutionNotesRaw = trim((string)$this->request->getParam('solutionNotes', ''));
		$round->setSolutionNotes($solutionNotesRaw !== '' ? $solutionNotesRaw : null);
		$bookFileNameRaw = trim((string)$this->request->getParam('bookFileName', ''));
		$bookPagesRaw = trim((string)$this->request->getParam('bookPages', ''));
		$solutionBookFileNameRaw = trim((string)$this->request->getParam('solutionBookFileName', ''));
		$solutionBookPagesRaw = trim((string)$this->request->getParam('solutionBookPages', ''));
		$round->setBookFileName($bookFileNameRaw !== '' ? mb_substr($bookFileNameRaw, 0, 255) : null);
		$round->setBookPages($bookPagesRaw !== '' ? mb_substr($bookPagesRaw, 0, 64) : null);
		$round->setSolutionBookFileName($solutionBookFileNameRaw !== '' ? mb_substr($solutionBookFileNameRaw, 0, 255) : null);
		$round->setSolutionBookPages($solutionBookPagesRaw !== '' ? mb_substr($solutionBookPagesRaw, 0, 64) : null);
		$round->setMaxPoints($maxPoints);
		$round->setAllowLate($this->parseAllowLateParam($this->request->getParam('allowLate', true)) ? 1 : 0);
		$round->setCreatedBy($uid);
		$round->setCreatedAt((int)(microtime(true) * 1000));

		/** @var HueRound $saved */
		$saved = $this->roundMapper->insert($round);

		$uploadedFile = $this->request->getUploadedFile('angabe');
		if (is_array($uploadedFile) && ($uploadedFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
			try {
				$stored = $this->fileService->storeAngabeForCourse($course, $saved, $uploadedFile);
				$saved->setAngabeFilePath($stored['path']);
				$saved->setAngabeFileName($stored['name']);
				$saved->setAngabeFileId($stored['fileId']);
				$saved = $this->roundMapper->update($saved);
			} catch (RuntimeException $e) {
				$this->roundMapper->delete($saved);
				return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
			}
		}

		$solutionFile = $this->request->getUploadedFile('solution');
		if (is_array($solutionFile) && ($solutionFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
			try {
				$stored = $this->fileService->storeSolutionForCourse($course, $saved, $solutionFile);
				$saved->setSolutionFilePath($stored['path']);
				$saved->setSolutionFileName($stored['name']);
				$saved->setSolutionFileId($stored['fileId']);
				$saved = $this->roundMapper->update($saved);
			} catch (RuntimeException $e) {
				$this->fileService->deleteFile($saved->getAngabeFilePath(), $saved->getAngabeFileId());
				$this->roundMapper->delete($saved);
				return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
			}
		}

		if (!$manualEntry) {
			$this->notificationService->notifyRoundCreated($course, $saved);
		}

		return new JSONResponse([
			'round' => $this->serializeRoundForTeacher($saved, $course),
		], Http::STATUS_CREATED);
	}

	#[NoAdminRequired]
	public function show(int $id): JSONResponse {
		$user = $this->userSession->getUser();
		$uid = $user?->getUID() ?? '';
		if ($uid === '' || $user === null) {
			return new JSONResponse(['error' => 'Nicht angemeldet.'], Http::STATUS_UNAUTHORIZED);
		}

		$round = $this->roundMapper->findById($id);
		if ($round === null) {
			return new JSONResponse(['error' => 'Runde nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}
		$course = $this->courseMapper->findById($round->getCourseId());
		if ($course === null) {
			return new JSONResponse(['error' => 'Unterricht nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}

		if ($this->roleService->isTeacher($uid)) {
			if (!$this->courseAccessService->canTeachCourse($course, $uid)) {
				return new JSONResponse(['error' => 'Runde nicht gefunden.'], Http::STATUS_NOT_FOUND);
			}
			return new JSONResponse($this->buildTeacherRoundDetails($round, $course));
		}

		$studentKey = $this->studentService->resolveStudentKeyForUser($user);
		if (!$this->courseStudentMapper->isStudentInCourse($course->getId(), $studentKey)) {
			return new JSONResponse(['error' => 'Runde nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}

		if ($this->isStudentUploadLocked($round)) {
			return new JSONResponse(
				['error' => 'Die Abgabefrist ist abgelaufen. Verspätete Abgaben sind für diese Hausübung nicht erlaubt.'],
				Http::STATUS_FORBIDDEN
			);
		}

		return new JSONResponse([
			'round' => $this->serializeRoundForStudent($round, $course, $studentKey),
			'gradingPolicy' => $this->gradingService->getGradingPolicy($round->getMaxPoints()),
		]);
	}

	#[NoAdminRequired]
	public function update(int $id): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen Hausübungen bearbeiten.'], Http::STATUS_FORBIDDEN);
		}

		$round = $this->roundMapper->findById($id);
		if ($round === null) {
			return new JSONResponse(['error' => 'Hausübung nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}
		$course = $this->courseMapper->findById($round->getCourseId());
		if ($course === null || !$this->courseAccessService->canTeachCourse($course, $uid)) {
			return new JSONResponse(['error' => 'Hausübung nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}

		$title = trim((string)$this->request->getParam('title', ''));
		$dueDate = trim((string)$this->request->getParam('dueDate', ''));
		$dueTimeRaw = trim((string)$this->request->getParam('dueTime', ''));
		$descriptionRaw = trim((string)$this->request->getParam('description', ''));
		$maxPointsRaw = $this->request->getParam('maxPoints', $round->getMaxPoints());

		if ($title === '' || mb_strlen($title) > 255) {
			return new JSONResponse(['error' => 'Titel erforderlich (max. 255 Zeichen).'], Http::STATUS_BAD_REQUEST);
		}
		if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dueDate)) {
			return new JSONResponse(['error' => 'Fälligkeitsdatum im Format YYYY-MM-DD erforderlich.'], Http::STATUS_BAD_REQUEST);
		}
		$normalizedMax = is_string($maxPointsRaw) ? str_replace(',', '.', trim($maxPointsRaw)) : $maxPointsRaw;
		if (!is_numeric($normalizedMax)) {
			return new JSONResponse(['error' => 'Maximalpunkte müssen eine Zahl sein.'], Http::STATUS_BAD_REQUEST);
		}
		$maxPoints = round((float)$normalizedMax, 2);
		if ($maxPoints < 0 || $maxPoints > 1000) {
			return new JSONResponse(['error' => 'Maximalpunkte müssen zwischen 0 und 1000 liegen.'], Http::STATUS_BAD_REQUEST);
		}
		$dueTime = null;
		if ($dueTimeRaw !== '') {
			if (!preg_match('/^\d{2}:\d{2}$/', $dueTimeRaw)) {
				return new JSONResponse(['error' => 'Uhrzeit im Format HH:MM erforderlich.'], Http::STATUS_BAD_REQUEST);
			}
			$dueTime = $dueTimeRaw;
		}

		$deadlineMs = $this->gradingService->deadlineMs($dueDate, $dueTime);
		if ($deadlineMs <= 0) {
			return new JSONResponse(['error' => 'Ungültiges Fälligkeitsdatum.'], Http::STATUS_BAD_REQUEST);
		}

		$round->setTitle($title);
		$round->setDueDate($dueDate);
		$round->setDueTime($dueTime);
		$round->setDescription($descriptionRaw !== '' ? $descriptionRaw : null);
		$round->setMaxPoints($maxPoints);
		if ($this->request->getParam('allowLate') !== null) {
			$round->setAllowLate($this->parseAllowLateParam($this->request->getParam('allowLate')) ? 1 : 0);
		}

		$removeAngabe = $this->parseAllowLateParam($this->request->getParam('removeAngabe', false));
		$uploadedFile = $this->request->getUploadedFile('angabe');
		$hasNewAngabe = is_array($uploadedFile) && ($uploadedFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;

		if ($removeAngabe && !$hasNewAngabe) {
			$this->fileService->deleteFile($round->getAngabeFilePath(), $round->getAngabeFileId());
			$round->setAngabeFilePath(null);
			$round->setAngabeFileName(null);
			$round->setAngabeFileId(null);
		}

		if ($hasNewAngabe) {
			try {
				$oldPath = $round->getAngabeFilePath();
				$oldFileId = $round->getAngabeFileId();
				$stored = $this->fileService->storeAngabeForCourse($course, $round, $uploadedFile);
				if ($oldPath !== null && $oldPath !== $stored['path']) {
					$this->fileService->deleteFile($oldPath, $oldFileId);
				}
				$round->setAngabeFilePath($stored['path']);
				$round->setAngabeFileName($stored['name']);
				$round->setAngabeFileId($stored['fileId']);
			} catch (RuntimeException $e) {
				return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
			}
		}

		if ($this->request->getParam('solutionNotes') !== null) {
			$solutionNotesRaw = trim((string)$this->request->getParam('solutionNotes', ''));
			$round->setSolutionNotes($solutionNotesRaw !== '' ? $solutionNotesRaw : null);
		}
		if ($this->request->getParam('bookFileName') !== null) {
			$val = trim((string)$this->request->getParam('bookFileName', ''));
			$round->setBookFileName($val !== '' ? mb_substr($val, 0, 255) : null);
		}
		if ($this->request->getParam('bookPages') !== null) {
			$val = trim((string)$this->request->getParam('bookPages', ''));
			$round->setBookPages($val !== '' ? mb_substr($val, 0, 64) : null);
		}
		if ($this->request->getParam('solutionBookFileName') !== null) {
			$val = trim((string)$this->request->getParam('solutionBookFileName', ''));
			$round->setSolutionBookFileName($val !== '' ? mb_substr($val, 0, 255) : null);
		}
		if ($this->request->getParam('solutionBookPages') !== null) {
			$val = trim((string)$this->request->getParam('solutionBookPages', ''));
			$round->setSolutionBookPages($val !== '' ? mb_substr($val, 0, 64) : null);
		}

		if ($this->parseAllowLateParam($this->request->getParam('removeSolution', false))) {
			$this->fileService->deleteFile($round->getSolutionFilePath(), $round->getSolutionFileId());
			$round->setSolutionFilePath(null);
			$round->setSolutionFileName(null);
			$round->setSolutionFileId(null);
		}

		$solutionFile = $this->request->getUploadedFile('solution');
		if (is_array($solutionFile) && ($solutionFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
			try {
				$oldPath = $round->getSolutionFilePath();
				$oldFileId = $round->getSolutionFileId();
				$stored = $this->fileService->storeSolutionForCourse($course, $round, $solutionFile);
				if ($oldPath !== null && $oldPath !== $stored['path']) {
					$this->fileService->deleteFile($oldPath, $oldFileId);
				}
				$round->setSolutionFilePath($stored['path']);
				$round->setSolutionFileName($stored['name']);
				$round->setSolutionFileId($stored['fileId']);
			} catch (RuntimeException $e) {
				return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
			}
		}

		/** @var HueRound $updated */
		$updated = $this->roundMapper->update($round);

		return new JSONResponse([
			'round' => $this->serializeRoundForTeacher($updated, $course),
		]);
	}

	#[NoAdminRequired]
	public function destroy(int $id): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen Runden löschen.'], Http::STATUS_FORBIDDEN);
		}

		$round = $this->roundMapper->findById($id);
		if ($round === null) {
			return new JSONResponse(['error' => 'Runde nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}
		$course = $this->courseMapper->findById($round->getCourseId());
		if ($course === null || !$this->courseAccessService->canTeachCourse($course, $uid)) {
			return new JSONResponse(['error' => 'Runde nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}

		foreach ($this->submissionMapper->findByRoundId($round->getId()) as $sub) {
			foreach ($this->submissionFileMapper->findBySubmissionId($sub->getId()) as $f) {
				$this->fileService->deleteFile($f->getFilePath(), $f->getFileId());
			}
			$this->fileService->deleteFile($sub->getFilePath(), $sub->getFileId());
			$this->submissionFileMapper->deleteBySubmissionId($sub->getId());
		}
		$this->fileService->deleteFile($round->getAngabeFilePath(), $round->getAngabeFileId());
		$this->fileService->deleteFile($round->getSolutionFilePath(), $round->getSolutionFileId());
		$this->fileService->deleteRoundFiles($round->getId());
		$this->eventMapper->deleteByRoundId($round->getId());
		$this->submissionMapper->deleteByRoundId($round->getId());
		$this->roundMapper->delete($round);

		return new JSONResponse(['ok' => true]);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function downloadAngabe(int $id): DataDownloadResponse|JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '') {
			return new JSONResponse(['error' => 'Nicht angemeldet.'], Http::STATUS_UNAUTHORIZED);
		}

		$round = $this->roundMapper->findById($id);
		if ($round === null || $round->getAngabeFilePath() === null) {
			return new JSONResponse(['error' => 'Keine Angabe-Datei vorhanden.'], Http::STATUS_NOT_FOUND);
		}
		$course = $this->courseMapper->findById($round->getCourseId());
		if ($course === null || !$this->canAccessCourse($uid, $course)) {
			return new JSONResponse(['error' => 'Zugriff verweigert.'], Http::STATUS_NOT_FOUND);
		}

		try {
			$content = $this->fileService->readFile($round->getAngabeFilePath(), $round->getAngabeFileId());
			$fileName = $round->getAngabeFileName() ?: 'angabe';
			return $this->buildFileResponse($content, $fileName);
		} catch (RuntimeException) {
			return new JSONResponse(['error' => 'Angabe-Datei nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function downloadSolution(int $id): DataDownloadResponse|JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen Musterlösungen öffnen.'], Http::STATUS_FORBIDDEN);
		}

		$round = $this->roundMapper->findById($id);
		if ($round === null || $round->getSolutionFilePath() === null) {
			return new JSONResponse(['error' => 'Keine Musterlösung vorhanden.'], Http::STATUS_NOT_FOUND);
		}
		$course = $this->courseMapper->findById($round->getCourseId());
		if ($course === null || !$this->courseAccessService->canTeachCourse($course, $uid)) {
			return new JSONResponse(['error' => 'Zugriff verweigert.'], Http::STATUS_NOT_FOUND);
		}

		try {
			$content = $this->fileService->readFile($round->getSolutionFilePath(), $round->getSolutionFileId());
			$fileName = $round->getSolutionFileName() ?: 'musterloesung';
			return $this->buildFileResponse($content, $fileName);
		} catch (RuntimeException) {
			return new JSONResponse(['error' => 'Musterlösungs-Datei nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}
	}

	#[NoAdminRequired]
	public function upload(int $id): JSONResponse {
		$user = $this->userSession->getUser();
		$uid = $user?->getUID() ?? '';
		if ($uid === '' || $user === null) {
			return new JSONResponse(['error' => 'Nicht angemeldet.'], Http::STATUS_UNAUTHORIZED);
		}

		$round = $this->roundMapper->findById($id);
		if ($round === null) {
			return new JSONResponse(['error' => 'Runde nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}
		$course = $this->courseMapper->findById($round->getCourseId());
		if ($course === null) {
			return new JSONResponse(['error' => 'Unterricht nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}

		if ($this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Lehrkräfte können keine Schülerabgaben hochladen.'], Http::STATUS_FORBIDDEN);
		}

		$studentKey = $this->studentService->resolveStudentKeyForUser($user);
		if (!$this->courseStudentMapper->isStudentInCourse($course->getId(), $studentKey)) {
			return new JSONResponse(['error' => 'Runde nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}

		if ($this->isStudentUploadLocked($round)) {
			return new JSONResponse(
				['error' => 'Die Abgabefrist ist abgelaufen. Verspätete Abgaben sind für diese Hausübung nicht erlaubt.'],
				Http::STATUS_FORBIDDEN
			);
		}

		$uploadedFiles = $this->collectUploadedFiles();
		if ($uploadedFiles === []) {
			return new JSONResponse(['error' => 'Bitte mindestens eine Datei auswählen.'], Http::STATUS_BAD_REQUEST);
		}

		$submission = $this->submissionMapper->findByRoundAndStudent($round->getId(), $studentKey);
		if (
			$submission !== null
			&& $submission->getNotDone() !== 1
			&& $submission->getReturnedAt() !== null
		) {
			// Erst ab der Rückgabe sperren: Vorher würde die Sperre eine interne Bewertung oder einen KI-Entwurf verraten.
			return new JSONResponse(
				['error' => 'Diese Hausübung wurde bereits zurückgegeben und kann nicht mehr geändert werden.'],
				Http::STATUS_FORBIDDEN
			);
		}
		$nowMs = (int)(microtime(true) * 1000);

		if ($submission === null) {
			$submission = new HueSubmission();
			$submission->setRoundId($round->getId());
			$submission->setStudentUid($studentKey);
			/** @var HueSubmission $submission */
			$submission = $this->submissionMapper->insert($submission);
		} elseif (
			$submission->getFilePath() !== null
			&& $this->submissionFileMapper->findBySubmissionId($submission->getId()) === []
		) {
			// Migrate legacy single-file submission into sm_hue_submission_files before adding new files
			$legacyFile = new HueSubmissionFile();
			$legacyFile->setSubmissionId($submission->getId());
			$legacyFile->setFilePath($submission->getFilePath());
			$legacyFile->setFileName($submission->getFileName() ?? 'abgabe');
			$legacyFile->setFileSize($submission->getFileSize() ?? 0);
			$legacyFile->setFileId($submission->getFileId());
			$legacyFile->setUploadedAt($submission->getUploadedAt() ?? $nowMs);
			$this->submissionFileMapper->insert($legacyFile);
		}

		$roster = $this->studentService->resolveRosterByKeys([$studentKey]);
		$studentDisplayName = $roster[0]['displayName'] ?? ($user->getDisplayName() ?: $uid);

		$lastStored = null;
		foreach ($uploadedFiles as $uploadedFile) {
			try {
				$stored = $this->fileService->storeSubmissionForCourse($course, $round, $studentDisplayName, $uploadedFile);
			} catch (RuntimeException $e) {
				return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
			}

			$fileEntity = new HueSubmissionFile();
			$fileEntity->setSubmissionId($submission->getId());
			$fileEntity->setFilePath($stored['path']);
			$fileEntity->setFileName($stored['name']);
			$fileEntity->setFileSize($stored['size']);
			$fileEntity->setFileId($stored['fileId']);
			$fileEntity->setUploadedAt($nowMs);
			$this->submissionFileMapper->insert($fileEntity);
			$this->eventMapper->logEvent($round->getId(), $studentKey, 'uploaded', $studentDisplayName, $stored['name']);
			$lastStored = $stored;
		}

		if ($lastStored !== null) {
			$submission->setFilePath($lastStored['path']);
			$submission->setFileName($lastStored['name']);
			$submission->setFileSize($lastStored['size']);
			$submission->setFileId($lastStored['fileId']);
			$submission->setUploadedAt($nowMs);
			// War als „nicht gemacht“ eingetragen und wird nun doch abgegeben: neu bewerten lassen.
			if ($submission->getNotDone() === 1) {
				$submission->setNotDone(0);
				$submission->setGrade(null);
				$submission->setGradedAt(null);
				$submission->setGradedBy(null);
				$submission->setReturnedAt(null);
				$submission->setComment(null);
			}
			/** @var HueSubmission $submission */
			$submission = $this->submissionMapper->update($submission);
		}

		$studentName = $user->getDisplayName() ?: $uid;
		$this->notificationService->notifySubmissionUploaded($course, $round, $studentName);

		return new JSONResponse([
			'submission' => $this->serializeStudentSubmission($submission, $round),
		]);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function downloadSubmission(int $id): DataDownloadResponse|JSONResponse {
		$user = $this->userSession->getUser();
		$uid = $user?->getUID() ?? '';
		if ($uid === '' || $user === null) {
			return new JSONResponse(['error' => 'Nicht angemeldet.'], Http::STATUS_UNAUTHORIZED);
		}

		$submission = $this->submissionMapper->findById($id);
		if ($submission === null || $submission->getFilePath() === null) {
			return new JSONResponse(['error' => 'Abgabe nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}
		$round = $this->roundMapper->findById($submission->getRoundId());
		if ($round === null) {
			return new JSONResponse(['error' => 'Runde nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}
		$course = $this->courseMapper->findById($round->getCourseId());
		if ($course === null) {
			return new JSONResponse(['error' => 'Unterricht nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}

		$isOwnerTeacher = $this->roleService->isTeacher($uid) && $this->courseAccessService->canTeachCourse($course, $uid);
		$studentKey = $isOwnerTeacher ? '' : $this->studentService->resolveStudentKeyForUser($user);
		$isOwnerStudent = !$isOwnerTeacher
			&& $submission->getStudentUid() === $studentKey
			&& $this->courseStudentMapper->isStudentInCourse($course->getId(), $studentKey);

		if (!$isOwnerTeacher && !$isOwnerStudent) {
			return new JSONResponse(['error' => 'Zugriff verweigert.'], Http::STATUS_NOT_FOUND);
		}

		try {
			$content = $this->fileService->readFile($submission->getFilePath(), $submission->getFileId());
			$fileName = $submission->getFileName() ?: 'abgabe';
			return $this->buildFileResponse($content, $fileName);
		} catch (RuntimeException) {
			return new JSONResponse(['error' => 'Abgabe-Datei nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function downloadSubmissionFile(int $fileId): DataDownloadResponse|JSONResponse {
		$user = $this->userSession->getUser();
		$uid = $user?->getUID() ?? '';
		if ($uid === '' || $user === null) {
			return new JSONResponse(['error' => 'Nicht angemeldet.'], Http::STATUS_UNAUTHORIZED);
		}

		$file = $this->submissionFileMapper->findById($fileId);
		if ($file === null) {
			return new JSONResponse(['error' => 'Datei nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}
		$submission = $this->submissionMapper->findById($file->getSubmissionId());
		if ($submission === null) {
			return new JSONResponse(['error' => 'Abgabe nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}
		$round = $this->roundMapper->findById($submission->getRoundId());
		if ($round === null) {
			return new JSONResponse(['error' => 'Runde nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}
		$course = $this->courseMapper->findById($round->getCourseId());
		if ($course === null) {
			return new JSONResponse(['error' => 'Unterricht nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}

		$isOwnerTeacher = $this->roleService->isTeacher($uid) && $this->courseAccessService->canTeachCourse($course, $uid);
		$studentKey = $isOwnerTeacher ? '' : $this->studentService->resolveStudentKeyForUser($user);
		$isOwnerStudent = !$isOwnerTeacher
			&& $submission->getStudentUid() === $studentKey
			&& $this->courseStudentMapper->isStudentInCourse($course->getId(), $studentKey);

		if (!$isOwnerTeacher && !$isOwnerStudent) {
			return new JSONResponse(['error' => 'Zugriff verweigert.'], Http::STATUS_NOT_FOUND);
		}

		try {
			$content = $this->fileService->readFile($file->getFilePath(), $file->getFileId());
			$fileName = $file->getFileName() ?: 'abgabe';
			return $this->buildFileResponse($content, $fileName);
		} catch (RuntimeException) {
			return new JSONResponse(['error' => 'Abgabe-Datei nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}
	}

	#[NoAdminRequired]
	public function deleteSubmissionFile(int $fileId): JSONResponse {
		$user = $this->userSession->getUser();
		$uid = $user?->getUID() ?? '';
		if ($uid === '' || $user === null) {
			return new JSONResponse(['error' => 'Nicht angemeldet.'], Http::STATUS_UNAUTHORIZED);
		}
		if ($this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Schüler können eigene Dateien entfernen.'], Http::STATUS_FORBIDDEN);
		}

		$file = $this->submissionFileMapper->findById($fileId);
		if ($file === null) {
			return new JSONResponse(['error' => 'Datei nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}
		$submission = $this->submissionMapper->findById($file->getSubmissionId());
		if ($submission === null) {
			return new JSONResponse(['error' => 'Abgabe nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}
		$round = $this->roundMapper->findById($submission->getRoundId());
		if ($round === null) {
			return new JSONResponse(['error' => 'Runde nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}
		$course = $this->courseMapper->findById($round->getCourseId());
		if ($course === null) {
			return new JSONResponse(['error' => 'Unterricht nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}

		$studentKey = $this->studentService->resolveStudentKeyForUser($user);
		if (
			$submission->getStudentUid() !== $studentKey
			|| !$this->courseStudentMapper->isStudentInCourse($course->getId(), $studentKey)
		) {
			return new JSONResponse(['error' => 'Zugriff verweigert.'], Http::STATUS_NOT_FOUND);
		}

		if ($this->isStudentUploadLocked($round)) {
			return new JSONResponse(
				['error' => 'Die Abgabefrist ist abgelaufen. Abgegebene Dateien können nicht mehr entfernt werden.'],
				Http::STATUS_FORBIDDEN
			);
		}
		if ($submission->getReturnedAt() !== null) {
			return new JSONResponse(
				['error' => 'Diese Hausübung wurde bereits zurückgegeben. Dateien können nicht mehr entfernt werden.'],
				Http::STATUS_FORBIDDEN
			);
		}

		$this->fileService->deleteFile($file->getFilePath(), $file->getFileId());
		$this->submissionFileMapper->delete($file);
		$studentName = $user->getDisplayName() ?: $uid;
		$this->eventMapper->logEvent($round->getId(), $studentKey, 'file_deleted', $studentName, $file->getFileName());

		$remaining = $this->submissionFileMapper->findBySubmissionId($submission->getId());
		if ($remaining === []) {
			$submission->setFilePath(null);
			$submission->setFileName(null);
			$submission->setFileSize(null);
			$submission->setFileId(null);
			$submission->setUploadedAt(null);
		} else {
			$last = $remaining[count($remaining) - 1];
			$submission->setFilePath($last->getFilePath());
			$submission->setFileName($last->getFileName());
			$submission->setFileSize($last->getFileSize());
			$submission->setFileId($last->getFileId());
			$submission->setUploadedAt($last->getUploadedAt());
		}
		/** @var HueSubmission $updated */
		$updated = $this->submissionMapper->update($submission);

		return new JSONResponse([
			'submission' => $this->serializeStudentSubmission($updated, $round),
		]);
	}

	#[NoAdminRequired]
	public function grade(int $id): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen bewerten.'], Http::STATUS_FORBIDDEN);
		}

		$submission = $this->submissionMapper->findById($id);
		if ($submission === null) {
			return new JSONResponse(['error' => 'Abgabe nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}
		$round = $this->roundMapper->findById($submission->getRoundId());
		if ($round === null) {
			return new JSONResponse(['error' => 'Runde nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}
		$course = $this->courseMapper->findById($round->getCourseId());
		if ($course === null || !$this->courseAccessService->canTeachCourse($course, $uid)) {
			return new JSONResponse(['error' => 'Abgabe nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}

		return $this->applyGrade($submission, $round, $course, $uid);
	}

	#[NoAdminRequired]
	public function aiReviewSubmission(int $id): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen KI-Vorkontrollen starten.'], Http::STATUS_FORBIDDEN);
		}

		$submission = $this->submissionMapper->findById($id);
		if ($submission === null) {
			return new JSONResponse(['error' => 'Abgabe nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}
		$round = $this->roundMapper->findById($submission->getRoundId());
		if ($round === null) {
			return new JSONResponse(['error' => 'Runde nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}
		$course = $this->courseMapper->findById($round->getCourseId());
		if ($course === null || !$this->courseAccessService->canTeachCourse($course, $uid)) {
			return new JSONResponse(['error' => 'Abgabe nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}

		// Ein KI-Entwurf darf nie eine zurückgegebene (für Schüler sichtbare) Bewertung ersetzen.
		if ($submission->getReturnedAt() !== null) {
			return new JSONResponse(['error' => self::AI_RETURNED_ERROR], Http::STATUS_CONFLICT);
		}

		$imagesRaw = $this->request->getParam('images', []);
		$images = is_array($imagesRaw) ? $imagesRaw : [];
		$text = (string)$this->request->getParam('text', '');
		$angabeImagesRaw = $this->request->getParam('angabeImages', []);
		$angabeImages = is_array($angabeImagesRaw) ? $angabeImagesRaw : [];
		$angabeText = (string)$this->request->getParam('angabeText', '');
		$solutionImagesRaw = $this->request->getParam('solutionImages', []);
		$solutionImages = is_array($solutionImagesRaw) ? $solutionImagesRaw : [];
		$solutionText = (string)$this->request->getParam('solutionText', '');

		try {
			$result = $this->aiReviewService->reviewSubmission(
				$round,
				$course,
				$submission,
				$images,
				$text,
				$angabeImages,
				$angabeText,
				$solutionImages,
				$solutionText,
			);
		} catch (RuntimeException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}

		// Die KI-Anfrage kann lange dauern: Stand neu laden, falls inzwischen zurückgegeben wurde.
		$submission = $this->submissionMapper->findById($id);
		if ($submission === null) {
			return new JSONResponse(['error' => 'Abgabe nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}
		if ($submission->getReturnedAt() !== null) {
			return new JSONResponse(['error' => self::AI_RETURNED_ERROR], Http::STATUS_CONFLICT);
		}

		$grade = $result['grade'];
		$comment = $result['comment'] !== '' ? $result['comment'] : null;

		$submission->setGrade($grade);
		$submission->setComment($comment);
		$submission->setGradedAt((int)(microtime(true) * 1000));
		$submission->setGradedBy($uid);
		/** @var HueSubmission $updated */
		$updated = $this->submissionMapper->update($submission);

		$maxPoints = $round->getMaxPoints();
		$baseDetail = $maxPoints > 0 && $grade !== null ? "{$grade}/{$maxPoints} Punkte (KI-Entwurf)" : 'KI-Vorkontrolle (Entwurf)';
		$detail = $baseDetail . ($comment !== null ? ' · ' . $comment : '');
		$this->eventMapper->logEvent($round->getId(), $updated->getStudentUid(), 'ai_reviewed', 'KI-Vorkontrolle', $detail);

		$events = array_map(
			static fn(HueEvent $e): array => $e->toArray(),
			$this->eventMapper->findByRoundAndStudent($round->getId(), $updated->getStudentUid())
		);

		return new JSONResponse([
			'ok' => true,
			'submission' => [
				'submissionId' => $updated->getId(),
				'studentUid' => $updated->getStudentUid(),
				'fileName' => $updated->getFileName(),
				'fileSize' => $updated->getFileSize(),
				'uploadedAt' => $updated->getUploadedAt(),
				'files' => $this->getSerializedSubmissionFiles($updated),
				'events' => $events,
				'late' => $this->gradingService->isLate($updated->getUploadedAt(), $round->getDueDate(), $round->getDueTime()),
				'grade' => $updated->getGrade(),
				'comment' => $updated->getComment(),
				'gradedAt' => $updated->getGradedAt(),
				'returnedAt' => $updated->getReturnedAt(),
			],
		]);
	}

	#[NoAdminRequired]
	public function gradeStudent(int $id): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen bewerten.'], Http::STATUS_FORBIDDEN);
		}

		$round = $this->roundMapper->findById($id);
		if ($round === null) {
			return new JSONResponse(['error' => 'Runde nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}
		$course = $this->courseMapper->findById($round->getCourseId());
		if ($course === null || !$this->courseAccessService->canTeachCourse($course, $uid)) {
			return new JSONResponse(['error' => 'Runde nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}

		$studentUid = trim((string)$this->request->getParam('studentUid', ''));
		if ($studentUid === '') {
			return new JSONResponse(['error' => 'studentUid erforderlich.'], Http::STATUS_BAD_REQUEST);
		}
		if (!$this->courseStudentMapper->isStudentInCourse($course->getId(), $studentUid)) {
			return new JSONResponse(['error' => 'Schüler gehört nicht zu diesem Unterricht.'], Http::STATUS_BAD_REQUEST);
		}

		$submission = $this->submissionMapper->findByRoundAndStudent($round->getId(), $studentUid);

		// Manuellen Eintrag entfernen (Tabelle: Feld geleert bzw. „geprüft“ zurückgenommen).
		if (filter_var($this->request->getParam('clear', false), FILTER_VALIDATE_BOOLEAN)) {
			if ($submission === null) {
				return new JSONResponse(['ok' => true, 'submission' => null]);
			}
			if ($submission->getUploadedAt() === null
				&& $submission->getReturnedAt() === null
				&& $submission->getFilePath() === null
				&& $this->submissionFileMapper->findBySubmissionId($submission->getId()) === []) {
				// Reine Lehrkraft-Eintragung ohne Abgabe: Zeile komplett entfernen.
				$this->submissionMapper->delete($submission);
				return new JSONResponse(['ok' => true, 'submission' => null]);
			}
			$submission->setGrade(null);
			$submission->setNotDone(0);
			$submission->setGradedAt(null);
			$submission->setGradedBy(null);
			// Ohne Bewertung gilt die HÜ nicht mehr als zurückgegeben, sonst bliebe die Abgabe gesperrt.
			$submission->setReturnedAt(null);
			$this->submissionMapper->update($submission);
			$teacherName = $this->userManager->get($uid)?->getDisplayName() ?: $uid;
			$this->eventMapper->logEvent($round->getId(), $studentUid, 'graded', $teacherName, 'Bewertung entfernt');
			return new JSONResponse(['ok' => true, 'submission' => null]);
		}

		if ($submission === null) {
			$submission = new HueSubmission();
			$submission->setRoundId($round->getId());
			$submission->setStudentUid($studentUid);
			/** @var HueSubmission $submission */
			$submission = $this->submissionMapper->insert($submission);
		}

		return $this->applyGrade($submission, $round, $course, $uid);
	}

	private function applyGrade(HueSubmission $submission, HueRound $round, Course $course, string $teacherUid): JSONResponse {
		$gradeRaw = $this->request->getParam('grade');
		$commentRaw = $this->request->getParam('comment');
		$maxPoints = $round->getMaxPoints();

		// „nicht gemacht“ (Tabelle: x, -, n oder f) zählt wie 0 Punkte, ist aber von „0 Punkte“ unterscheidbar.
		$notDone = filter_var($this->request->getParam('notDone', false), FILTER_VALIDATE_BOOLEAN);
		if ($notDone) {
			if ($maxPoints <= 0) {
				return new JSONResponse(['error' => '„Nicht gemacht“ gibt es nur bei Hausübungen mit Punkten.'], Http::STATUS_BAD_REQUEST);
			}
			if ($submission->getUploadedAt() !== null) {
				return new JSONResponse(['error' => 'Es liegt eine Abgabe vor – bitte Punkte eintragen (0 = sehr schlecht gemacht).'], Http::STATUS_BAD_REQUEST);
			}
			$gradeRaw = '0';
		}

		$grade = null;
		if ($maxPoints > 0) {
			$normalizedGrade = is_string($gradeRaw) ? str_replace(',', '.', trim($gradeRaw)) : $gradeRaw;
			if (!is_numeric($normalizedGrade)) {
				return new JSONResponse(['error' => "Punkte müssen eine Zahl zwischen 0 und {$maxPoints} sein."], Http::STATUS_BAD_REQUEST);
			}
			$grade = round((float)$normalizedGrade, 2);
			if ($grade < 0 || $grade > $maxPoints) {
				return new JSONResponse(['error' => "Punkte müssen zwischen 0 und {$maxPoints} liegen."], Http::STATUS_BAD_REQUEST);
			}
		}

		$comment = null;
		if ($commentRaw !== null) {
			$trimmed = trim((string)$commentRaw);
			if (mb_strlen($trimmed) > HueGradingService::COMMENT_MAX_LENGTH) {
				return new JSONResponse(['error' => 'Kommentar darf höchstens 1000 Zeichen lang sein.'], Http::STATUS_BAD_REQUEST);
			}
			$comment = $trimmed !== '' ? $trimmed : null;
		}

		$submission->setGrade($grade);
		$submission->setNotDone($notDone ? 1 : 0);
		$submission->setComment($comment);
		$submission->setGradedAt((int)(microtime(true) * 1000));
		$submission->setGradedBy($teacherUid);
		/** @var HueSubmission $updated */
		$updated = $this->submissionMapper->update($submission);

		$teacherName = $this->userManager->get($teacherUid)?->getDisplayName() ?: $teacherUid;
		$baseDetail = $maxPoints > 0
			? ($notDone ? "Nicht gemacht (0/{$maxPoints} Punkte)" : "{$grade}/{$maxPoints} Punkte")
			: 'Geprüft (ohne Punkte)';
		$detail = $baseDetail . ($comment !== null ? ' · ' . $comment : '');
		$this->eventMapper->logEvent($round->getId(), $updated->getStudentUid(), 'graded', $teacherName, $detail);

		if ($updated->getReturnedAt() !== null) {
			$this->notificationService->notifySubmissionGraded($course, $round, $updated->getStudentUid(), $grade);
		}

		$events = array_map(
			static fn(HueEvent $e): array => $e->toArray(),
			$this->eventMapper->findByRoundAndStudent($round->getId(), $updated->getStudentUid())
		);

		return new JSONResponse([
			'ok' => true,
			'submission' => [
				'submissionId' => $updated->getId(),
				'studentUid' => $updated->getStudentUid(),
				'fileName' => $updated->getFileName(),
				'fileSize' => $updated->getFileSize(),
				'uploadedAt' => $updated->getUploadedAt(),
				'files' => $this->getSerializedSubmissionFiles($updated),
				'events' => $events,
				'late' => $this->gradingService->isLate($updated->getUploadedAt(), $round->getDueDate(), $round->getDueTime()),
				'grade' => $updated->getGrade(),
				'notDone' => $updated->getNotDone() === 1,
				'comment' => $updated->getComment(),
				'gradedAt' => $updated->getGradedAt(),
				'returnedAt' => $updated->getReturnedAt(),
			],
		]);
	}

	#[NoAdminRequired]
	public function returnSubmission(int $id): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen Hausübungen zurückgeben.'], Http::STATUS_FORBIDDEN);
		}

		$submission = $this->submissionMapper->findById($id);
		if ($submission === null) {
			return new JSONResponse(['error' => 'Abgabe nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}
		$round = $this->roundMapper->findById($submission->getRoundId());
		if ($round === null) {
			return new JSONResponse(['error' => 'Runde nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}
		$course = $this->courseMapper->findById($round->getCourseId());
		if ($course === null || !$this->courseAccessService->canTeachCourse($course, $uid)) {
			return new JSONResponse(['error' => 'Abgabe nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}
		$maxPoints = $round->getMaxPoints();
		if ($maxPoints > 0 && $submission->getGrade() === null) {
			return new JSONResponse(['error' => 'Bitte zuerst Punkte vergeben, bevor die Hausübung zurückgegeben wird.'], Http::STATUS_BAD_REQUEST);
		}

		$nowMs = (int)(microtime(true) * 1000);
		if ($submission->getGradedAt() === null) {
			$submission->setGradedAt($nowMs);
			$submission->setGradedBy($uid);
		}
		$submission->setReturnedAt($nowMs);
		/** @var HueSubmission $updated */
		$updated = $this->submissionMapper->update($submission);

		$teacherName = $this->userManager->get($uid)?->getDisplayName() ?: $uid;
		$retDetail = $maxPoints > 0 ? $updated->getGrade() . '/' . $maxPoints . ' Punkte' : 'Ohne Punkte';
		$this->eventMapper->logEvent($round->getId(), $updated->getStudentUid(), 'returned', $teacherName, $retDetail);
		$this->notificationService->notifySubmissionGraded($course, $round, $updated->getStudentUid(), $updated->getGrade());

		$events = array_map(
			static fn(HueEvent $e): array => $e->toArray(),
			$this->eventMapper->findByRoundAndStudent($round->getId(), $updated->getStudentUid())
		);

		return new JSONResponse([
			'ok' => true,
			'submission' => [
				'submissionId' => $updated->getId(),
				'studentUid' => $updated->getStudentUid(),
				'fileName' => $updated->getFileName(),
				'fileSize' => $updated->getFileSize(),
				'uploadedAt' => $updated->getUploadedAt(),
				'files' => $this->getSerializedSubmissionFiles($updated),
				'events' => $events,
				'late' => $this->gradingService->isLate($updated->getUploadedAt(), $round->getDueDate(), $round->getDueTime()),
				'grade' => $updated->getGrade(),
				'comment' => $updated->getComment(),
				'gradedAt' => $updated->getGradedAt(),
				'returnedAt' => $updated->getReturnedAt(),
			],
		]);
	}

	#[NoAdminRequired]
	public function returnAll(int $id): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		if ($uid === '' || !$this->roleService->isTeacher($uid)) {
			return new JSONResponse(['error' => 'Nur Lehrkräfte dürfen Hausübungen zurückgeben.'], Http::STATUS_FORBIDDEN);
		}

		$round = $this->roundMapper->findById($id);
		if ($round === null) {
			return new JSONResponse(['error' => 'Runde nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}
		$course = $this->courseMapper->findById($round->getCourseId());
		if ($course === null || !$this->courseAccessService->canTeachCourse($course, $uid)) {
			return new JSONResponse(['error' => 'Runde nicht gefunden.'], Http::STATUS_NOT_FOUND);
		}

		$nowMs = (int)(microtime(true) * 1000);
		$teacherName = $this->userManager->get($uid)?->getDisplayName() ?: $uid;
		$returnedCount = 0;
		$maxPoints = $round->getMaxPoints();

		foreach ($this->submissionMapper->findByRoundId($round->getId()) as $sub) {
			$isReviewed = $maxPoints > 0 ? $sub->getGrade() !== null : $sub->getGradedAt() !== null;
			if (!$isReviewed || $sub->getReturnedAt() !== null) {
				continue;
			}
			$sub->setReturnedAt($nowMs);
			/** @var HueSubmission $updated */
			$updated = $this->submissionMapper->update($sub);
			$retDetail = $maxPoints > 0 ? $updated->getGrade() . '/' . $maxPoints . ' Punkte' : 'Ohne Punkte';
			$this->eventMapper->logEvent($round->getId(), $updated->getStudentUid(), 'returned', $teacherName, $retDetail);
			$this->notificationService->notifySubmissionGraded($course, $round, $updated->getStudentUid(), $updated->getGrade());
			$returnedCount++;
		}

		return new JSONResponse([
			'ok' => true,
			'returnedCount' => $returnedCount,
		]);
	}

	private function isStudentUploadLocked(HueRound $round): bool {
		if ($round->isAllowLate()) {
			return false;
		}
		$nowMs = (int)(microtime(true) * 1000);
		return $nowMs > $this->gradingService->deadlineMs($round->getDueDate(), $round->getDueTime());
	}

	private function parseAllowLateParam(mixed $val): bool {
		if (is_bool($val)) {
			return $val;
		}
		if (is_int($val)) {
			return $val !== 0;
		}
		$str = strtolower(trim((string)$val));
		return !in_array($str, ['0', 'false', 'no', 'off', ''], true);
	}

	private function canAccessCourse(string $uid, Course $course): bool {
		if ($this->roleService->isTeacher($uid)) {
			return $this->courseAccessService->canTeachCourse($course, $uid);
		}
		$user = $this->userSession->getUser();
		$studentKey = $user !== null ? $this->studentService->resolveStudentKeyForUser($user) : $uid;
		return $this->courseStudentMapper->isStudentInCourse($course->getId(), $studentKey);
	}

	private function serializeRoundForTeacher(HueRound $round, Course $course): array {
		$studentUids = $this->courseStudentMapper->findStudentUidsByCourseId($course->getId());
		$students = $this->studentService->resolveRosterByKeys($studentUids);
		$submissions = $this->submissionMapper->findByRoundId($round->getId());
		$subByUid = [];
		foreach ($submissions as $sub) {
			$subByUid[$sub->getStudentUid()] = $sub;
		}

		$uploaded = 0;
		$graded = 0;
		$returned = 0;
		$late = 0;
		foreach ($students as $st) {
			$sub = $subByUid[$st['uid']] ?? null;
			if ($sub !== null && $sub->getFilePath() !== null) {
				$uploaded++;
				if ($this->gradingService->isLate($sub->getUploadedAt(), $round->getDueDate(), $round->getDueTime())) {
					$late++;
				}
			}
			if ($sub !== null && ($sub->getGradedAt() !== null || $sub->getGrade() !== null)) {
				$graded++;
			}
			if ($sub !== null && $sub->getReturnedAt() !== null) {
				$returned++;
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
			'angabeFileName' => $round->getAngabeFileName(),
			'hasSolution' => $round->getSolutionFilePath() !== null,
			'solutionFileName' => $round->getSolutionFileName(),
			'solutionNotes' => $round->getSolutionNotes(),
			'bookFileName' => $round->getBookFileName(),
			'bookPages' => $round->getBookPages(),
			'solutionBookFileName' => $round->getSolutionBookFileName(),
			'solutionBookPages' => $round->getSolutionBookPages(),
			'stats' => [
				'students' => count($students),
				'uploaded' => $uploaded,
				'graded' => $graded,
				'returned' => $returned,
				'ungraded' => count($students) - $graded,
				'late' => $late,
			],
		];
	}

	private function serializeRoundForStudent(HueRound $round, Course $course, string $studentUid): array {
		$sub = $this->submissionMapper->findByRoundAndStudent($round->getId(), $studentUid);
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
			'angabeFileName' => $round->getAngabeFileName(),
			'mySubmission' => $sub !== null ? $this->serializeStudentSubmission($sub, $round) : null,
		];
	}

	private function buildFileResponse(string $content, string $fileName): DataDownloadResponse {
		$response = new DataDownloadResponse(
			$content,
			$fileName,
			$this->fileService->contentTypeForFileName($fileName)
		);
		if ($this->request->getParam('inline') === '1') {
			$safe = str_replace(['"', "\r", "\n"], '_', $fileName);
			$response->addHeader('Content-Disposition', 'inline; filename="' . $safe . '"');
			$csp = new ContentSecurityPolicy();
			$csp->addAllowedFrameAncestorDomain("'self'");
			$response->setContentSecurityPolicy($csp);
		}
		return $response;
	}

	private function serializeStudentSubmission(HueSubmission $sub, HueRound $round): array {
		$isReturned = $sub->getReturnedAt() !== null;
		$allEvents = $this->eventMapper->findByRoundAndStudent($round->getId(), $sub->getStudentUid());
		$visibleEvents = [];
		foreach ($allEvents as $ev) {
			// KI-Entwürfe sind rein intern und bleiben auch nach der Rückgabe verborgen.
			if ($ev->getEventType() === 'ai_reviewed') {
				continue;
			}
			if (!$isReturned && in_array($ev->getEventType(), ['graded', 'returned'], true)) {
				continue;
			}
			$visibleEvents[] = $ev->toArray();
		}

		return [
			'submissionId' => $sub->getId(),
			'fileName' => $sub->getFileName(),
			'fileSize' => $sub->getFileSize(),
			'uploadedAt' => $sub->getUploadedAt(),
			'files' => $this->getSerializedSubmissionFiles($sub),
			'events' => $visibleEvents,
			'late' => $this->gradingService->isLate($sub->getUploadedAt(), $round->getDueDate(), $round->getDueTime()),
			'grade' => $isReturned ? $sub->getGrade() : null,
			'notDone' => $isReturned && $sub->getNotDone() === 1,
			'comment' => $isReturned ? $sub->getComment() : null,
			'gradedAt' => $isReturned ? $sub->getGradedAt() : null,
			'returnedAt' => $sub->getReturnedAt(),
		];
	}

	/**
	 * @return array<int, array{id: int, fileName: string, fileSize: int, uploadedAt: int}>
	 */
	private function getSerializedSubmissionFiles(HueSubmission $sub): array {
		$entities = $this->submissionFileMapper->findBySubmissionId($sub->getId());
		if ($entities !== []) {
			return array_map(static fn(HueSubmissionFile $f): array => $f->toArray(), $entities);
		}
		if ($sub->getFilePath() !== null && $sub->getFileName() !== null) {
			return [[
				'id' => 0,
				'fileName' => $sub->getFileName(),
				'fileSize' => $sub->getFileSize() ?? 0,
				'uploadedAt' => $sub->getUploadedAt() ?? 0,
			]];
		}
		return [];
	}

	/**
	 * Normalizes single (`file`) or multi (`files[]`) PHP $_FILES entries into a flat list.
	 *
	 * @return array<int, array{tmp_name: string, name: string, size: int, error: int}>
	 */
	private function collectUploadedFiles(): array {
		$multi = $this->request->getUploadedFile('files');
		if (is_array($multi)) {
			if (isset($multi['name']) && is_array($multi['name'])) {
				$list = [];
				foreach ($multi['name'] as $idx => $name) {
					$list[] = [
						'name' => (string)$name,
						'tmp_name' => (string)($multi['tmp_name'][$idx] ?? ''),
						'size' => (int)($multi['size'][$idx] ?? 0),
						'error' => (int)($multi['error'][$idx] ?? UPLOAD_ERR_NO_FILE),
					];
				}
				return $list;
			}
			if (isset($multi['name'])) {
				return [$multi];
			}
			// Indexed array of file arrays
			$list = [];
			foreach ($multi as $entry) {
				if (is_array($entry) && isset($entry['name'])) {
					$list[] = $entry;
				}
			}
			if ($list !== []) {
				return $list;
			}
		}

		$single = $this->request->getUploadedFile('file');
		return is_array($single) ? [$single] : [];
	}

	private function buildTeacherRoundDetails(HueRound $round, Course $course): array {
		$studentUids = $this->courseStudentMapper->findStudentUidsByCourseId($course->getId());
		$students = $this->studentService->resolveRosterByKeys($studentUids);
		$submissions = $this->submissionMapper->findByRoundId($round->getId());
		$subByUid = [];
		foreach ($submissions as $sub) {
			$subByUid[$sub->getStudentUid()] = $sub;
		}

		$eventsByUid = [];
		foreach ($this->eventMapper->findByRoundId($round->getId()) as $ev) {
			$eventsByUid[$ev->getStudentUid()][] = $ev->toArray();
		}

		$rows = [];
		foreach ($students as $st) {
			$sub = $subByUid[$st['uid']] ?? null;
			$rows[] = [
				'submissionId' => $sub?->getId(),
				'studentUid' => $st['uid'],
				'displayName' => $st['displayName'],
				'email' => $st['email'],
				'fileName' => $sub?->getFileName(),
				'fileSize' => $sub?->getFileSize(),
				'uploadedAt' => $sub?->getUploadedAt(),
				'files' => $sub !== null ? $this->getSerializedSubmissionFiles($sub) : [],
				'events' => $eventsByUid[$st['uid']] ?? [],
				'late' => $sub !== null ? $this->gradingService->isLate($sub->getUploadedAt(), $round->getDueDate(), $round->getDueTime()) : false,
				'grade' => $sub?->getGrade(),
				'comment' => $sub?->getComment(),
				'gradedAt' => $sub?->getGradedAt(),
				'returnedAt' => $sub?->getReturnedAt(),
			];
		}

		return [
			'round' => $this->serializeRoundForTeacher($round, $course),
			'submissions' => $rows,
			'gradingPolicy' => $this->gradingService->getGradingPolicy($round->getMaxPoints()),
		];
	}
}
