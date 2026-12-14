<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getCourseId()
 * @method void setCourseId(int $courseId)
 * @method string getTitle()
 * @method void setTitle(string $title)
 * @method string getDueDate()
 * @method void setDueDate(string $dueDate)
 * @method string|null getDueTime()
 * @method void setDueTime(?string $dueTime)
 * @method string|null getDescription()
 * @method void setDescription(?string $description)
 * @method string|null getAngabeFilePath()
 * @method void setAngabeFilePath(?string $angabeFilePath)
 * @method string|null getAngabeFileName()
 * @method void setAngabeFileName(?string $angabeFileName)
 * @method string|null getSolutionFilePath()
 * @method void setSolutionFilePath(?string $solutionFilePath)
 * @method string|null getSolutionFileName()
 * @method void setSolutionFileName(?string $solutionFileName)
 * @method string|null getSolutionNotes()
 * @method void setSolutionNotes(?string $solutionNotes)
 * @method string|null getBookFileName()
 * @method void setBookFileName(?string $bookFileName)
 * @method string|null getBookPages()
 * @method void setBookPages(?string $bookPages)
 * @method string|null getSolutionBookFileName()
 * @method void setSolutionBookFileName(?string $solutionBookFileName)
 * @method string|null getSolutionBookPages()
 * @method void setSolutionBookPages(?string $solutionBookPages)
 * @method int getMaxPoints()
 * @method void setMaxPoints(int $maxPoints)
 * @method int getAllowLate()
 * @method void setAllowLate(int $allowLate)
 * @method string getCreatedBy()
 * @method void setCreatedBy(string $createdBy)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 */
class HueRound extends Entity {
	protected int $courseId = 0;
	protected string $title = '';
	protected string $dueDate = '';
	protected ?string $dueTime = null;
	protected ?string $description = null;
	protected ?string $angabeFilePath = null;
	protected ?string $angabeFileName = null;
	protected ?string $solutionFilePath = null;
	protected ?string $solutionFileName = null;
	protected ?string $solutionNotes = null;
	protected ?string $bookFileName = null;
	protected ?string $bookPages = null;
	protected ?string $solutionBookFileName = null;
	protected ?string $solutionBookPages = null;
	protected int $maxPoints = 2;
	protected int $allowLate = 1;
	protected string $createdBy = '';
	protected int $createdAt = 0;

	public function __construct() {
		$this->addType('id', 'integer');
		$this->addType('courseId', 'integer');
		$this->addType('maxPoints', 'integer');
		$this->addType('allowLate', 'integer');
		$this->addType('createdAt', 'integer');
	}

	public function isAllowLate(): bool {
		return $this->getAllowLate() === 1;
	}
}
