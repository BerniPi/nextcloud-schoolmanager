<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Final grade per course + student + semester (manual grade overrides the suggestion).
 *
 * @method int getCourseId()
 * @method void setCourseId(int $courseId)
 * @method string getStudentUid()
 * @method void setStudentUid(string $studentUid)
 * @method int getSemester()
 * @method void setSemester(int $semester)
 * @method float|null getSuggestedGrade()
 * @method void setSuggestedGrade(?float $suggestedGrade)
 * @method int|null getManualGrade()
 * @method void setManualGrade(?int $manualGrade)
 * @method string|null getNote()
 * @method void setNote(?string $note)
 */
class CourseFinalGrade extends Entity {
	protected int $courseId = 0;
	protected string $studentUid = '';
	protected int $semester = 1;
	protected ?float $suggestedGrade = null;
	protected ?int $manualGrade = null;
	protected ?string $note = null;

	public function __construct() {
		$this->addType('id', 'integer');
		$this->addType('courseId', 'integer');
		$this->addType('semester', 'integer');
		$this->addType('suggestedGrade', 'float');
		$this->addType('manualGrade', 'integer');
	}

	public function toArray(): array {
		return [
			'id' => $this->getId(),
			'courseId' => $this->getCourseId(),
			'studentUid' => $this->getStudentUid(),
			'semester' => $this->getSemester(),
			'suggestedGrade' => $this->getSuggestedGrade(),
			'manualGrade' => $this->getManualGrade(),
			'note' => $this->getNote(),
		];
	}
}
