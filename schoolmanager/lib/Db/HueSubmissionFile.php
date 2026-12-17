<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getSubmissionId()
 * @method void setSubmissionId(int $submissionId)
 * @method string getFilePath()
 * @method void setFilePath(string $filePath)
 * @method string getFileName()
 * @method void setFileName(string $fileName)
 * @method int getFileSize()
 * @method void setFileSize(int $fileSize)
 * @method int|null getFileId()
 * @method void setFileId(?int $fileId)
 * @method int getUploadedAt()
 * @method void setUploadedAt(int $uploadedAt)
 */
class HueSubmissionFile extends Entity {
	protected int $submissionId = 0;
	protected string $filePath = '';
	protected string $fileName = '';
	protected int $fileSize = 0;
	protected ?int $fileId = null;
	protected int $uploadedAt = 0;

	public function __construct() {
		$this->addType('id', 'integer');
		$this->addType('submissionId', 'integer');
		$this->addType('fileSize', 'integer');
		$this->addType('fileId', 'integer');
		$this->addType('uploadedAt', 'integer');
	}

	public function toArray(): array {
		return [
			'id' => $this->getId(),
			'fileName' => $this->getFileName(),
			'fileSize' => $this->getFileSize(),
			'uploadedAt' => $this->getUploadedAt(),
		];
	}
}
