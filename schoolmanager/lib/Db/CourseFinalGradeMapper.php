<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<CourseFinalGrade>
 */
class CourseFinalGradeMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'sm_course_final_grades', CourseFinalGrade::class);
	}

	public function findByCourseStudentSemester(int $courseId, string $studentUid, int $semester): ?CourseFinalGrade {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('student_uid', $qb->createNamedParameter($studentUid)))
			->andWhere($qb->expr()->eq('semester', $qb->createNamedParameter($semester, IQueryBuilder::PARAM_INT)))
			->setMaxResults(1);

		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException $e) {
			return null;
		}
	}

	/**
	 * Latest final grade row per student of a course (highest semester first).
	 *
	 * @return array<string, CourseFinalGrade> keyed by student_uid
	 */
	public function findLatestByCourse(int $courseId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
			->orderBy('semester', 'DESC')
			->addOrderBy('id', 'DESC');

		$result = [];
		foreach ($this->findEntities($qb) as $row) {
			if (!isset($result[$row->getStudentUid()])) {
				$result[$row->getStudentUid()] = $row;
			}
		}
		return $result;
	}

	/**
	 * Final grades of one student across all courses (for the student view).
	 *
	 * @param int[] $courseIds
	 * @return CourseFinalGrade[]
	 */
	public function findByStudentAndCourses(string $studentUid, array $courseIds): array {
		if ($courseIds === []) {
			return [];
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('student_uid', $qb->createNamedParameter($studentUid)))
			->andWhere($qb->expr()->in('course_id', $qb->createNamedParameter($courseIds, IQueryBuilder::PARAM_INT_ARRAY)))
			->orderBy('semester', 'DESC');

		return $this->findEntities($qb);
	}

	public function deleteByCourseId(int $courseId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}
}
