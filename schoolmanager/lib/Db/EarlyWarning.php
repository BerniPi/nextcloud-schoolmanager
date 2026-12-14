<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Frühwarnung gem. § 19 Abs 4 SchUG for a student in a course.
 *
 * @method int getCourseId()
 * @method void setCourseId(int $courseId)
 * @method string getStudentUid()
 * @method void setStudentUid(string $studentUid)
 * @method int getSemester()
 * @method void setSemester(int $semester)
 * @method string getIssuedDate()
 * @method void setIssuedDate(string $issuedDate)
 * @method string getReason()
 * @method void setReason(string $reason)
 * @method string getDueDate()
 * @method void setDueDate(string $dueDate)
 * @method int getIsSigned()
 * @method void setIsSigned(int $isSigned)
 * @method string|null getSignedDate()
 * @method void setSignedDate(?string $signedDate)
 * @method string getStatus()
 * @method void setStatus(string $status)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 */
class EarlyWarning extends Entity {
	public const STATUS_DRAFT = 'draft';
	public const STATUS_ISSUED = 'issued';
	public const STATUS_RESOLVED = 'resolved';

	protected int $courseId = 0;
	protected string $studentUid = '';
	protected int $semester = 1;
	protected string $issuedDate = '';
	protected string $reason = '';
	protected string $dueDate = '';
	protected int $isSigned = 0;
	protected ?string $signedDate = null;
	protected string $status = self::STATUS_ISSUED;
	protected int $createdAt = 0;

	public function __construct() {
		$this->addType('id', 'integer');
		$this->addType('courseId', 'integer');
		$this->addType('semester', 'integer');
		$this->addType('isSigned', 'integer');
		$this->addType('createdAt', 'integer');
	}

	public function isSigned(): bool {
		return $this->getIsSigned() === 1;
	}

	public function isActive(): bool {
		return !$this->isSigned() && $this->getStatus() !== self::STATUS_RESOLVED;
	}

	public function toArray(): array {
		return [
			'id' => $this->getId(),
			'courseId' => $this->getCourseId(),
			'studentUid' => $this->getStudentUid(),
			'semester' => $this->getSemester(),
			'issuedDate' => $this->getIssuedDate(),
			'reason' => $this->getReason(),
			'dueDate' => $this->getDueDate(),
			'isSigned' => $this->isSigned(),
			'signedDate' => $this->getSignedDate(),
			'status' => $this->getStatus(),
			'createdAt' => $this->getCreatedAt(),
		];
	}
}
