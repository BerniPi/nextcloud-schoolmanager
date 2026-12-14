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

/** True if the scale is defined by points instead of percent. */
export function isPointScale(scale: GradeScaleThreshold[]): boolean {
  return scale.length > 0 && scale.every((entry) => entry.minPoints !== undefined && entry.minPoints !== null);
}

/** Same kind of scale (points/percent) with identical thresholds. */
export function scalesEqual(a: GradeScaleThreshold[], b: GradeScaleThreshold[]): boolean {
  const points = isPointScale(a);
  if (a.length !== b.length || points !== isPointScale(b)) return false;
  const value = (entry: GradeScaleThreshold) => (points ? (entry.minPoints ?? 0) : entry.minPercent);
  const sortedA = [...a].sort((x, y) => x.grade - y.grade);
  const sortedB = [...b].sort((x, y) => x.grade - y.grade);
  return sortedA.every(
    (entry, i) => entry.grade === sortedB[i].grade && Math.abs(value(entry) - value(sortedB[i])) < 1e-4,
  );
}

/**
 * Parses a threshold input. Vue yields a number for `type="number"` inputs once
 * edited and a string before, so both must be accepted.
 */
export function parseThreshold(raw: string | number | null | undefined): number | null {
  const normalized = String(raw ?? '').replace(',', '.').trim();
  if (normalized === '') return null;
  const value = Number(normalized);
  return Number.isFinite(value) ? value : null;
}

/** Smallest half point that reaches the percentage (mirrors PHP getGradeIntervals). */
export function percentToPoints(percent: number, maxPoints: number): number {
  return Math.ceil((maxPoints * percent) / 100 / 0.5 - EPS) * 0.5;
}

export function pointsToPercent(points: number, maxPoints: number): number {
  return Math.round((points / maxPoints) * 1000) / 10;
}

export function gradeFromPoints(
  points: number | null | undefined,
  maxPoints: number,
  scale: GradeScaleThreshold[] = DEFAULT_AUSTRIAN_SCALE,
): number | null {
  if (points === null || points === undefined || !Number.isFinite(points) || maxPoints <= 0) {
    return null;
  }

  if (isPointScale(scale)) {
    const byGrade = [...scale].sort((a, b) => a.grade - b.grade);
    return byGrade.find((entry) => points + EPS >= (entry.minPoints ?? 0))?.grade ?? 5;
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

/**
 * Validates custom point thresholds for grades 1-4. Returns a German error
 * message or null if valid.
 */
export function validatePointThresholds(points: Array<number | null>, maxPoints: number): string | null {
  if (points.length !== 4 || points.some((p) => p === null || !Number.isFinite(p))) {
    return 'Bitte für jede Note (1–4) eine Punktegrenze angeben.';
  }
  const [g1, g2, g3, g4] = points as number[];
  if (!(g1 > g2 && g2 > g3 && g3 > g4 && g4 > 0)) {
    return 'Die Punktegrenzen müssen streng absteigend und größer als 0 sein (Note 1 > Note 2 > Note 3 > Note 4).';
  }
  if (g1 > maxPoints) {
    return 'Die Punktegrenze für Note 1 liegt über den Maximalpunkten.';
  }
  return null;
}
