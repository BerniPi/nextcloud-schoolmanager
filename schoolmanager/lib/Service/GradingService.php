<?php

declare(strict_types=1);

namespace OCA\SchoolManager\Service;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Pure grading logic, ported from Notenmanager's `services/grading.ts` and
 * `services/earlywarning.ts`. Austrian grading scale 88/75/60/50 % by default;
 * grade = first threshold whose minPercent is met (only float noise tolerated,
 * never round real values up).
 *
 * Scale entries may additionally carry `minPoints`. Such a point scale is graded by
 * points only; its `minPercent` is derived from the maximum points for display.
 */
class GradingService {
	private const EPS = 1e-9;

	public const GRADE_LABELS = [
		1 => 'Sehr gut',
		2 => 'Gut',
		3 => 'Befriedigend',
		4 => 'Genügend',
		5 => 'Nicht genügend',
	];

	/**
	 * @var array<int, array{grade: int, minPercent: float}>
	 */
	public const DEFAULT_AUSTRIAN_SCALE = [
		['grade' => 1, 'minPercent' => 88],
		['grade' => 2, 'minPercent' => 75],
		['grade' => 3, 'minPercent' => 60],
		['grade' => 4, 'minPercent' => 50],
		['grade' => 5, 'minPercent' => 0],
	];

	/**
	 * Built-in grading scale templates (Notenmanager DEFAULT_TEMPLATES).
	 *
	 * @return array<int, array{id: string, name: string, description: string, scale: array<int, array{grade: int, minPercent: float}>, isDefault: bool}>
	 */
	public function getBuiltinTemplates(): array {
		return [
			[
				'id' => 'austrian-standard',
				'name' => 'Österreich Standard (88 / 75 / 60 / 50 %)',
				'description' => 'Bewährter Notenschlüssel (z.B. Vereinbarung der Fachgruppe gem. LBVO § 14)',
				'scale' => self::DEFAULT_AUSTRIAN_SCALE,
				'isDefault' => true,
			],
			[
				'id' => 'strict',
				'name' => 'Strenger Notenschlüssel (90 / 80 / 65 / 50 %)',
				'description' => 'Höhere Hürde für Sehr gut und Gut bei anspruchsvollen Schularbeiten',
				'scale' => [
					['grade' => 1, 'minPercent' => 90],
					['grade' => 2, 'minPercent' => 80],
					['grade' => 3, 'minPercent' => 65],
					['grade' => 4, 'minPercent' => 50],
					['grade' => 5, 'minPercent' => 0],
				],
				'isDefault' => false,
			],
			[
				'id' => 'lenient',
				'name' => 'Milder / Fördernder Notenschlüssel (85 / 70 / 55 / 45 %)',
				'description' => 'Niedrigere Hürden, z.B. für Wiederholungsprüfungen oder Einstiegsklassen',
				'scale' => [
					['grade' => 1, 'minPercent' => 85],
					['grade' => 2, 'minPercent' => 70],
					['grade' => 3, 'minPercent' => 55],
					['grade' => 4, 'minPercent' => 45],
					['grade' => 5, 'minPercent' => 0],
				],
				'isDefault' => false,
			],
			[
				'id' => 'linear-four-step',
				'name' => 'Gleichmäßig linear (87.5 / 75 / 62.5 / 50 %)',
				'description' => 'Exakt 12,5% Bandbreite für jede positive Note zwischen 50% und 100%',
				'scale' => [
					['grade' => 1, 'minPercent' => 87.5],
					['grade' => 2, 'minPercent' => 75],
					['grade' => 3, 'minPercent' => 62.5],
					['grade' => 4, 'minPercent' => 50],
					['grade' => 5, 'minPercent' => 0],
				],
				'isDefault' => false,
			],
		];
	}

