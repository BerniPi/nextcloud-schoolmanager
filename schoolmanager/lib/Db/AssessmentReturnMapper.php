<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<AssessmentReturn>
 */
class AssessmentReturnMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'sm_assessment_returns', AssessmentReturn::class);
	}

	/**
	 * @return AssessmentReturn[]
	 */
	public function findByAssessmentId(int $assessmentId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('assessment_id', $qb->createNamedParameter($assessmentId, IQueryBuilder::PARAM_INT)))
			->orderBy('student_uid', 'ASC');

		return $this->findEntities($qb);
	}

	public function findByAssessmentStudent(int $assessmentId, string $studentUid): ?AssessmentReturn {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('assessment_id', $qb->createNamedParameter($assessmentId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('student_uid', $qb->createNamedParameter($studentUid)))
			->setMaxResults(1);

		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException $e) {
			return null;
		}
	}

	public function deleteByAssessmentId(int $assessmentId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('assessment_id', $qb->createNamedParameter($assessmentId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	/**
	 * Offene Rückläufe eines Schülers (Frist erreicht/abgelaufen, nicht
	 * unterschrieben, noch nicht benachrichtigt) inkl. Titel, Typ und Fach.
	 *
	 * @return array<int, array{id: int, assessmentId: int, dueDate: string, title: string, type: string, subject: string}>
	 */
	public function findPendingDueByStudent(string $studentKey, string $today): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('r.id', 'r.assessment_id', 'r.due_date', 'a.title', 'a.type', 'c.subject')
			->from($this->getTableName(), 'r')
			->join('r', 'sm_assessments', 'a', $qb->expr()->eq('r.assessment_id', 'a.id'))
			->join('a', 'sm_courses', 'c', $qb->expr()->eq('c.id', 'a.course_id'))
			->where($qb->expr()->eq('r.student_uid', $qb->createNamedParameter($studentKey)))
			->andWhere($qb->expr()->eq('r.is_signed', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lte('r.due_date', $qb->createNamedParameter($today)))
			->andWhere($qb->expr()->isNull('r.notified_at'))
			->orderBy('r.due_date', 'ASC');

		$result = $qb->executeQuery();
		$rows = [];
		while ($row = $result->fetch()) {
			$rows[] = [
				'id' => (int)$row['id'],
				'assessmentId' => (int)$row['assessment_id'],
				'dueDate' => (string)$row['due_date'],
				'title' => (string)$row['title'],
				'type' => (string)$row['type'],
				'subject' => (string)$row['subject'],
			];
		}
		$result->closeCursor();
		return $rows;
	}

	/**
	 * Aggregierte offene Rückläufe je Arbeit für eine Lehrkraft (Frist erreicht/
	 * abgelaufen, nicht unterschrieben, noch nicht benachrichtigt) – für
	 * geleitete Unterrichte und jene aus $coCourseIds (Teamteaching).
	 *
	 * @param int[] $coCourseIds
	 * @return array<int, array{assessmentId: int, courseId: int, ownerUid: string, title: string, type: string, subject: string, dueDate: string, openCount: int}>
	 */
	public function findPendingDueByTeacher(string $teacherUid, string $today, array $coCourseIds = []): array {
		// Every column goes through selectAlias(): plain strings such as
		// 'MIN(r.due_date) AS due_date' would be quoted as a whole column by
		// QueryBuilder::select() (the dot inside the function breaks the
		// alias.column quoting), producing invalid SQL.
		$qb = $this->db->getQueryBuilder();
		$teaches = $qb->expr()->eq('c.teacher_uid', $qb->createNamedParameter($teacherUid));
		if ($coCourseIds !== []) {
			$teaches = $qb->expr()->orX(
				$teaches,
				$qb->expr()->in('c.id', $qb->createNamedParameter($coCourseIds, IQueryBuilder::PARAM_INT_ARRAY)),
			);
		}
		$qb->selectAlias('a.id', 'assessment_id')
			->selectAlias('c.id', 'course_id')
			->selectAlias('c.teacher_uid', 'owner_uid')
			->selectAlias('a.title', 'title')
			->selectAlias('a.type', 'type')
			->selectAlias('c.subject', 'subject')
			->selectAlias($qb->createFunction('MIN(r.due_date)'), 'due_date')
			->selectAlias($qb->createFunction('COUNT(*)'), 'open_count')
			->from($this->getTableName(), 'r')
			->join('r', 'sm_assessments', 'a', $qb->expr()->eq('r.assessment_id', 'a.id'))
			->join('a', 'sm_courses', 'c', $qb->expr()->eq('c.id', 'a.course_id'))
			->where($teaches)
			->andWhere($qb->expr()->eq('r.is_signed', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lte('r.due_date', $qb->createNamedParameter($today)))
			->andWhere($qb->expr()->isNull('r.teacher_notified_at'))
			->groupBy('a.id', 'c.id', 'c.teacher_uid', 'a.title', 'a.type', 'c.subject');

		$result = $qb->executeQuery();
		$rows = [];
		while ($row = $result->fetch()) {
			$rows[] = [
				'assessmentId' => (int)$row['assessment_id'],
				'courseId' => (int)$row['course_id'],
				'ownerUid' => (string)$row['owner_uid'],
				'title' => (string)$row['title'],
				'type' => (string)$row['type'],
				'subject' => (string)$row['subject'],
				'dueDate' => (string)$row['due_date'],
				'openCount' => (int)$row['open_count'],
			];
		}
		$result->closeCursor();
		return $rows;
	}

	public function markNotifiedById(int $returnId, int $notifiedAtMs): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('notified_at', $qb->createNamedParameter($notifiedAtMs, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($returnId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	public function markNotifiedByAssessment(int $assessmentId, string $today, int $notifiedAtMs): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('teacher_notified_at', $qb->createNamedParameter($notifiedAtMs, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('assessment_id', $qb->createNamedParameter($assessmentId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('is_signed', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lte('due_date', $qb->createNamedParameter($today)))
			->andWhere($qb->expr()->isNull('teacher_notified_at'))
			->executeStatement();
	}
}
