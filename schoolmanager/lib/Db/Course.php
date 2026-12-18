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
 * @method string|null getStudentVisibleParts()
 * @method void setStudentVisibleParts(?string $parts)
 * @method string getGradeMethod()
 * @method float getFiveBest()
 * @method void setFiveBest(float $value)
 * @method float getFiveFloorPercent()
 * @method void setFiveFloorPercent(float $value)
 * @method float getSixBelowPercent()
 * @method void setSixBelowPercent(float $value)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 * @method string|null getTalkRoomToken()
 * @method void setTalkRoomToken(?string $token)
 */
class Course extends Entity {
	/** Notenarten, die eine Lehrkraft je Kurs anhaken kann. */
	public const GRADE_TYPES = ['hausuebungen', 'mitarbeit', 'tests', 'schularbeiten', 'muendliche_pruefungen', 'ueberpruefungen'];

	/** Teilbereiche, die je Unterricht für Schüler im Tab „Noten“ freigegeben werden können. */
	public const STUDENT_VISIBLE_PARTS = ['arbeiten', 'hausuebungen', 'ueberpruefungen', 'mitarbeit', 'teilnoten', 'notenvorschlag', 'endnote'];
	public const DEFAULT_STUDENT_VISIBLE_PARTS = ['arbeiten', 'hausuebungen', 'endnote'];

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
	protected ?string $studentVisibleParts = null;
	/** Notenvorschlag: 'mean' (gewichtetes Mittel) oder 'median' (gewichteter Median über Kommanoten). */
	protected string $gradeMethod = self::GRADE_METHOD_MEAN;
	/** Kommanote des besten Fünfers (knapp unter der Grenze zur 4), 4,5–5,0. */
	protected float $fiveBest = 4.5;
	/** Unter diesem Prozentsatz gilt fix 5,0 (0 = Spanne reicht bis 0 Punkte). */
	protected float $fiveFloorPercent = 0.0;
	/** Mittel: Fünfer unter diesem Prozentsatz zählen als 6 (0 = aus). */
	protected float $sixBelowPercent = 0.0;
	protected int $createdAt = 0;
	protected ?string $talkRoomToken = null;

	public const GRADE_METHOD_MEAN = 'mean';
	public const GRADE_METHOD_MEDIAN = 'median';

	public function __construct() {
		$this->addType('id', 'integer');
		$this->addType('weightSchularbeiten', 'float');
		$this->addType('weightTests', 'float');
		$this->addType('weightParticipation', 'float');
		$this->addType('weightObservations', 'float');
		$this->addType('weightHomework', 'float');
		$this->addType('weightMuendlichePruefungen', 'float');
		$this->addType('fiveBest', 'float');
		$this->addType('fiveFloorPercent', 'float');
		$this->addType('sixBelowPercent', 'float');
		$this->addType('createdAt', 'integer');
	}

	public function setGradeMethod(string $method): void {
		$method = $method === self::GRADE_METHOD_MEDIAN ? self::GRADE_METHOD_MEDIAN : self::GRADE_METHOD_MEAN;
		// Force-Marking wie bei Assessment::setType(): der Default soll beim insert() mitgespeichert werden.
		$this->gradeMethod = $method;
		$this->markFieldUpdated('gradeMethod');
	}

	/**
	 * @return array{gradeMethod: string, fiveBest: float, fiveFloorPercent: float, sixBelowPercent: float}
	 */
	public function getGradeOptions(): array {
		return [
			'gradeMethod' => $this->getGradeMethod() === self::GRADE_METHOD_MEDIAN ? self::GRADE_METHOD_MEDIAN : self::GRADE_METHOD_MEAN,
			'fiveBest' => (float)$this->getFiveBest(),
			'fiveFloorPercent' => (float)$this->getFiveFloorPercent(),
			'sixBelowPercent' => (float)$this->getSixBelowPercent(),
		];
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

	/**
	 * @return list<string> für Schüler im Tab „Noten“ freigegebene Bereiche
	 */
	public function getStudentVisiblePartList(): array {
		$raw = $this->getStudentVisibleParts();
		if ($raw === null) {
			return self::DEFAULT_STUDENT_VISIBLE_PARTS;
		}
		if ($raw === '') {
			return [];
		}
		return array_values(array_intersect(self::STUDENT_VISIBLE_PARTS, explode(',', $raw)));
	}

	/**
	 * Prüft die Sichtbarkeits-Auswahl aus der Anfrage; leeres Array ('') ist erlaubt.
	 */
	public static function normalizeStudentVisibleParts(mixed $raw): ?string {
		if (!is_array($raw)) {
			return null;
		}
		$parts = array_values(array_intersect(self::STUDENT_VISIBLE_PARTS, array_filter($raw, 'is_string')));
		return implode(',', $parts);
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
			'studentVisibleParts' => $this->getStudentVisiblePartList(),
			...$this->getGradeOptions(),
			'createdAt' => $this->getCreatedAt(),
			'talkRoomToken' => $this->getTalkRoomToken(),
		];
	}
}