	/**
	 * Grade (1-5) from achieved points and max points on a threshold scale.
	 *
	 * @param array<int, array{grade: int, minPercent: float}> $scale
	 */
	public function calculateGradeFromPoints(?float $points, float $maxPoints, array $scale = self::DEFAULT_AUSTRIAN_SCALE): ?int {
		if ($points === null || !is_finite($points) || $maxPoints <= 0) {
			return null;
		}

		if (self::isPointScale($scale)) {
			$sorted = $scale;
			usort($sorted, static fn(array $a, array $b): int => $a['grade'] <=> $b['grade']);
			foreach ($sorted as $threshold) {
				if ($points + self::EPS >= (float)$threshold['minPoints']) {
					return (int)$threshold['grade'];
				}
			}
			return 5;
		}

		$percent = ($points / $maxPoints) * 100;
		$sorted = $scale;
		usort($sorted, static fn(array $a, array $b): int => $b['minPercent'] <=> $a['minPercent']);

		foreach ($sorted as $threshold) {
			if ($percent + self::EPS >= (float)$threshold['minPercent']) {
				return (int)$threshold['grade'];
			}
		}

		return 5;
	}

	/**
	 * @param array<int, array<string, mixed>> $scale
	 */
	public static function isPointScale(array $scale): bool {
		if ($scale === []) {
			return false;
		}
		foreach ($scale as $entry) {
			if (!isset($entry['minPoints'])) {
				return false;
			}
		}
		return true;
	}

	/**
	 * @param array<int, array<string, mixed>> $a
	 * @param array<int, array<string, mixed>> $b
	 */
	public static function scalesEqual(array $a, array $b): bool {
		$key = static function (array $scale): array {
			$field = self::isPointScale($scale) ? 'minPoints' : 'minPercent';
			$values = [$field];
			usort($scale, static fn(array $x, array $y): int => $x['grade'] <=> $y['grade']);
			foreach ($scale as $entry) {
				$values[] = round((float)$entry[$field], 4);
			}
			return $values;
		};
		return $key($a) === $key($b);
	}

	public function percentToGrade(float $percent): int {
		return $this->calculateGradeFromPoints($percent, 100) ?? 5;
	}

	/**
	 * Validates grading scale thresholds; returns normalized 5-step scale if valid.
	 * Entries with `minPoints` form a point scale, which requires the maximum points.
	 *
	 * @param mixed $scale
	 * @return array{valid: bool, error?: string, normalizedScale?: array<int, array{grade: int, minPercent: float}>}
	 */
	public function validateScale(mixed $scale, ?float $maxPoints = null): array {
		if (!is_array($scale)) {
			return ['valid' => false, 'error' => 'Ungültiges Notenstufen-Format.'];
		}
		foreach ($scale as $entry) {
			if (is_array($entry) && isset($entry['minPoints'])) {
				return $this->validatePointScale($scale, $maxPoints);
			}
		}

		$byGrade = [];
		foreach ($scale as $entry) {
			if (!is_array($entry) || !isset($entry['grade'], $entry['minPercent'])) {
				continue;
			}
			$grade = (int)$entry['grade'];
			if ($grade >= 1 && $grade <= 4) {
				$byGrade[$grade] = (float)$entry['minPercent'];
			}
		}

		$p1 = $byGrade[1] ?? 0.0;
		$p2 = $byGrade[2] ?? 0.0;
		$p3 = $byGrade[3] ?? 0.0;
		$p4 = $byGrade[4] ?? 0.0;

		if (!($p1 > $p2 && $p2 > $p3 && $p3 > $p4 && $p4 > 0 && $p1 <= 100)) {
			return [
				'valid' => false,
				'error' => 'Die Prozentgrenzen müssen streng absteigend und sinnvoll sein (100% ≥ Note 1 > Note 2 > Note 3 > Note 4 > 0%).',
			];
		}

		return [
			'valid' => true,
			'normalizedScale' => [
				['grade' => 1, 'minPercent' => $p1],
				['grade' => 2, 'minPercent' => $p2],
				['grade' => 3, 'minPercent' => $p3],
				['grade' => 4, 'minPercent' => $p4],
				['grade' => 5, 'minPercent' => 0],
			],
		];
	}

