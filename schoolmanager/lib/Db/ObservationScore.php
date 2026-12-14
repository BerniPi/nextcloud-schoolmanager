<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Per-student score for an observation.
 *
 * @method int getObservationId()
 * @method void setObservationId(int $observationId)
 * @method string getStudentUid()
 * @method void setStudentUid(string $studentUid)
 * @method float getPoints()
 * @method void setPoints(float $points)
 * @method string|null getNote()
 * @method void setNote(?string $note)
 */
class ObservationScore extends Entity {
	protected int $observationId = 0;
	protected string $studentUid = '';
	protected float $points = 0.0;
	protected ?string $note = null;

	public function __construct() {
		$this->addType('id', 'integer');
		$this->addType('observationId', 'integer');
		$this->addType('points', 'float');
	}

	public function toArray(): array {
		return [
			'id' => $this->getId(),
			'observationId' => $this->getObservationId(),
			'studentUid' => $this->getStudentUid(),
			'points' => $this->getPoints(),
			'note' => $this->getNote(),
		];
	}
}
