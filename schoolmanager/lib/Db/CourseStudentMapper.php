<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<CourseStudent>
 */
class CourseStudentMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'sm_course_students', CourseStudent::class);
	}

	/**
	 * @return string[]
	 */
	public function findStudentUidsByCourseId(int $courseId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('student_uid')
			->from($this->getTableName())
			->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)));

		$result = $qb->executeQuery();
		$uids = [];
		while ($row = $result->fetch()) {
			$uids[] = (string)$row['student_uid'];
		}
		$result->closeCursor();
		return $uids;
	}

	/**
	 * @return int[]
	 */
	public function findCourseIdsByStudentUid(string $studentUid): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('course_id')
			->from($this->getTableName())
			->where($qb->expr()->eq('student_uid', $qb->createNamedParameter($studentUid)));

		$result = $qb->executeQuery();
		$ids = [];
		while ($row = $result->fetch()) {
			$ids[] = (int)$row['course_id'];
		}
		$result->closeCursor();
		return $ids;
	}

	public function isStudentInCourse(int $courseId, string $studentUid): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from($this->getTableName())
			->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('student_uid', $qb->createNamedParameter($studentUid)))
			->setMaxResults(1);

		$result = $qb->executeQuery();
		$found = $result->fetch() !== false;
		$result->closeCursor();
		return $found;
	}

	/**
	 * @param string[] $studentUids
	 */
	public function replaceStudents(int $courseId, array $studentUids): void {
		$this->deleteByCourseId($courseId);
		$unique = array_values(array_unique($studentUids));
		foreach ($unique as $uid) {
			$entity = new CourseStudent();
			$entity->setCourseId($courseId);
			$entity->setStudentUid($uid);
			$this->insert($entity);
		}
	}

	public function deleteByCourseId(int $courseId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}
}
