import type { AssessmentType, ParticipationValue } from '../types';

/**
 * Austrian grade labels (1-5), mirrored from GradingService::GRADE_LABELS.
 */
export const GRADE_LABELS: Record<number, string> = {
  1: 'Sehr gut',
  2: 'Gut',
  3: 'Befriedigend',
  4: 'Genügend',
  5: 'Nicht genügend',
};

export function gradeLabel(grade: number | null | undefined): string {
  if (grade === null || grade === undefined) return '–';
  return GRADE_LABELS[grade] ?? `Note ${grade}`;
}

export const ASSESSMENT_TYPE_LABELS: Record<AssessmentType, string> = {
  schularbeit: 'Schularbeit',
  test: 'Test',
  wiederholung: 'Wiederholung',
};

export function assessmentTypeLabel(type: AssessmentType | null | undefined): string {
  if (!type) return '–';
  return ASSESSMENT_TYPE_LABELS[type] ?? type;
}

export const PARTICIPATION_LABELS: Record<ParticipationValue, string> = {
  plus: '+',
  tilde: '~',
  minus: '−',
};

export const PARTICIPATION_BADGE_CLASS: Record<ParticipationValue, string> = {
  plus: 'sm-badge-submitted',
  tilde: 'sm-badge-open',
  minus: 'sm-badge-missing',
};

export function participationLabel(value: ParticipationValue | null | undefined): string {
  if (!value) return '–';
  return PARTICIPATION_LABELS[value] ?? value;
}

/**
 * Formats a number the Austrian way (comma decimal separator), with a
 * configurable maximum number of decimal digits. Returns '–' for null/NaN.
 */
export function formatNumber(value: number | null | undefined, maxDigits = 1): string {
  if (value === null || value === undefined || !Number.isFinite(value)) return '–';
  return new Intl.NumberFormat('de-AT', {
    minimumFractionDigits: 0,
    maximumFractionDigits: maxDigits,
  }).format(value);
}

/**
 * Formats "points / maxPoints" compactly, e.g. "12,5 / 20".
 */
export function formatPoints(points: number | null | undefined, maxPoints: number): string {
  if (points === null || points === undefined || !Number.isFinite(points)) return '–';
  const pointsText = formatNumber(points, 2);
  const maxText = formatNumber(maxPoints, 2);
  return `${pointsText} / ${maxText}`;
}

/**
 * Formats a YYYY-MM-DD date the Austrian way (14.12.2026).
 */
export function formatDateDe(isoDate: string | null | undefined): string {
  if (!isoDate || !/^\d{4}-\d{2}-\d{2}$/.test(isoDate)) return isoDate ?? '–';
  const [y, m, d] = isoDate.split('-');
  return `${d}.${m}.${y}`;
}

/**
 * Week label like "KW 50" with the ISO week year when it differs from today's.
 */
export function weekLabel(weekNumber: number, weekYear: number): string {
  return `KW ${weekNumber}/${weekYear}`;
}
