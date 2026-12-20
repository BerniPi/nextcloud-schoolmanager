<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Controller;

use DateTimeImmutable;
use DateTimeZone;
use OCA\SchoolManager\AppInfo\Application;
use OCA\SchoolManager\Db\AssessmentReturnMapper;
use OCA\SchoolManager\Db\CourseTeacherMapper;
use OCA\SchoolManager\Service\AiReviewService;
use OCA\SchoolManager\Service\BgbbAdminService;
use OCA\SchoolManager\Service\BrandingService;
use OCA\SchoolManager\Service\HueFileService;
use OCA\SchoolManager\Service\NotificationService;
use OCA\SchoolManager\Service\RoleService;
use OCA\SchoolManager\Service\StudentService;
use OCA\SchoolManager\Service\WebUntisIcsService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\App\IAppManager;
use OCP\IRequest;
use OCP\IUserSession;

class PageController extends Controller {
	public function __construct(
		IRequest $request,
		private readonly IInitialState $initialState,
		private readonly IUserSession $userSession,
		private readonly RoleService $roleService,
		private readonly HueFileService $fileService,
		private readonly StudentService $studentService,
		private readonly AiReviewService $aiReviewService,
		private readonly AssessmentReturnMapper $assessmentReturnMapper,
		private readonly CourseTeacherMapper $courseTeacherMapper,
		private readonly NotificationService $notificationService,
		private readonly BrandingService $branding,
		private readonly IAppManager $appManager,
		private readonly BgbbAdminService $bgbbAdminService,
		private readonly WebUntisIcsService $webUntisIcsService,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(): TemplateResponse {
		$user = $this->userSession->getUser();
		$uid = $user?->getUID() ?? '';
		$displayName = $user?->getDisplayName() ?? $uid;

		$role = $uid !== '' ? $this->roleService->getRole($uid) : 'student';
		$studentKey = '';
		if ($user !== null && $role === 'student') {
			$studentKey = $this->studentService->resolveStudentKeyForUser($user);
		}

		$talkEnabled = false;
		if ($uid !== '') {
			try {
				$talkEnabled = $this->appManager->isEnabledForUser('spreed');
			} catch (\Throwable) {
				$talkEnabled = false;
			}
		}

		$this->initialState->provideInitialState('config', [
			'userId' => $uid,
			'displayName' => $displayName !== '' ? $displayName : $uid,
			'role' => $role,
			'isAdmin' => $uid !== '' ? $this->roleService->isAdmin($uid) : false,
			'teacherGroup' => $this->roleService->getTeacherGroup(),
			'maxUploadMb' => $this->fileService->getMaxUploadMb(),
			'aiEnabled' => $this->aiReviewService->isReady(),
			'talkEnabled' => $talkEnabled,
			'bgbbAdminEnabled' => $this->bgbbAdminService->isConfigured(),
			'webUntisEnabled' => $uid !== '' && $role === 'teacher' && $this->webUntisIcsService->getTeacherIcsUrl($uid) !== '',
			'appLabel' => $this->branding->getAppLabel(),
		]);

		$this->sendDueReturnNotifications($role, $uid, $studentKey);

		return new TemplateResponse(Application::APP_ID, 'main', [
			// Das Lehrkräfte-PDF-Bundle (js/schoolmanager-pdf.js, pdfjs-dist) wird
			// nur für Lehrkräfte eingebunden; Schüler sollen es nicht laden.
			// Der Frontend-Fallback (src/utils/pdf-loader.ts) greift, falls die
			// Rolle im Template nicht wie erwartet durchgereicht wird.
			'role' => $role,
		]);
	}

	/**
	 * Rücklauf-Fristen-Abgleich beim Öffnen der App (bewusst ohne Server-Cron,
	 * damit er auf jeder Nextcloud-Instanz läuft): Schüler werden zu ihren
	 * offenen Rückläufen erinnert (pro Eintrag nur einmal, gemerkt via
	 * notified_at), Lehrkräfte aggregiert je Arbeit (teacher_notified_at).
	 * Öffnet eine Lehrkraft die App, werden Leitung und alle Co-Lehrkräfte
	 * gemeinsam erinnert, weil es je Rücklauf nur einen Merker für sie gibt.
	 * Ein Fehler darf die Seitenladung niemals stören.
	 */
	private function sendDueReturnNotifications(string $role, string $uid, string $studentKey): void {
		if ($uid === '' || ($role !== 'teacher' && $studentKey === '')) {
			return;
		}
		try {
			$today = (new DateTimeImmutable('now', new DateTimeZone('Europe/Vienna')))->format('Y-m-d');
			$notifiedAt = (int)(microtime(true) * 1000);

			if ($role === 'teacher') {
				$coCourseIds = $this->courseTeacherMapper->findCourseIdsByTeacherUid($uid);
				foreach ($this->assessmentReturnMapper->findPendingDueByTeacher($uid, $today, $coCourseIds) as $row) {
					$teacherUids = array_unique([
						$row['ownerUid'],
						...$this->courseTeacherMapper->findTeacherUidsByCourseId($row['courseId']),
					]);
					foreach ($teacherUids as $teacherUid) {
						$this->notificationService->notifyReturnsOverdue(
							$teacherUid,
							$row['assessmentId'],
							$row['subject'],
							$row['title'],
							$row['openCount'],
							$row['dueDate'],
						);
					}
					$this->assessmentReturnMapper->markNotifiedByAssessment($row['assessmentId'], $today, $notifiedAt);
				}
				return;
			}

			foreach ($this->assessmentReturnMapper->findPendingDueByStudent($studentKey, $today) as $row) {
				$this->notificationService->notifyReturnDue(
					$uid,
					$row['assessmentId'],
					$row['subject'],
					$row['title'],
					$row['dueDate'],
					$row['dueDate'] < $today,
				);
				$this->assessmentReturnMapper->markNotifiedById($row['id'], $notifiedAt);
			}
		} catch (\Throwable) {
			// Benachrichtigungen dürfen die App-Seite niemals abwürgen.
		}
	}
}
