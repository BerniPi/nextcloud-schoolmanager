<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<HueEvent>
 */
class HueEventMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'sm_hue_events', HueEvent::class);
	}

	public function logEvent(
		int $roundId,
		string $studentUid,
		string $eventType,
		string $actorName,
		?string $details = null,
	): HueEvent {
		$event = new HueEvent();
		$event->setRoundId($roundId);
		$event->setStudentUid($studentUid);
		$event->setEventType($eventType);
		$event->setActorName(mb_substr($actorName, 0, 128));
		$event->setDetails($details);
		$event->setCreatedAt((int)(microtime(true) * 1000));

		/** @var HueEvent $saved */
		$saved = $this->insert($event);
		return $saved;
	}

	/**
	 * @return HueEvent[]
	 */
	public function findByRoundId(int $roundId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('round_id', $qb->createNamedParameter($roundId, IQueryBuilder::PARAM_INT)))
			->orderBy('created_at', 'DESC')
			->addOrderBy('id', 'DESC');

		return $this->findEntities($qb);
	}

	/**
	 * @return HueEvent[]
	 */
	public function findByRoundAndStudent(int $roundId, string $studentUid): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('round_id', $qb->createNamedParameter($roundId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('student_uid', $qb->createNamedParameter($studentUid)))
			->orderBy('created_at', 'DESC')
			->addOrderBy('id', 'DESC');

		return $this->findEntities($qb);
	}

	public function deleteByRoundId(int $roundId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('round_id', $qb->createNamedParameter($roundId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}
}