	/**
	 * @param array<int, mixed> $scale
	 * @return array{valid: bool, error?: string, normalizedScale?: array<int, array{grade: int, minPercent: float, minPoints: float}>}
	 */
	private function validatePointScale(array $scale, ?float $maxPoints): array {
		if ($maxPoints === null || !is_finite($maxPoints) || $maxPoints <= 0) {
			return ['valid' => false, 'error' => 'Für Punktegrenzen müssen die Maximalpunkte angegeben sein.'];
		}

		$byGrade = [];
		foreach ($scale as $entry) {
			$grade = is_array($entry) ? (int)($entry['grade'] ?? 0) : 0;
			if ($grade >= 1 && $grade <= 4 && is_numeric($entry['minPoints'] ?? null)) {
				$byGrade[$grade] = round((float)$entry['minPoints'], 2);
			}
		}
		if (count($byGrade) !== 4) {
			return ['valid' => false, 'error' => 'Bitte alle vier Punktegrenzen (Note 1 bis Note 4) angeben.'];
		}
		if (!($byGrade[1] > $byGrade[2] && $byGrade[2] > $byGrade[3] && $byGrade[3] > $byGrade[4] && $byGrade[4] > 0)) {
			return [
				'valid' => false,
				'error' => 'Die Punktegrenzen müssen streng absteigend und größer als 0 sein (Note 1 > Note 2 > Note 3 > Note 4).',
			];
		}
		if ($byGrade[1] > $maxPoints + self::EPS) {
			return ['valid' => false, 'error' => 'Die Punktegrenze für Note 1 liegt über den Maximalpunkten.'];
		}

		$normalized = [];
		for ($grade = 1; $grade <= 4; $grade++) {
			$normalized[] = [
				'grade' => $grade,
				'minPercent' => round($byGrade[$grade] / $maxPoints * 100, 4),
				'minPoints' => $byGrade[$grade],
			];
		}
		$normalized[] = ['grade' => 5, 'minPercent' => 0, 'minPoints' => 0];

		return ['valid' => true, 'normalizedScale' => $normalized];
	}

	/**
	 * Point thresholds + interval descriptions per grade (1-5) for given max points.
	 *
	 * @param array<int, array{grade: int, minPercent: float}> $scale
	 * @return array<int, array{grade: int, label: string, minPercent: float, minPoints: float, description: string}>
	 */
	public function getGradeIntervals(float $maxPoints, array $scale = self::DEFAULT_AUSTRIAN_SCALE, float $step = 0.5): array {
		$sorted = $scale;
		usort($sorted, static fn(array $a, array $b): int => $a['grade'] <=> $b['grade']);

		$intervals = [];
		foreach ($sorted as $threshold) {
			$minPercent = (float)$threshold['minPercent'];
			// Round up to the next step so the displayed minimum points always reach the grade.
			// Point scales carry their exact thresholds.
			$minPoints = isset($threshold['minPoints'])
				? (float)$threshold['minPoints']
				: ($minPercent <= 0
					? 0.0
					: (float)(ceil(($maxPoints * $minPercent) / 100 / $step - self::EPS) * $step));
			$grade = (int)$threshold['grade'];
			$intervals[] = [
				'grade' => $grade,
				'label' => self::GRADE_LABELS[$grade] ?? ('Note ' . $grade),
				'minPercent' => $minPercent,
				'minPoints' => round($minPoints, 2),
				'description' => '',
			];
		}

		foreach ($intervals as $i => $item) {
			if ($item['grade'] === 5) {
				// Grade 5 starts below the grade-4 cutoff: its points and percent.
				$grade4 = null;
				foreach ($intervals as $candidate) {
					if ($candidate['grade'] === 4) {
						$grade4 = $candidate;
						break;
					}
				}
				$intervals[$i]['description'] = $grade4 !== null
					? sprintf(
						'< %s Pkt. (< %s%%)',
						$this->formatPoints((float)$grade4['minPoints']),
						$this->formatPoints((float)$grade4['minPercent']),
					)
					: '< 50 %';
			} else {
				$intervals[$i]['description'] = sprintf(
					'ab %s Pkt. (≥ %s%%)',
					$this->formatPoints((float)$item['minPoints']),
					$this->formatPoints((float)$item['minPercent']),
				);
			}
		}

		return $intervals;
	}

