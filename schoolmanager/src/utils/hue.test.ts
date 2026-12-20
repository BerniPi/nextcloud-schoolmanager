import { describe, expect, it } from 'vitest';
import {
  deadlineMs,
  extractMaterialSearchTerms,
  formatDeadlineDelta,
  formatDueDate,
  formatFileSize,
  canResubmitNotDone,
  getStudentRoundStatus,
  isAllowedFileName,
  isDeadlineInPast,
  isImageFileName,
  isPdfFileName,
  isSubmissionLate,
  isTextFileName,
  isUploadLocked,
  LATE_GRACE_MS,
  parsePageNumbers,
  rankMaterialPages,
  todayIsoDate,
  validateUploadFile,
} from './hue';

describe('hue utils', () => {
  it('computes deadline with default 23:59 and explicit time', () => {
    const def = new Date(deadlineMs('2026-12-15', null));
    expect(def.getHours()).toBe(23);
    expect(def.getMinutes()).toBe(59);

    const exp = new Date(deadlineMs('2026-12-15', '08:30'));
    expect(exp.getHours()).toBe(8);
    expect(exp.getMinutes()).toBe(30);
  });

  it('treats exactly 24h after deadline as on time, and >24h as late', () => {
    const dl = deadlineMs('2026-12-15', '18:00');
    expect(isSubmissionLate(null, '2026-12-15', '18:00')).toBe(false);
    expect(isSubmissionLate(dl, '2026-12-15', '18:00')).toBe(false);
    expect(isSubmissionLate(dl + LATE_GRACE_MS, '2026-12-15', '18:00')).toBe(false);
    expect(isSubmissionLate(dl + LATE_GRACE_MS + 1, '2026-12-15', '18:00')).toBe(true);
  });

  it('determines student round status correctly', () => {
    const dl = deadlineMs('2026-12-15', '12:00');

    expect(
      getStudentRoundStatus(
        { dueDate: '2026-12-15', dueTime: '12:00', mySubmission: null },
        dl - 1000,
      ),
    ).toBe('open');

    expect(
      getStudentRoundStatus(
        { dueDate: '2026-12-15', dueTime: '12:00', mySubmission: null },
        dl + 1000,
      ),
    ).toBe('overdue');

    expect(
      getStudentRoundStatus({
        dueDate: '2026-12-15',
        dueTime: '12:00',
        mySubmission: {
          submissionId: 1,
          fileName: 'hue.pdf',
          fileSize: 1024,
          uploadedAt: dl,
          late: false,
          grade: null,
          comment: null,
          gradedAt: null,
        },
      }),
    ).toBe('submitted');

    expect(
      getStudentRoundStatus({
        dueDate: '2026-12-15',
        dueTime: '12:00',
        mySubmission: {
          submissionId: 1,
          fileName: 'hue.pdf',
          fileSize: 1024,
          uploadedAt: dl + LATE_GRACE_MS + 10,
          late: true,
          grade: 1,
          comment: 'Verspätet',
          gradedAt: dl + LATE_GRACE_MS + 100,
        },
      }),
    ).toBe('graded');

    expect(
      getStudentRoundStatus({
        dueDate: '2026-12-15',
        dueTime: '12:00',
        mySubmission: {
          submissionId: 2,
          fileName: 'hue.pdf',
          fileSize: 1024,
          uploadedAt: dl,
          late: false,
          grade: null,
          comment: 'Gut gemacht!',
          gradedAt: dl + 50,
          returnedAt: dl + 100,
        },
      }),
    ).toBe('graded');
  });

  it('allows handing in homework returned as not done while late uploads are allowed', () => {
    const dl = deadlineMs('2026-12-15', '12:00');
    const round = (notDone: boolean, allowLate: boolean) => ({
      dueDate: '2026-12-15',
      dueTime: '12:00',
      allowLate,
      mySubmission: {
        submissionId: 3,
        fileName: null,
        fileSize: null,
        uploadedAt: null,
        late: false,
        grade: 0,
        comment: null,
        gradedAt: dl + 50,
        returnedAt: dl + 100,
        notDone,
      },
    });
    expect(canResubmitNotDone(round(true, true), dl + 1000)).toBe(true);
    expect(canResubmitNotDone(round(true, false), dl + 1000)).toBe(false);
    expect(canResubmitNotDone(round(false, true), dl + 1000)).toBe(false);
  });

  it('validates file extensions and upload size', () => {
    expect(isAllowedFileName('Abgabe.PDF')).toBe(true);
    expect(isAllowedFileName('foto.jpg')).toBe(true);
    expect(isAllowedFileName('script.exe')).toBe(false);

    expect(validateUploadFile({ name: 'test.pdf', size: 1024 }, 25)).toBeNull();
    expect(validateUploadFile({ name: 'test.exe', size: 1024 }, 25)).not.toBeNull();
    expect(validateUploadFile({ name: 'test.pdf', size: 0 }, 25)).not.toBeNull();
    expect(validateUploadFile({ name: 'test.pdf', size: 26 * 1024 * 1024 }, 25)).not.toBeNull();
  });

  it('formats due dates and file sizes', () => {
    expect(formatDueDate('2026-12-15', null)).toBe('15.12.2026, 23:59 Uhr');
    expect(formatDueDate('2026-12-15', '09:00')).toBe('15.12.2026, 09:00 Uhr');
    expect(formatFileSize(512)).toBe('512 B');
    expect(formatFileSize(2048)).toBe('2.0 KB');
    expect(formatFileSize(3 * 1024 * 1024)).toBe('3.0 MB');
  });

  it('detects previewable file types and formats deadline delta', () => {
    expect(isImageFileName('foto.JPG')).toBe(true);
    expect(isImageFileName('blatt.pdf')).toBe(false);
    expect(isPdfFileName('blatt.PDF')).toBe(true);
    expect(isTextFileName('notiz.txt')).toBe(true);

    const dl = deadlineMs('2026-12-15', '18:00');
    expect(formatDeadlineDelta(dl - 2 * 3600 * 1000, '2026-12-15', '18:00')).toBe('2 Std. vor Frist');
    expect(formatDeadlineDelta(dl + 30 * 3600 * 1000, '2026-12-15', '18:00')).toBe('30 Std. nach Frist');

    expect(isUploadLocked({ dueDate: '2026-12-15', dueTime: '18:00', allowLate: true }, dl + 1000)).toBe(false);
    expect(isUploadLocked({ dueDate: '2026-12-15', dueTime: '18:00', allowLate: false }, dl - 1000)).toBe(false);
    expect(isUploadLocked({ dueDate: '2026-12-15', dueTime: '18:00', allowLate: false }, dl + 1000)).toBe(true);
  });

  it('detects past deadlines and formats local todayIsoDate', () => {
    const refNow = new Date(2026, 11, 14, 11, 5, 0, 0).getTime();
    expect(isDeadlineInPast('', null, refNow)).toBe(false);
    expect(isDeadlineInPast('2026-12-13', null, refNow)).toBe(true);
    expect(isDeadlineInPast('2026-12-15', null, refNow)).toBe(false);
    expect(isDeadlineInPast('2026-12-14', '10:00', refNow)).toBe(true);
    expect(isDeadlineInPast('2026-12-14', '12:00', refNow)).toBe(false);
    expect(isDeadlineInPast('2026-12-14', null, refNow)).toBe(false);

    expect(todayIsoDate(new Date(2026, 0, 5, 8, 0, 0, 0))).toBe('2026-01-05');
  });

  it('parses PDF page specifications into clamped unique page numbers', () => {
    expect(parsePageNumbers('', 10, 4)).toEqual([1, 2, 3, 4]);
    expect(parsePageNumbers('45', 100, 4)).toEqual([45]);
    expect(parsePageNumbers('45-47', 100, 4)).toEqual([45, 46, 47]);
    expect(parsePageNumbers('12, 45-46, 12, 999', 100, 4)).toEqual([12, 45, 46]);
    expect(parsePageNumbers('1-10', 100, 4)).toEqual([1, 2, 3, 4]);
  });

  it('extracts exercise numbers & keywords and ranks matching material pages above TOC', () => {
    const terms = extractMaterialSearchTerms('Hausübung bis 17.12.2026', 'S. 45: 1205a, 1206b Vektoren');
    expect(terms.exerciseNumbers).toContain('1205');
    expect(terms.exerciseNumbers).toContain('1205a');
    expect(terms.exerciseNumbers).toContain('1206');
    expect(terms.exerciseNumbers).toContain('1206b');
    expect(terms.exerciseNumbers).not.toContain('2026');
    expect(terms.keywords).toContain('vektoren');

    const pages = [
      'Inhaltsverzeichnis ....... Vektoren ....... 45',
      'Kapitel 1: Grundlagen',
      '1205a) Berechne den Vektor ... 1206b) Zeichne die Gerade ...',
      '1207) Andere Aufgabe',
    ];
    expect(rankMaterialPages(pages, terms, 1)).toEqual([3]);
    expect(rankMaterialPages(pages, terms, 2)).toEqual([1, 3]);
  });
});
