import { describe, expect, it } from 'vitest';
import {
  DEFAULT_AUSTRIAN_SCALE,
  gradeFromPoints,
  parseThreshold,
  percentToPoints,
  scalesEqual,
  validatePointThresholds,
  validateScaleThresholds,
} from './assessment-grade';

describe('gradeFromPoints (Austrian scale 88/75/60/50 %)', () => {
  it('maps percentages to grades 1-5 (same vectors as Notenmanager grading.test.ts)', () => {
    expect(gradeFromPoints(100, 100)).toBe(1);
    expect(gradeFromPoints(88, 100)).toBe(1);
    expect(gradeFromPoints(87.9, 100)).toBe(2);
    expect(gradeFromPoints(75, 100)).toBe(2);
    expect(gradeFromPoints(74.9, 100)).toBe(3);
    expect(gradeFromPoints(60, 100)).toBe(3);
    expect(gradeFromPoints(59.9, 100)).toBe(4);
    expect(gradeFromPoints(50, 100)).toBe(4);
    expect(gradeFromPoints(49.9, 100)).toBe(5);
    expect(gradeFromPoints(0, 100)).toBe(5);
  });

  it('returns null for missing or invalid input', () => {
    expect(gradeFromPoints(null, 100)).toBeNull();
    expect(gradeFromPoints(undefined, 100)).toBeNull();
    expect(gradeFromPoints(10, 0)).toBeNull();
    expect(gradeFromPoints(Number.NaN, 100)).toBeNull();
  });

  it('works with non-100 maximum points', () => {
    // 17.6/20 = 88% → Note 1; 17.58/20 = 87.9% → Note 2
    expect(gradeFromPoints(17.6, 20)).toBe(1);
    expect(gradeFromPoints(17.58, 20)).toBe(2);
    // 10/20 = 50% → Note 4
    expect(gradeFromPoints(10, 20)).toBe(4);
    // 9.98/20 = 49.9% → Note 5
    expect(gradeFromPoints(9.98, 20)).toBe(5);
  });

  it('supports custom scales', () => {
    const strict: Array<{ grade: number; minPercent: number }> = [
      { grade: 1, minPercent: 90 },
      { grade: 2, minPercent: 80 },
      { grade: 3, minPercent: 65 },
      { grade: 4, minPercent: 50 },
      { grade: 5, minPercent: 0 },
    ];
    expect(gradeFromPoints(89, 100, strict)).toBe(2);
    expect(gradeFromPoints(90, 100, strict)).toBe(1);
  });

  it('does not round real values up at a threshold', () => {
    // 87.9999999 must stay Note 2 even with float tolerance below 1e-9
    expect(gradeFromPoints(87.9999999, 100)).toBe(2);
    expect(DEFAULT_AUSTRIAN_SCALE[0].minPercent).toBe(88);
  });
});

describe('validateScaleThresholds', () => {
  const valid = [
    { grade: 1, minPercent: 88 },
    { grade: 2, minPercent: 75 },
    { grade: 3, minPercent: 60 },
    { grade: 4, minPercent: 50 },
  ];

  it('accepts strictly descending thresholds', () => {
    expect(validateScaleThresholds(valid)).toBeNull();
  });

  it('rejects incomplete input', () => {
    expect(validateScaleThresholds(valid.slice(0, 3))).not.toBeNull();
    expect(
      validateScaleThresholds([
        { grade: 1, minPercent: 88 },
        { grade: 2, minPercent: null },
        { grade: 3, minPercent: 60 },
        { grade: 4, minPercent: 50 },
      ]),
    ).not.toBeNull();
  });

  it('rejects non-descending thresholds', () => {
    expect(
      validateScaleThresholds([
        { grade: 1, minPercent: 75 },
        { grade: 2, minPercent: 88 },
        { grade: 3, minPercent: 60 },
        { grade: 4, minPercent: 50 },
      ]),
    ).not.toBeNull();
    expect(
      validateScaleThresholds([
        { grade: 1, minPercent: 88 },
        { grade: 2, minPercent: 75 },
        { grade: 3, minPercent: 75 },
        { grade: 4, minPercent: 50 },
      ]),
    ).not.toBeNull();
  });

  it('rejects out-of-range thresholds', () => {
    expect(
      validateScaleThresholds([
        { grade: 1, minPercent: 101 },
        { grade: 2, minPercent: 75 },
        { grade: 3, minPercent: 60 },
        { grade: 4, minPercent: 50 },
      ]),
    ).not.toBeNull();
    expect(
      validateScaleThresholds([
        { grade: 1, minPercent: 88 },
        { grade: 2, minPercent: 75 },
        { grade: 3, minPercent: 60 },
        { grade: 4, minPercent: 0 },
      ]),
    ).not.toBeNull();
  });
});

describe('Punkteschlüssel', () => {
  const scale = [
    { grade: 1, minPercent: 87.5, minPoints: 21 },
    { grade: 2, minPercent: 72.9167, minPoints: 17.5 },
    { grade: 3, minPercent: 58.3333, minPoints: 14 },
    { grade: 4, minPercent: 50, minPoints: 12 },
    { grade: 5, minPercent: 0, minPoints: 0 },
  ];

  it('bewertet allein nach Punkten', () => {
    expect([24, 21, 20.99, 17.5, 17.49, 14, 12, 11.99, 0].map((p) => gradeFromPoints(p, 24, scale))).toEqual([
      1, 1, 2, 2, 3, 3, 4, 5, 5,
    ]);
    // Die abgeleiteten Prozentwerte spielen keine Rolle.
    expect(gradeFromPoints(21, 48, scale)).toBe(1);
  });

  it('prüft die Punktegrenzen', () => {
    expect(validatePointThresholds([21, 17.5, 14, 12], 24)).toBeNull();
    expect(validatePointThresholds([21, 17.5, null, 12], 24)).toContain('jede Note');
    expect(validatePointThresholds([21, 21, 14, 12], 24)).toContain('absteigend');
    expect(validatePointThresholds([21, 17, 14, 0], 24)).toContain('größer als 0');
    expect(validatePointThresholds([25, 17, 14, 12], 24)).toContain('Maximalpunkten');
  });

  it('unterscheidet Punkte- und Prozentschlüssel', () => {
    const percentOnly = scale.map(({ grade, minPercent }) => ({ grade, minPercent }));
    expect(scalesEqual(scale, scale.map((e) => ({ ...e, minPercent: 1 })))).toBe(true);
    expect(scalesEqual(scale, percentOnly)).toBe(false);
  });

  it('liest Zahlen und Texte aus Eingabefeldern', () => {
    expect(parseThreshold(87.5)).toBe(87.5);
    expect(parseThreshold('87,5')).toBe(87.5);
    expect(parseThreshold('')).toBeNull();
  });

  it('rechnet Prozent auf den nächsten halben Punkt um', () => {
    expect(percentToPoints(88, 20)).toBe(18);
    expect(percentToPoints(75, 20)).toBe(15);
  });
});
