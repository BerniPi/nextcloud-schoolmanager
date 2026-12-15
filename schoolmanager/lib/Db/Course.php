<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method string getTeacherUid()
 * @method void setTeacherUid(string $teacherUid)
 * @method string getGroupId()
 * @method void setGroupId(string $groupId)
 * @method string getSubject()
 * @method void setSubject(string $subject)
 * @method string getSchoolYear()
 * @method void setSchoolYear(string $schoolYear)
 * @method float getWeightSchularbeiten()
 * @method void setWeightSchularbeiten(float $weight)
 * @method float getWeightTests()
 * @method void setWeightTests(float $weight)
 * @method float getWeightParticipation()
 * @method void setWeightParticipation(float $weight)
 * @method float getWeightObservations()
 * @method void setWeightObservations(float $weight)
 * @method float getWeightHomework()
 * @method void setWeightHomework(float $weight)
 * @method float getWeightMuendlichePruefungen()
 * @method void setWeightMuendlichePruefungen(float $weight)
 * @method string|null getAiPrompt()
 * @method void setAiPrompt(?string $aiPrompt)
 * @method string|null getGradeTypes()
 * @method void setGradeTypes(?string $gradeTypes)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 */
class Course extends Entity {
	/** Notenarten, die eine Lehrkraft je Kurs anhaken kann. */
	public const GRADE_TYPES = ['hausuebungen', 'mitarbeit', 'tests', 'schularbeiten', 'muendliche_pruefungen', 'ueberpruefungen'];

	protected string $teacherUid = '';
	protected string $groupId = '';
	protected string $subject = '';
	protected string $schoolYear = '';
	protected float $weightSchularbeiten = 40.0;
	protected float $weightTests = 20.0;
	protected float $weightParticipation = 25.0;
	protected float $weightObservations = 10.0;
	protected float $weightHomework = 5.0;
	protected float $weightMuendlichePruefungen = 10.0;
	protected ?string $aiPrompt = null;
	protected ?string $gradeTypes = null;
	protected int $createdAt = 0;

	public function __construct() {
		$this->addType('id', 'integer');
		$this->addType('weightSchularbeiten', 'float');
		$this->addType('weightTests', 'float');
		$this->addType('weightParticipation', 'float');
		$this->addType('weightObservations', 'float');
		$this->addType('weightHomework', 'float');
		$this->addType('weightMuendlichePruefungen', 'float');
		$this->addType('createdAt', 'integer');
	}

	/**
	 * @return list<string> angehakte Notenarten; ohne Auswahl (ältere Kurse) alle
	 */
	public function getGradeTypeList(): array {
		$raw = $this->getGradeTypes();
		if ($raw === null || $raw === '') {
			return self::GRADE_TYPES;
		}
		return array_values(array_intersect(self::GRADE_TYPES, explode(',', $raw)));
	}

	/**
	 * Prüft eine Auswahl aus der Anfrage.
	 *
	 * @return string|null Wert für setGradeTypes() oder null, wenn nichts Gültiges gewählt ist
	 */
	public static function normalizeGradeTypes(mixed $raw): ?string {
		if (!is_array($raw)) {
			return null;
		}
		$types = array_intersect(self::GRADE_TYPES, array_filter($raw, 'is_string'));
		return $types !== [] ? implode(',', $types) : null;
	}

	public function toArray(): array {
		return [
			'id' => $this->getId(),
			'teacherUid' => $this->getTeacherUid(),
			'groupId' => $this->getGroupId(),
			'subject' => $this->getSubject(),
			'schoolYear' => $this->getSchoolYear(),
			'weightSchularbeiten' => $this->getWeightSchularbeiten(),
			'weightTests' => $this->getWeightTests(),
			'weightParticipation' => $this->getWeightParticipation(),
			'weightObservations' => $this->getWeightObservations(),
			'weightHomework' => $this->getWeightHomework(),
			'weightMuendlichePruefungen' => $this->getWeightMuendlichePruefungen(),
			'aiPrompt' => $this->getAiPrompt(),
			'gradeTypes' => $this->getGradeTypeList(),
			'createdAt' => $this->getCreatedAt(),
		];
	}
}
