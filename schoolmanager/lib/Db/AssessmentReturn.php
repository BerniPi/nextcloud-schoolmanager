<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Return tracking for a signed-back assessment paper (Rücklauf).
 *
 * @method int getAssessmentId()
 * @method void setAssessmentId(int $assessmentId)
 * @method string getStudentUid()
 * @method void setStudentUid(string $studentUid)
 * @method string|null getReturnedDate()
 * @method void setReturnedDate(?string $returnedDate)
 * @method string getDueDate()
 * @method void setDueDate(string $dueDate)
 * @method int getIsSigned()
 * @method void setIsSigned(int $isSigned)
 * @method string|null getSignedDate()
 * @method void setSignedDate(?string $signedDate)
 * @method int|null getNotifiedAt()
 * @method void setNotifiedAt(?int $notifiedAt)
 * @method int|null getTeacherNotifiedAt()
 * @method void setTeacherNotifiedAt(?int $teacherNotifiedAt)
 */
class AssessmentReturn extends Entity {
	protected int $assessmentId = 0;
	protected string $studentUid = '';
	protected ?string $returnedDate = null;
	protected string $dueDate = '';
	protected int $isSigned = 0;
	protected ?string $signedDate = null;
	protected ?int $notifiedAt = null;
	protected ?int $teacherNotifiedAt = null;

	public function __construct() {
		$this->addType('id', 'integer');
		$this->addType('assessmentId', 'integer');
		$this->addType('isSigned', 'integer');
		$this->addType('notifiedAt', 'integer');
		$this->addType('teacherNotifiedAt', 'integer');
	}

	public function isSigned(): bool {
		return $this->getIsSigned() === 1;
	}

	public function toArray(): array {
		return [
			'id' => $this->getId(),
			'assessmentId' => $this->getAssessmentId(),
			'studentUid' => $this->getStudentUid(),
			'returnedDate' => $this->getReturnedDate(),
			'dueDate' => $this->getDueDate(),
			'isSigned' => $this->isSigned(),
			'signedDate' => $this->getSignedDate(),
		];
	}
}
