<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<ObservationScore>
 */
class ObservationScoreMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'sm_observation_scores', ObservationScore::class);
	}

	/**
	 * @return ObservationScore[]
	 */
	public function findByObservationId(int $observationId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('observation_id', $qb->createNamedParameter($observationId, IQueryBuilder::PARAM_INT)))
			->orderBy('student_uid', 'ASC');

		return $this->findEntities($qb);
	}

	/**
	 * Scores of all observations of a course for one student (for grade evaluation).
	 *
	 * @param int[] $observationIds
	 * @return array<int, array{points: float, maxPoints: float}>
	 */
	public function findScoresByCourseStudent(string $studentUid, array $observationIds): array {
		if ($observationIds === []) {
			return [];
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select('s.points', 'o.max_points')
			->from($this->getTableName(), 's')
			->join('s', 'sm_observations', 'o', $qb->expr()->eq('s.observation_id', 'o.id'))
			->where($qb->expr()->eq('s.student_uid', $qb->createNamedParameter($studentUid)))
			->andWhere($qb->expr()->in('o.id', $qb->createNamedParameter($observationIds, IQueryBuilder::PARAM_INT_ARRAY)));

		$result = $qb->executeQuery();
		$rows = [];
		while ($row = $result->fetch()) {
			$rows[] = [
				'points' => (float)$row['points'],
				'maxPoints' => (float)$row['max_points'],
			];
		}
		$result->closeCursor();
		return $rows;
	}

	public function findByObservationStudent(int $observationId, string $studentUid): ?ObservationScore {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('observation_id', $qb->createNamedParameter($observationId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('student_uid', $qb->createNamedParameter($studentUid)))
			->setMaxResults(1);

		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException $e) {
			return null;
		}
	}

	public function deleteByObservationId(int $observationId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('observation_id', $qb->createNamedParameter($observationId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}
}
