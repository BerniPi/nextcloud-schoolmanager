import { describe, expect, it } from 'vitest';
import { untisLessonLabel } from './untis';
import type { UntisLesson } from '../types';

const lesson = (over: Partial<UntisLesson>): UntisLesson => ({
  subject: 'PH',
  subjectName: 'Physik',
  classes: ['3b'],
  classLabel: '3b',
  group: '',
  studentsKnown: true,
  studentUids: [],
  unknownStudentCount: 0,
  ...over,
});

describe('untisLessonLabel', () => {
  it('nennt Klasse, Fachname, Kürzel und Gruppe', () => {
    expect(untisLessonLabel(lesson({}))).toBe('3b · Physik (PH)');
    expect(untisLessonLabel(lesson({ subject: 'RK', subjectName: 'Religion', classLabel: '4be', group: '4b4e_RK' }))).toBe(
      '4be · Religion (RK, 4b4e_RK)',
    );
  });

  it('wiederholt das Kürzel nicht, wenn kein Fachname bekannt ist', () => {
    expect(untisLessonLabel(lesson({ subjectName: 'PH' }))).toBe('3b · PH');
    expect(untisLessonLabel(lesson({ subjectName: 'PH', classLabel: '' }))).toBe('PH');
  });
});
