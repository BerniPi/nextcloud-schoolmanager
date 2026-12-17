<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Unveränderlicher Protokolleintrag für Noten- und Punkteänderungen.
 *
 * @method int getCourseId()
 * @method void setCourseId(int $courseId)
 * @method string getEntityType()
 * @method void setEntityType(string $entityType)
 * @method int getEntityId()
 * @method void setEntityId(int $entityId)
 * @method string getStudentUid()
 * @method void setStudentUid(string $studentUid)
 * @method string getActorUid()
 * @method void setActorUid(string $actorUid)
 * @method string getAction()
 * @method void setAction(string $action)
 * @method string|null getOldValue()
 * @method void setOldValue(?string $oldValue)
 * @method string|null getNewValue()
 * @method void setNewValue(?string $newValue)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 */
class GradeAuditLog extends Entity {
	public const ENTITY_ASSESSMENT_RESULT = 'assessment_result';
	public const ENTITY_FINAL_GRADE = 'final_grade';

	protected int $courseId = 0;
	protected string $entityType = '';
	protected int $entityId = 0;
	protected string $studentUid = '';
	protected string $actorUid = '';
	protected string $action = '';
	protected ?string $oldValue = null;
	protected ?string $newValue = null;
	protected int $createdAt = 0;

	public function __construct() {
		$this->addType('id', 'integer');
		$this->addType('courseId', 'integer');
		$this->addType('entityId', 'integer');
		$this->addType('createdAt', 'integer');
	}
}
