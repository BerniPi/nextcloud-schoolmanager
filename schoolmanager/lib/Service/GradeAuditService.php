<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Service;

use OCA\SchoolManager\Db\GradeAuditLog;
use OCA\SchoolManager\Db\GradeAuditLogMapper;
use OCP\IUserManager;

/**
 * Protokolliert Änderungen an Bewertungen von Arbeiten sowie Semester-Endnoten
 * (inkl. Akteur, Zeitstempel, altem und neuem Stand).
 */
class GradeAuditService {
	public function __construct(
		private readonly GradeAuditLogMapper $auditLogMapper,
		private readonly StudentService $studentService,
		private readonly IUserManager $userManager,
	) {
	}

	/**
	 * @param array<string, mixed>|null $old
	 * @param array<string, mixed>|null $new
	 */
	public function recordAssessmentChange(
		int $courseId,
		int $assessmentId,
		string $studentUid,
		string $actorUid,
		string $action,
		?array $old,
		?array $new,
	): void {
		$this->record(
			$courseId,
			GradeAuditLog::ENTITY_ASSESSMENT_RESULT,
			$assessmentId,
			$studentUid,
			$actorUid,
			$action,
			$old,
			$new,
		);
	}

	/**
	 * @param array<string, mixed>|null $old
	 * @param array<string, mixed>|null $new
	 */
	public function recordFinalGradeChange(
		int $courseId,
		int $finalGradeId,
		string $studentUid,
		string $actorUid,
		string $action,
		?array $old,
		?array $new,
	): void {
		$this->record(
			$courseId,
			GradeAuditLog::ENTITY_FINAL_GRADE,
			$finalGradeId,
			$studentUid,
			$actorUid,
			$action,
			$old,
			$new,
		);
	}

	/**
	 * @param GradeAuditLog[] $logs
	 * @param array<int, string> $assessmentTitles
	 * @return array<int, array<string, mixed>>
	 */
	public function formatEntries(array $logs, array $assessmentTitles = []): array {
		if ($logs === []) {
			return [];
		}

		$studentKeys = [];
		$actorUids = [];
		foreach ($logs as $log) {
			$studentKeys[$log->getStudentUid()] = true;
			$actorUids[$log->getActorUid()] = true;
		}

		$studentNames = [];
		foreach ($this->studentService->resolveRosterByKeys(array_keys($studentKeys)) as $row) {
			$studentNames[$row['uid']] = $row['displayName'];
		}

		$actorNames = [];
		foreach (array_keys($actorUids) as $uid) {
			$user = $this->userManager->get($uid);
			$actorNames[$uid] = $user?->getDisplayName() ?? $uid;
		}

		$out = [];
		foreach ($logs as $log) {
			$old = $log->getOldValue() !== null ? json_decode($log->getOldValue(), true) : null;
			$new = $log->getNewValue() !== null ? json_decode($log->getNewValue(), true) : null;
			$out[] = [
				'id' => $log->getId(),
				'courseId' => $log->getCourseId(),
				'entityType' => $log->getEntityType(),
				'entityId' => $log->getEntityId(),
				'entityTitle' => $log->getEntityType() === GradeAuditLog::ENTITY_ASSESSMENT_RESULT
					? ($assessmentTitles[$log->getEntityId()] ?? ('Arbeit #' . $log->getEntityId()))
					: 'Endnote',
				'studentUid' => $log->getStudentUid(),
				'studentName' => $studentNames[$log->getStudentUid()] ?? $log->getStudentUid(),
				'actorUid' => $log->getActorUid(),
				'actorName' => $actorNames[$log->getActorUid()] ?? $log->getActorUid(),
				'action' => $log->getAction(),
				'oldValue' => is_array($old) ? $old : null,
				'newValue' => is_array($new) ? $new : null,
				'createdAt' => $log->getCreatedAt(),
			];
		}

		return $out;
	}

	/**
	 * @param array<string, mixed>|null $old
	 * @param array<string, mixed>|null $new
	 */
	private function record(
		int $courseId,
		string $entityType,
		int $entityId,
		string $studentUid,
		string $actorUid,
		string $action,
		?array $old,
		?array $new,
	): void {
		if ($old === $new) {
			return;
		}

		$entry = new GradeAuditLog();
		$entry->setCourseId($courseId);
		$entry->setEntityType($entityType);
		$entry->setEntityId($entityId);
		$entry->setStudentUid($studentUid);
		$entry->setActorUid($actorUid);
		$entry->setAction($action);
		$entry->setOldValue($old !== null ? json_encode($old, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : null);
		$entry->setNewValue($new !== null ? json_encode($new, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : null);
		$entry->setCreatedAt((int)(microtime(true) * 1000));

		$this->auditLogMapper->insert($entry);
	}
}