	/**
	 * Participation score on a 1.0 - 5.0 scale (3.0 neutral).
	 *
	 * @param array{plus: int, tilde: int, minus: int} $p
	 */
	public function calculateParticipationScore(array $p): ?float {
		$total = $p['plus'] + $p['tilde'] + $p['minus'];
		if ($total === 0) {
			return null;
		}

		$net = $p['plus'] - $p['minus'];
		$ratio = $net / $total;
		$score = 3.0 - $ratio * 2.0;
		$score = max(1.0, min(5.0, $score));
		return round($score, 2);
	}

	/**
	 * Observation score (1-5) from sum of points / sum of max points on the default scale.
	 *
	 * @param array<int, array{points: float, maxPoints: float}> $observations
	 */
	public function calculateObservationsScore(array $observations): ?int {
		if ($observations === []) {
			return null;
		}

		$totalPoints = 0.0;
		$totalMax = 0.0;
		foreach ($observations as $obs) {
			$totalPoints += (float)$obs['points'];
			$totalMax += (float)$obs['maxPoints'];
		}

		if ($totalMax <= 0) {
			return null;
		}
		return $this->percentToGrade(($totalPoints / $totalMax) * 100);
	}

	/**
	 * Homework score adaptation for SchoolManager: HÜ rounds are graded 0-maxPoints
	 * (completeness), so use the mean of the graded ratios (grade / maxPoints) and
	 * convert via the standard scale. Notenmanager used done/partial/forgotten
	 * statuses (100 % / 50 % / 0 %) instead.
	 *
	 * @param float[] $ratios each value between 0 and 1
	 */
	public function calculateHomeworkScoreFromRatios(array $ratios): ?int {
		$valid = array_values(array_filter($ratios, static fn(float $r): bool => is_finite($r) && $r >= 0 && $r <= 1));
		if ($valid === []) {
			return null;
		}
		$percent = (array_sum($valid) / count($valid)) * 100;
		return $this->percentToGrade($percent);
	}

