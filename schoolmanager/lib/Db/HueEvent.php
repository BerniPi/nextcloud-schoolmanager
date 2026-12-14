<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getRoundId()
 * @method void setRoundId(int $roundId)
 * @method string getStudentUid()
 * @method void setStudentUid(string $studentUid)
 * @method string getEventType()
 * @method void setEventType(string $eventType)
 * @method string getActorName()
 * @method void setActorName(string $actorName)
 * @method string|null getDetails()
 * @method void setDetails(?string $details)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 */
class HueEvent extends Entity {
	protected int $roundId = 0;
	protected string $studentUid = '';
	protected string $eventType = '';
	protected string $actorName = '';
	protected ?string $details = null;
	protected int $createdAt = 0;

	public function __construct() {
		$this->addType('id', 'integer');
		$this->addType('roundId', 'integer');
		$this->addType('createdAt', 'integer');
	}

	public function toArray(): array {
		return [
			'id' => $this->getId(),
			'eventType' => $this->getEventType(),
			'actorName' => $this->getActorName(),
			'details' => $this->getDetails(),
			'createdAt' => $this->getCreatedAt(),
		];
	}
}
