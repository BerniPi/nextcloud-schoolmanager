import { describe, expect, it } from 'vitest';
import {
  assessmentBadgeClass,
  assessmentTypeLabel,
  formatDateDe,
  formatNumber,
  formatPoints,
  gradeLabel,
  participationLabel,
  weekLabel,
} from './grades';

describe('grade labels', () => {
  it('maps Austrian grades 1-5 to their labels', () => {
    expect(gradeLabel(1)).toBe('Sehr gut');
    expect(gradeLabel(2)).toBe('Gut');
    expect(gradeLabel(3)).toBe('Befriedigend');
    expect(gradeLabel(4)).toBe('Genügend');
    expect(gradeLabel(5)).toBe('Nicht genügend');
  });

  it('handles missing and unknown grades', () => {
    expect(gradeLabel(null)).toBe('–');
    expect(gradeLabel(undefined)).toBe('–');
    expect(gradeLabel(7)).toBe('Note 7');
  });

  it('maps assessment types to German labels', () => {
    expect(assessmentTypeLabel('schularbeit')).toBe('Schularbeit');
    expect(assessmentTypeLabel('test')).toBe('Test');
    expect(assessmentTypeLabel('wiederholung')).toBe('Wiederholung');
    expect(assessmentTypeLabel('muendlich')).toBe('Mündliche Prüfung');
    expect(assessmentTypeLabel(null)).toBe('–');
    // Eigene Notenarten tragen ihr Label aus dem Kurs-Snapshot (typeLabel);
    // die Label-Fallback-Kette zeigt sonst den rohen Key.
    expect(assessmentTypeLabel('ct-abc123')).toBe('ct-abc123');
    expect(assessmentBadgeClass('schularbeit')).toBe('sm-badge-graded');
    expect(assessmentBadgeClass('muendlich')).toBe('sm-badge-open');
    expect(assessmentBadgeClass('ct-abc123')).toBe('sm-badge-open');
    expect(assessmentBadgeClass(null)).toBe('sm-badge-open');
  });

  it('maps participation values to symbols', () => {
    expect(participationLabel('plus')).toBe('+');
    expect(participationLabel('tilde')).toBe('~');
    expect(participationLabel('minus')).toBe('−');
    expect(participationLabel(null)).toBe('–');
  });
});

describe('number formatting', () => {
  it('formats with Austrian comma decimals', () => {
    expect(formatNumber(12.5)).toBe('12,5');
    expect(formatNumber(88)).toBe('88');
    expect(formatNumber(3.14159, 2)).toBe('3,14');
    expect(formatNumber(3.14159, 0)).toBe('3');
  });

  it('returns dash for missing values', () => {
    expect(formatNumber(null)).toBe('–');
    expect(formatNumber(undefined)).toBe('–');
    expect(formatNumber(Number.NaN)).toBe('–');
    expect(formatNumber(Number.POSITIVE_INFINITY)).toBe('–');
  });

  it('formats points over max points', () => {
    expect(formatPoints(12.5, 20)).toBe('12,5 / 20');
    expect(formatPoints(2, 2)).toBe('2 / 2');
    expect(formatPoints(null, 20)).toBe('–');
  });
});

describe('date formatting', () => {
  it('formats ISO dates as DD.MM.YYYY', () => {
    expect(formatDateDe('2026-12-14')).toBe('14.12.2026');
    expect(formatDateDe('2026-01-05')).toBe('05.01.2026');
  });

  it('passes through invalid or missing dates', () => {
    expect(formatDateDe(null)).toBe('–');
    expect(formatDateDe('nicht-ein-datum')).toBe('nicht-ein-datum');
  });

  it('builds week labels', () => {
    expect(weekLabel(50, 2026)).toBe('KW 50/2026');
  });
});
