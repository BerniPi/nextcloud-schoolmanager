import type { InjectionKey } from 'vue';

export const STUDENT_INFO_KEY: InjectionKey<(studentUid: string, displayName?: string) => void> =
  Symbol('schoolmanager-student-info');
