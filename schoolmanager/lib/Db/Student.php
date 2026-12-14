<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method string getClassName()
 * @method void setClassName(string $className)
 * @method string getFirstName()
 * @method void setFirstName(string $firstName)
 * @method string getLastName()
 * @method void setLastName(string $lastName)
 * @method string getEmail()
 * @method void setEmail(string $email)
 * @method string|null getSchkz()
 * @method void setSchkz(?string $schkz)
 * @method string|null getNcUid()
 * @method void setNcUid(?string $ncUid)
 * @method int getIsActive()
 * @method void setIsActive(int $isActive)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 */
class Student extends Entity {
	protected string $className = '';
	protected string $firstName = '';
	protected string $lastName = '';
	protected string $email = '';
	protected ?string $schkz = null;
	protected ?string $ncUid = null;
	protected int $isActive = 1;
	protected int $createdAt = 0;

	public function __construct() {
		$this->addType('id', 'integer');
		$this->addType('isActive', 'integer');
		$this->addType('createdAt', 'integer');
	}

	public function getDisplayName(): string {
		return trim($this->lastName . ' ' . $this->firstName);
	}

	public function getStudentKey(): string {
		return 's:' . $this->getId();
	}

	public function toArray(): array {
		return [
			'id' => $this->getId(),
			'studentKey' => $this->getStudentKey(),
			'className' => $this->getClassName(),
			'firstName' => $this->getFirstName(),
			'lastName' => $this->getLastName(),
			'displayName' => $this->getDisplayName(),
			'email' => $this->getEmail(),
			'schkz' => $this->getSchkz(),
			'ncUid' => $this->getNcUid(),
			'linked' => $this->getNcUid() !== null && $this->getNcUid() !== '',
			'isActive' => $this->getIsActive() === 1,
		];
	}
}
