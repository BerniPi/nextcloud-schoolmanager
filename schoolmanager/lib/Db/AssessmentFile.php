<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Datei zu einer Arbeit/Prüfung (z. B. Angabe Gruppe A, Lösung). Nur für Lehrkräfte.
 *
 * @method int getAssessmentId()
 * @method void setAssessmentId(int $assessmentId)
 * @method string|null getLabel()
 * @method void setLabel(?string $label)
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
class AssessmentFile extends Entity {
	protected int $assessmentId = 0;
	protected ?string $label = null;
	protected string $filePath = '';
	protected string $fileName = '';
	protected int $fileSize = 0;
	protected ?int $fileId = null;
	protected int $uploadedAt = 0;

	public function __construct() {
		$this->addType('id', 'integer');
		$this->addType('assessmentId', 'integer');
		$this->addType('fileSize', 'integer');
		$this->addType('fileId', 'integer');
		$this->addType('uploadedAt', 'integer');
	}

	/**
	 * @return array{id: int, label: ?string, fileName: string, fileSize: int, uploadedAt: int}
	 */
	public function toArray(): array {
		return [
			'id' => $this->getId(),
			'label' => $this->getLabel(),
			'fileName' => $this->getFileName(),
			'fileSize' => $this->getFileSize(),
			'uploadedAt' => $this->getUploadedAt(),
		];
	}
}
