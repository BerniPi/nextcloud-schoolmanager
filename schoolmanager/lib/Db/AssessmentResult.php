<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Per-student result (points, computed grade, absence flags) for an assessment.
 *
 * @method int getAssessmentId()
 * @method void setAssessmentId(int $assessmentId)
 * @method string getStudentUid()
 * @method void setStudentUid(string $studentUid)
 * @method float|null getPoints()
 * @method void setPoints(?float $points)
 * @method int|null getGrade()
 * @method void setGrade(?int $grade)
 * @method int getIsAbsent()
 * @method void setIsAbsent(int $isAbsent)
 * @method int getIsMadeUp()
 * @method void setIsMadeUp(int $isMadeUp)
 * @method string|null getNote()
 * @method void setNote(?string $note)
 */
class AssessmentResult extends Entity {
	protected int $assessmentId = 0;
	protected string $studentUid = '';
	protected ?float $points = null;
	protected ?int $grade = null;
	protected int $isAbsent = 0;
	protected int $isMadeUp = 0;
	protected ?string $note = null;

	public function __construct() {
		$this->addType('id', 'integer');
		$this->addType('assessmentId', 'integer');
		$this->addType('points', 'float');
		$this->addType('grade', 'integer');
		$this->addType('isAbsent', 'integer');
		$this->addType('isMadeUp', 'integer');
	}

	public function isAbsent(): bool {
		return $this->getIsAbsent() === 1;
	}

	public function isMadeUp(): bool {
		return $this->getIsMadeUp() === 1;
	}

	public function toArray(): array {
		return [
			'id' => $this->getId(),
			'assessmentId' => $this->getAssessmentId(),
			'studentUid' => $this->getStudentUid(),
			'points' => $this->getPoints(),
			'grade' => $this->getGrade(),
			'isAbsent' => $this->isAbsent(),
			'isMadeUp' => $this->isMadeUp(),
			'note' => $this->getNote(),
		];
	}
}
