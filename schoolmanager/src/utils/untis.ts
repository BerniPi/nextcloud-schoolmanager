import type { UntisLesson } from '../types';

/** Anzeige eines WebUntis-Unterrichts, z. B. „3b · Physik (PH)“ oder „4be · Religion (RK, 4b4e_RK)“. */
export function untisLessonLabel(lesson: UntisLesson): string {
  const details = [lesson.subjectName === lesson.subject ? '' : lesson.subject, lesson.group].filter((d) => d !== '');
  const name = [lesson.classLabel, lesson.subjectName].filter((p) => p !== '').join(' · ');
  return details.length > 0 ? `${name} (${details.join(', ')})` : name;
}
