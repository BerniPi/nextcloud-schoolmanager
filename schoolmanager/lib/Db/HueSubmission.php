<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getRoundId()
 * @method void setRoundId(int $roundId)
 * @method string getStudentUid()
 * @method void setStudentUid(string $studentUid)
 * @method string|null getFilePath()
 * @method void setFilePath(?string $filePath)
 * @method string|null getFileName()
 * @method void setFileName(?string $fileName)
 * @method int|null getFileSize()
 * @method void setFileSize(?int $fileSize)
 * @method int|null getFileId()
 * @method void setFileId(?int $fileId)
 * @method int|null getUploadedAt()
 * @method void setUploadedAt(?int $uploadedAt)
 * @method float|null getGrade()
 * @method void setGrade(?float $grade)
 * @method string|null getComment()
 * @method void setComment(?string $comment)
 * @method int|null getGradedAt()
 * @method void setGradedAt(?int $gradedAt)
 * @method string|null getGradedBy()
 * @method void setGradedBy(?string $gradedBy)
 * @method int|null getReturnedAt()
 * @method void setReturnedAt(?int $returnedAt)
 * @method int getNotDone()
 * @method void setNotDone(int $notDone)
 */
class HueSubmission extends Entity {
	protected int $roundId = 0;
	protected string $studentUid = '';
	protected ?string $filePath = null;
	protected ?string $fileName = null;
	protected ?int $fileSize = null;
	protected ?int $fileId = null;
	protected ?int $uploadedAt = null;
	protected ?float $grade = null;
	protected ?string $comment = null;
	protected ?int $gradedAt = null;
	protected ?string $gradedBy = null;
	protected ?int $returnedAt = null;
	/** 1 = „nicht gemacht“ (zählt wie 0 Punkte), 0 = normal bewertet/offen. */
	protected int $notDone = 0;

	public function __construct() {
		$this->addType('id', 'integer');
		$this->addType('roundId', 'integer');
		$this->addType('fileSize', 'integer');
		$this->addType('fileId', 'integer');
		$this->addType('uploadedAt', 'integer');
		$this->addType('grade', 'float');
		$this->addType('gradedAt', 'integer');
		$this->addType('returnedAt', 'integer');
		$this->addType('notDone', 'integer');
	}
}