	/**
	 * Weighted grade suggestion (1-5) with component breakdown.
	 * Only parts with data and weight > 0 count; empty weights drop out.
	 *
	 * @param array{schularbeitGrades: int[], testGrades: int[], oralGrades: int[], customGrades: array<string, int[]>, participation: array{plus: int, tilde: int, minus: int}, observations: array<int, array{points: float, maxPoints: float}>, homeworkRatios: float[]} $performance
	 * @param array{weightSchularbeiten: float, weightTests: float, weightMuendlichePruefungen: float, weightParticipation: float, weightObservations: float, weightHomework: float, customWeights: array<string, float>} $weights
	 * @return array{schularbeitenAverage: float|null, testsAverage: float|null, muendlichePruefungenAverage: float|null, customAverages: array<string, float|null>, participationScore: float|null, observationsScore: int|null, homeworkScore: int|null, rawAverage: float|null, calculatedAverage: float|null, suggestedGrade: int|null, activeWeight: float, weightsUsed: array<string, float>}
	 */
	public function calculateGradeSuggestion(array $performance, array $weights): array {
		$schularbeitGrades = $performance['schularbeitGrades'];
		$testGrades = $performance['testGrades'];
		$oralGrades = $performance['oralGrades'];

		$saAvg = $schularbeitGrades !== [] ? array_sum($schularbeitGrades) / count($schularbeitGrades) : null;
		$testAvg = $testGrades !== [] ? array_sum($testGrades) / count($testGrades) : null;
		$oralAvg = $oralGrades !== [] ? array_sum($oralGrades) / count($oralGrades) : null;
		$partScore = $this->calculateParticipationScore($performance['participation']);
		$obsScore = $this->calculateObservationsScore($performance['observations']);
		$hwScore = $this->calculateHomeworkScoreFromRatios($performance['homeworkRatios']);

		$weightedSum = 0.0;
		$activeWeight = 0.0;

		$parts = [
			'schularbeiten' => [$saAvg, (float)$weights['weightSchularbeiten']],
			'tests' => [$testAvg, (float)$weights['weightTests']],
			'muendlichePruefungen' => [$oralAvg, (float)$weights['weightMuendlichePruefungen']],
			'participation' => [$partScore, (float)$weights['weightParticipation']],
			'observations' => [$obsScore !== null ? (float)$obsScore : null, (float)$weights['weightObservations']],
			'homework' => [$hwScore !== null ? (float)$hwScore : null, (float)$weights['weightHomework']],
		];

		// Eigene Notenarten des Kurses (Lehrkraft-Vorlagen): je Art ein eigener Teil.
		$customAverages = [];
		foreach ($performance['customGrades'] as $customKey => $customGrades) {
			$customAvg = $customGrades !== [] ? array_sum($customGrades) / count($customGrades) : null;
			$customAverages[$customKey] = $customAvg !== null ? round($customAvg, 2) : null;
			$parts['custom:' . $customKey] = [$customAvg, (float)($weights['customWeights'][$customKey] ?? 0)];
		}

		foreach ($parts as [$value, $weight]) {
			if ($value !== null && $weight > 0) {
				$weightedSum += $value * $weight;
				$activeWeight += $weight;
			}
		}

		$weightsUsed = [];
		foreach ($parts as $partKey => [$value, $weight]) {
			$weightsUsed[$partKey] = $weight;
		}

		if ($activeWeight === 0.0) {
			return [
				'schularbeitenAverage' => $saAvg !== null ? round($saAvg, 2) : null,
				'testsAverage' => $testAvg !== null ? round($testAvg, 2) : null,
				'muendlichePruefungenAverage' => $oralAvg !== null ? round($oralAvg, 2) : null,
				'customAverages' => $customAverages,
				'participationScore' => $partScore,
				'observationsScore' => $obsScore,
				'homeworkScore' => $hwScore,
				'rawAverage' => null,
				'calculatedAverage' => null,
				'suggestedGrade' => null,
				'activeWeight' => 0.0,
				'weightsUsed' => $weightsUsed,
			];
		}

		$rawAverage = $weightedSum / $activeWeight;
		// Single rounding for the suggestion: round(raw), never double-round via 4.5.
		$suggestedGrade = (int)max(1, min(5, round($rawAverage)));

		return [
			'schularbeitenAverage' => $saAvg !== null ? round($saAvg, 2) : null,
			'testsAverage' => $testAvg !== null ? round($testAvg, 2) : null,
			'muendlichePruefungenAverage' => $oralAvg !== null ? round($oralAvg, 2) : null,
			'customAverages' => $customAverages,
			'participationScore' => $partScore,
			'observationsScore' => $obsScore,
			'homeworkScore' => $hwScore,
			'rawAverage' => $rawAverage,
			'calculatedAverage' => round($rawAverage, 2),
			'suggestedGrade' => $suggestedGrade,
			'activeWeight' => $activeWeight,
			'weightsUsed' => $weightsUsed,
		];
	}

