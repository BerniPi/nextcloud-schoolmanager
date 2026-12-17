<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<CourseTeacher>
 */
class CourseTeacherMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'sm_course_teachers', CourseTeacher::class);
	}

	/**
	 * @return string[]
	 */
	public function findTeacherUidsByCourseId(int $courseId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('teacher_uid')
			->from($this->getTableName())
			->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC');

		$result = $qb->executeQuery();
		$uids = [];
		while ($row = $result->fetch()) {
			$uids[] = (string)$row['teacher_uid'];
		}
		$result->closeCursor();
		return $uids;
	}

	/**
	 * @return int[]
	 */
	public function findCourseIdsByTeacherUid(string $teacherUid): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('course_id')
			->from($this->getTableName())
			->where($qb->expr()->eq('teacher_uid', $qb->createNamedParameter($teacherUid)));

		$result = $qb->executeQuery();
		$ids = [];
		while ($row = $result->fetch()) {
			$ids[] = (int)$row['course_id'];
		}
		$result->closeCursor();
		return $ids;
	}

	public function isTeacherOfCourse(int $courseId, string $teacherUid): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from($this->getTableName())
			->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('teacher_uid', $qb->createNamedParameter($teacherUid)))
			->setMaxResults(1);

		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return $row !== false;
	}

	/**
	 * @param string[] $teacherUids
	 */
	public function replaceCoTeachers(int $courseId, array $teacherUids): void {
		$this->deleteByCourseId($courseId);
		$now = (int)(microtime(true) * 1000);
		$seen = [];
		foreach ($teacherUids as $uid) {
			$clean = trim($uid);
			if ($clean === '' || isset($seen[$clean])) {
				continue;
			}
			$seen[$clean] = true;
			$entry = new CourseTeacher();
			$entry->setCourseId($courseId);
			$entry->setTeacherUid($clean);
			$entry->setRole(CourseTeacher::ROLE_CO_TEACHER);
			$entry->setCreatedAt($now);
			$this->insert($entry);
		}
	}

	public function deleteByCourseId(int $courseId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}
}
