<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<ParticipationEntry>
 */
class ParticipationEntryMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'sm_participation_entries', ParticipationEntry::class);
	}

	/**
	 * @return ParticipationEntry[]
	 */
	public function findByCourse(int $courseId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
			->orderBy('year', 'ASC')
			->addOrderBy('week_number', 'ASC');

		return $this->findEntities($qb);
	}

	/**
	 * @return ParticipationEntry[]
	 */
	public function findByCourseWeek(int $courseId, int $weekNumber, int $year): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('week_number', $qb->createNamedParameter($weekNumber, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('year', $qb->createNamedParameter($year, IQueryBuilder::PARAM_INT)));

		return $this->findEntities($qb);
	}

	public function findByCourseStudentWeek(int $courseId, string $studentUid, int $weekNumber, int $year): ?ParticipationEntry {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('student_uid', $qb->createNamedParameter($studentUid)))
			->andWhere($qb->expr()->eq('week_number', $qb->createNamedParameter($weekNumber, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('year', $qb->createNamedParameter($year, IQueryBuilder::PARAM_INT)))
			->setMaxResults(1);

		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException $e) {
			return null;
		}
	}

	/**
	 * @return array{plus: int, tilde: int, minus: int}
	 */
	public function countByCourseStudent(int $courseId, string $studentUid): array {
		return $this->countValues(static fn(IQueryBuilder $qb): IQueryBuilder => $qb
			->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('student_uid', $qb->createNamedParameter($studentUid))));
	}

	/**
	 * @return array{plus: int, tilde: int, minus: int}
	 */
	public function countByCourseStudentUntil(int $courseId, string $studentUid, string $cutoffDate): array {
		return $this->countValues(static fn(IQueryBuilder $qb): IQueryBuilder => $qb
			->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('student_uid', $qb->createNamedParameter($studentUid)))
			->andWhere($qb->expr()->lte('entry_date', $qb->createNamedParameter($cutoffDate))));
	}

	/**
	 * Course-wide totals over all weeks.
	 *
	 * @return array{plus: int, tilde: int, minus: int}
	 */
	public function countByCourse(int $courseId): array {
		return $this->countValues(static fn(IQueryBuilder $qb): IQueryBuilder => $qb
			->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT))));
	}

	/**
	 * Per-student totals over all weeks of a course, keyed by student_uid.
	 *
	 * @return array<string, array{plus: int, tilde: int, minus: int}>
	 */
	public function countGroupedByStudent(int $courseId): array {
		// selectAlias() is mandatory here: QueryBuilder::select() quotes every
		// argument as a plain column and replaces the previous selection, so
		// select($expr, 'plus') would reference a non-existent column `plus`
		// (and drop the earlier selections) instead of aliasing the expression.
		$qb = $this->db->getQueryBuilder();
		$qb->select('student_uid')
			->selectAlias($qb->createFunction(
				"SUM(CASE WHEN value = " . $qb->createNamedParameter(ParticipationEntry::VALUE_PLUS) . " THEN 1 ELSE 0 END)"
			), 'plus')
			->selectAlias($qb->createFunction(
				"SUM(CASE WHEN value = " . $qb->createNamedParameter(ParticipationEntry::VALUE_TILDE) . " THEN 1 ELSE 0 END)"
			), 'tilde')
			->selectAlias($qb->createFunction(
				"SUM(CASE WHEN value = " . $qb->createNamedParameter(ParticipationEntry::VALUE_MINUS) . " THEN 1 ELSE 0 END)"
			), 'minus')
			->from($this->getTableName())
			->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
			->groupBy('student_uid');

		$result = $qb->executeQuery();
		$map = [];
		while ($row = $result->fetch()) {
			$map[(string)$row['student_uid']] = [
				'plus' => (int)($row['plus'] ?? 0),
				'tilde' => (int)($row['tilde'] ?? 0),
				'minus' => (int)($row['minus'] ?? 0),
			];
		}
		$result->closeCursor();
		return $map;
	}

	/**
	 * @param callable(IQueryBuilder): IQueryBuilder $filter
	 * @return array{plus: int, tilde: int, minus: int}
	 */
	private function countValues(callable $filter): array {
		// Same selectAlias() requirement as countGroupedByStudent() above.
		$qb = $this->db->getQueryBuilder();
		$qb->selectAlias($qb->createFunction(
			"SUM(CASE WHEN value = " . $qb->createNamedParameter(ParticipationEntry::VALUE_PLUS) . " THEN 1 ELSE 0 END)"
		), 'plus')
			->selectAlias($qb->createFunction(
				"SUM(CASE WHEN value = " . $qb->createNamedParameter(ParticipationEntry::VALUE_TILDE) . " THEN 1 ELSE 0 END)"
			), 'tilde')
			->selectAlias($qb->createFunction(
				"SUM(CASE WHEN value = " . $qb->createNamedParameter(ParticipationEntry::VALUE_MINUS) . " THEN 1 ELSE 0 END)"
			), 'minus')
			->from($this->getTableName());
		$filter($qb);

		$result = $qb->executeQuery();
		$row = $result->fetch() ?: [];
		$result->closeCursor();

		return [
			'plus' => (int)($row['plus'] ?? 0),
			'tilde' => (int)($row['tilde'] ?? 0),
			'minus' => (int)($row['minus'] ?? 0),
		];
	}

	public function deleteById(int $id): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	public function deleteByCourseId(int $courseId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}
}
