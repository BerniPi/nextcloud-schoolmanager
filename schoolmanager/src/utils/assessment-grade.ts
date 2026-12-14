import type { GradeScaleThreshold } from '../types';

/**
 * Client-side mirror of PHP GradingService::calculateGradeFromPoints for instant
 * grade previews while typing. The server recomputes the authoritative grade on
 * save; both implementations are pinned to the same test vectors.
 *
 * Austrian scale: grade = first threshold whose minPercent is met (only float
 * noise tolerated, never round real values up).
 */
export const DEFAULT_AUSTRIAN_SCALE: GradeScaleThreshold[] = [
  { grade: 1, minPercent: 88 },
  { grade: 2, minPercent: 75 },
  { grade: 3, minPercent: 60 },
  { grade: 4, minPercent: 50 },
  { grade: 5, minPercent: 0 },
];

const EPS = 1e-9;

export function gradeFromPoints(
  points: number | null | undefined,
  maxPoints: number,
  scale: GradeScaleThreshold[] = DEFAULT_AUSTRIAN_SCALE,
): number | null {
  if (points === null || points === undefined || !Number.isFinite(points) || maxPoints <= 0) {
    return null;
  }

  const percent = (points / maxPoints) * 100;
  const sorted = [...scale].sort((a, b) => b.minPercent - a.minPercent);

  for (const threshold of sorted) {
    if (percent + EPS >= threshold.minPercent) {
      return threshold.grade;
    }
  }

  return 5;
}

/**
 * Validates custom grading scale thresholds (grades 1-4 must be strictly
 * descending and positive). Returns a German error message or null if valid.
 */
export function validateScaleThresholds(
  thresholds: Array<{ grade: number; minPercent: number | null }>,
): string | null {
  const values: Array<{ grade: number; minPercent: number }> = [];
  for (const entry of thresholds) {
    if (entry.minPercent === null || !Number.isFinite(entry.minPercent)) {
      return 'Bitte für jede Note (1–4) eine Prozentgrenze angeben.';
    }
    if (entry.grade >= 1 && entry.grade <= 4) {
      values.push({ grade: entry.grade, minPercent: entry.minPercent });
    }
  }

  if (values.length !== 4) {
    return 'Bitte alle vier Prozentgrenzen (Note 1 bis Note 4) angeben.';
  }

  values.sort((a, b) => a.grade - b.grade);
  const [g1, g2, g3, g4] = values;
  if (!(g1.minPercent > g2.minPercent && g2.minPercent > g3.minPercent && g3.minPercent > g4.minPercent)) {
    return 'Die Prozentgrenzen müssen streng absteigend sein (Note 1 > Note 2 > Note 3 > Note 4).';
  }
  if (g4.minPercent <= 0 || g1.minPercent > 100) {
    return 'Die Prozentgrenzen müssen zwischen 0 und 100 liegen.';
  }

  return null;
}