	/**
	 * Frühwarnung gem. § 19 Abs 4 SchUG suggestion. Warn if any applies:
	 * unrounded average >= threshold, a Schularbeit with 5, >= 2 tests with 5,
	 * Mitarbeit >= 3 minus and more minus than plus, >= 3 missing HÜ (ratios 0).
	 *
	 * @param array<string, mixed> $breakdown result of calculateGradeSuggestion()
	 * @param array{schularbeitGrades: int[], testGrades: int[], participation: array{plus: int, tilde: int, minus: int}, observations: array<int, array{points: float, maxPoints: float}>, homeworkRatios: float[]} $performance
	 * @param array{currentDate: string, firstSemesterEnd: string, threshold?: float} $context
	 * @return array{shouldWarn: bool, reasons: string[], suggestedSemester: int}
	 */
	public function checkEarlyWarningSuggestion(array $breakdown, array $performance, array $context): array {
		$threshold = (float)($context['threshold'] ?? 4.5);
		$reasons = [];

		$semester = $context['currentDate'] <= $context['firstSemesterEnd'] ? 1 : 2;

		$avg = $breakdown['rawAverage'] ?? $breakdown['calculatedAverage'];
		if ($avg !== null && (float)$avg >= $threshold) {
			$displayAvg = $breakdown['calculatedAverage'] !== null
				? number_format((float)$breakdown['calculatedAverage'], 2, ',', '')
				: number_format((float)$avg, 2, ',', '');
			$thresholdDisplay = number_format($threshold, 2, ',', '');
			$reasons[] = "Gesamtrechnerischer Notendurchschnitt liegt bei {$displayAvg} (Schwelle: {$thresholdDisplay})";
		}

		$negativeSchularbeiten = count(array_filter($performance['schularbeitGrades'], static fn(int $g): bool => $g === 5));
		if ($negativeSchularbeiten > 0) {
			$reasons[] = $negativeSchularbeiten . ' Schularbeit(en) mit „Nicht genügend“ bewertet';
		}

		$negativeTests = count(array_filter($performance['testGrades'], static fn(int $g): bool => $g === 5));
		if ($negativeTests >= 2) {
			$reasons[] = $negativeTests . ' Tests mit „Nicht genügend“ bewertet';
		}

		$p = $performance['participation'];
		if ($p['minus'] >= 3 && $p['minus'] > $p['plus']) {
			$reasons[] = "Mitarbeit stark negativ ({$p['minus']}x Minus vs. {$p['plus']}x Plus)";
		}

		// SchoolManager adaptation: HÜ "forgotten" = graded with 0 points in a round.
		$forgottenHomework = count(array_filter($performance['homeworkRatios'], static fn(float $r): bool => $r <= 0.0));
		if ($forgottenHomework >= 3) {
			$reasons[] = $forgottenHomework . ' Hausübungen nicht abgegeben';
		}

		return [
			'shouldWarn' => $reasons !== [],
			'reasons' => $reasons,
			'suggestedSemester' => $semester,
		];
	}

	/**
	 * End of the first semester derived from a course school year like "2026/27"
	 * (Notenmanager fallback: Feb 5 of the following year). Falls back to a
	 * month-based rule if the school year cannot be parsed.
	 */
	public function firstSemesterEndForSchoolYear(string $schoolYear): string {
		$tz = new DateTimeZone('Europe/Vienna');
		$now = new DateTimeImmutable('now', $tz);

		if (preg_match('/^\s*(\d{4})\s*\/\s*(\d{2}|\d{4})\s*$/', $schoolYear, $m) === 1) {
			$startYear = (int)$m[1];
			if ($startYear >= 2000 && $startYear <= 2100) {
				return sprintf('%d-02-05', $startYear + 1);
			}
		}

		// Fallback: school year starts in autumn; before August the current
		// school year's first semester already ended in February.
		$month = (int)$now->format('n');
		$year = (int)$now->format('Y');
		$semesterEndYear = $month >= 8 ? $year + 1 : $year;
		return sprintf('%d-02-05', $semesterEndYear);
	}

	private function formatPoints(float $value): string {
		if (abs($value - round($value)) < self::EPS) {
			return (string)(int)round($value);
		}
		return number_format($value, 1, '.', '');
	}
}
