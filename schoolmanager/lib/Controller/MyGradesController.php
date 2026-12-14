<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Controller;

use OCA\SchoolManager\AppInfo\Application;
use OCA\SchoolManager\Service\GradeEvaluationService;
use OCA\SchoolManager\Service\GradingService;
use OCA\SchoolManager\Service\StudentService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Student self-service: own grades per course (graded assessments + final grade
 * only – no internal notes, observations, Mitarbeit-Kommentare or Frühwarnungen,
 * mirroring Notenmanager's /meine-noten privacy rules).
 */
class MyGradesController extends Controller {
	public function __construct(
		IRequest $request,
		private readonly IUserSession $userSession,
		private readonly StudentService $studentService,
		private readonly GradeEvaluationService $gradeEvaluationService,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	public function meineNoten(): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(['error' => 'Nicht angemeldet.'], Http::STATUS_UNAUTHORIZED);
		}

		$studentKey = $this->studentService->resolveStudentKeyForUser($user);

		return new JSONResponse([
			'courses' => $this->gradeEvaluationService->getStudentGrades($studentKey),
			'gradeLabels' => GradingService::GRADE_LABELS,
		]);
	}
}
