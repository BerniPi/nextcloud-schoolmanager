import type {
  AssessmentFile,
  AdminSettings,
  AppConfig,
  AssessmentRosterRow,
  AssessmentSummary,
  AssessmentType,
  GradeType,
  ClassGroup,
  Course,
  CourseMaterialFile,
  CourseEmailsResponse,
  CourseTimetableResponse,
  CourseWeights,
  CustomGradeTypeTemplate,
  CsvImportResult,
  GradeAuditEntry,
  GradeSnapshot,
  GradeSnapshotEntryRow,
  ImportColumnPlan,
  ImportExecuteResult,
  ImportPreviewResponse,
  ImportTargetType,
  GradeEvaluation,
  GradeOptions,
  GradeScaleThreshold,
  GradingPolicy,
  GradingScaleTemplate,
  HomeworkMatrix,
  HueRound,
  ImportedStudent,
  ObservationBase,
  ObservationRow,
  ParticipationMatrix,
  ParticipationValue,
  ParticipationWeek,
  SchoolYearSummary,
  StudentCourseGrades,
  StudentContactsResponse,
  StudentCourseInfo,
  StudentSubmission,
  StudentVisiblePart,
  TalkParticipantsResponse,
  TeacherOption,
  TeacherSubmissionRow,
  TeacherCodeRow,
  UntisLessonsResponse,
  UntisLink,
} from '../types';

export function appUrl(path: string): string {
  const clean = path.startsWith('/') ? path : `/${path}`;
  if (typeof window !== 'undefined' && window.OC?.generateUrl) {
    return window.OC.generateUrl(`/apps/schoolmanager${clean}`);
  }
  return `/index.php/apps/schoolmanager${clean}`;
}

export function getRequestToken(): string {
  if (typeof document !== 'undefined') {
    const fromMeta = document.head?.dataset?.requesttoken;
    if (fromMeta) return fromMeta;
  }
  if (typeof window !== 'undefined' && window.OC?.requestToken) {
    return window.OC.requestToken;
  }
  return '';
}

export function loadInitialConfig(): AppConfig {
  const fallback: AppConfig = {
    userId: '',
    displayName: 'Benutzer',
    role: 'student',
    isAdmin: false,
    teacherGroup: 'lehrer',
    maxUploadMb: 25,
    talkEnabled: false,
    bgbbAdminEnabled: false,
    webUntisEnabled: false,
    appLabel: 'Unterricht',
  };

  if (typeof document === 'undefined') return fallback;
  const el = document.getElementById('initial-state-schoolmanager-config');
  const raw = el?.getAttribute('value');
  if (!raw) return fallback;

  try {
    const decoded = atob(raw);
    const bytes = Uint8Array.from(decoded, (c) => c.charCodeAt(0));
    const json = new TextDecoder().decode(bytes);
    return { ...fallback, ...JSON.parse(json) };
  } catch {
    return fallback;
  }
}

async function requestJson<T>(path: string, init: RequestInit = {}): Promise<T> {
  const headers = new Headers(init.headers);
  const token = getRequestToken();
  if (token) {
    headers.set('requesttoken', token);
  }
  if (init.body && !(init.body instanceof FormData) && !headers.has('Content-Type')) {
    headers.set('Content-Type', 'application/json');
  }

  const res = await fetch(appUrl(path), {
    ...init,
    headers,
    credentials: 'same-origin',
  });

  const data = await res.json().catch(() => ({}));
  if (!res.ok) {
    throw new Error((data as { error?: string }).error || `Fehler (${res.status})`);
  }
  return data as T;
}

export const api = {
  getCourses: () => requestJson<{ courses: Course[] }>('/api/v1/courses'),
  createCourse: (payload: { className: string; subject: string; schoolYear: string; gradeTypes: GradeType[]; customGradeTypes?: string[]; studentUids: string[] } & Partial<UntisLink>) =>
    requestJson<{ course: Course }>('/api/v1/courses', {
      method: 'POST',
      body: JSON.stringify(payload),
    }),
  updateCourseStudents: (courseId: number, studentUids: string[]) =>
    requestJson<{ course: Course }>(`/api/v1/courses/${courseId}/students`, {
      method: 'PUT',
      body: JSON.stringify({ studentUids }),
    }),
  updateCourseGradeTypes: (courseId: number, gradeTypes: GradeType[], customGradeTypes?: string[]) =>
    requestJson<{ course: Course }>(`/api/v1/courses/${courseId}/grade-types`, {
      method: 'PUT',
      body: JSON.stringify({ gradeTypes, customGradeTypes }),
    }),
  updateCourseStudentVisibility: (courseId: number, studentVisibleParts: StudentVisiblePart[]) =>
    requestJson<{ course: Course }>(`/api/v1/courses/${courseId}/student-visibility`, {
      method: 'PUT',
      body: JSON.stringify({ studentVisibleParts }),
    }),
  updateCourseAiPrompt: (id: number, aiPrompt: string) =>
    requestJson<{ course: Course }>(`/api/v1/courses/${id}/ai-prompt`, {
      method: 'PUT',
      body: JSON.stringify({ aiPrompt }),
    }),
  getTeacherAiPrompt: () =>
    requestJson<{ teacherPrompt: string; defaultPrompt: string }>('/api/v1/teacher/ai-prompt'),
  updateTeacherAiPrompt: (teacherPrompt: string) =>
    requestJson<{ teacherPrompt: string; defaultPrompt: string }>('/api/v1/teacher/ai-prompt', {
      method: 'POST',
      body: JSON.stringify({ teacherPrompt }),
    }),
  getTeachers: () => requestJson<{ teachers: TeacherOption[] }>('/api/v1/teachers'),
  updateCourseTeachers: (
    courseId: number,
    payload: { ownerUid?: string; coTeacherUids: string[] },
  ) =>
    requestJson<{ course: Course }>(`/api/v1/courses/${courseId}/teachers`, {
      method: 'PUT',
      body: JSON.stringify(payload),
    }),
  getCourseTalkParticipants: (courseId: number) =>
    requestJson<TalkParticipantsResponse>(`/api/v1/courses/${courseId}/talk-participants`),
  updateCourseTalkRoom: (courseId: number, talkRoomToken: string | null) =>
    requestJson<{ course: Course }>(`/api/v1/courses/${courseId}/talk-room`, {
      method: 'PUT',
      body: JSON.stringify({ talkRoomToken }),
    }),
  getCourseStudentInfo: (courseId: number, studentUid: string) =>
    requestJson<{ student: StudentCourseInfo }>(
      `/api/v1/courses/${courseId}/student-info?studentUid=${encodeURIComponent(studentUid)}`,
    ),
  getCourseStudentContacts: (courseId: number, studentUid: string) =>
    requestJson<StudentContactsResponse>(
      `/api/v1/courses/${courseId}/student-contacts?studentUid=${encodeURIComponent(studentUid)}`,
    ),
  getCourseEmails: (courseId: number, includeParents = false) =>
    requestJson<CourseEmailsResponse>(
      `/api/v1/courses/${courseId}/emails${includeParents ? '?includeParents=1' : ''}`,
    ),
  getCourseTimetable: (courseId: number) =>
    requestJson<CourseTimetableResponse>(`/api/v1/courses/${courseId}/timetable`),
  getUntisLessons: () => requestJson<UntisLessonsResponse>('/api/v1/teacher/untis-lessons'),
  updateCourseUntisLink: (courseId: number, link: UntisLink) =>
    requestJson<UntisLink>(`/api/v1/courses/${courseId}/untis-link`, {
      method: 'PUT',
      body: JSON.stringify(link),
    }),
  getTeacherCodes: () =>
    requestJson<{ teachers: TeacherCodeRow[]; loadError: string | null }>('/api/v1/settings/teacher-codes'),
  updateTeacherCodes: (codes: Array<{ uid: string; code: string }>) =>
    requestJson<{ ok: boolean; count: number }>('/api/v1/settings/teacher-codes', {
      method: 'PUT',
      body: JSON.stringify({ codes }),
    }),
  deleteCourse: (id: number) =>
    requestJson<{ ok: boolean }>(`/api/v1/courses/${id}`, { method: 'DELETE' }),
  getCourseMaterials: (courseId: number) =>
    requestJson<{ folderPath: string; files: CourseMaterialFile[] }>(
      `/api/v1/courses/${courseId}/materials`,
    ),
  courseMaterialDownloadUrl: (courseId: number, fileName: string) =>
    appUrl(`/api/v1/courses/${courseId}/materials/file?name=${encodeURIComponent(fileName)}`),
  getGroups: () => requestJson<{ groups: ClassGroup[] }>('/api/v1/groups'),

  getRounds: (courseId?: number) =>
    requestJson<{ rounds: HueRound[] }>(
      courseId ? `/api/v1/rounds?courseId=${encodeURIComponent(courseId)}` : '/api/v1/rounds',
    ),
  createRound: (formData: FormData) =>
    requestJson<{ round: HueRound }>('/api/v1/rounds', {
      method: 'POST',
      body: formData,
    }),
  updateRound: (roundId: number, formData: FormData) =>
    requestJson<{ round: HueRound }>(`/api/v1/rounds/${roundId}/update`, {
      method: 'POST',
      body: formData,
    }),
  getRoundDetails: (roundId: number) =>
    requestJson<{ round: HueRound; submissions: TeacherSubmissionRow[]; gradingPolicy: GradingPolicy }>(
      `/api/v1/rounds/${roundId}`,
    ),
  getHomeworkMatrix: (courseId: number) =>
    requestJson<HomeworkMatrix>(`/api/v1/courses/${courseId}/rounds/matrix`),
  deleteRound: (roundId: number) =>
    requestJson<{ ok: boolean }>(`/api/v1/rounds/${roundId}`, { method: 'DELETE' }),

  uploadSubmission: (roundId: number, files: File[]) => {
    const formData = new FormData();
    for (const file of files) {
      formData.append('files[]', file);
    }
    return requestJson<{ submission: StudentSubmission }>(`/api/v1/rounds/${roundId}/upload`, {
      method: 'POST',
      body: formData,
    });
  },
  deleteSubmissionFile: (fileId: number) =>
    requestJson<{ submission: StudentSubmission }>(`/api/v1/submission-files/${fileId}`, {
      method: 'DELETE',
    }),

  gradeSubmission: (submissionId: number, grade: number | null, comment: string) =>
    requestJson<{ ok: boolean; submission: TeacherSubmissionRow }>(
      `/api/v1/submissions/${submissionId}/grade`,
      {
        method: 'POST',
        body: JSON.stringify({ grade, comment }),
      },
    ),

  gradeStudent: (roundId: number, studentUid: string, grade: number | null, comment: string) =>
    requestJson<{ ok: boolean; submission: TeacherSubmissionRow }>(
      `/api/v1/rounds/${roundId}/grade-student`,
      {
        method: 'POST',
        body: JSON.stringify({ studentUid, grade, comment }),
      },
    ),

  /** HÜ „nicht gemacht“ (zählt wie 0 Punkte; nur bei HÜ mit Punkten und ohne Abgabe). */
  markStudentNotDone: (roundId: number, studentUid: string, comment: string) =>
    requestJson<{ ok: boolean; submission: TeacherSubmissionRow }>(`/api/v1/rounds/${roundId}/grade-student`, {
      method: 'POST',
      body: JSON.stringify({ studentUid, notDone: true, comment }),
    }),

  /** Entfernt eine Bewertung/„geprüft“ (reine Lehrkraft-Einträge ohne Abgabe werden gelöscht). */
  clearStudentGrade: (roundId: number, studentUid: string) =>
    requestJson<{ ok: boolean; submission: null }>(`/api/v1/rounds/${roundId}/grade-student`, {
      method: 'POST',
      body: JSON.stringify({ studentUid, clear: true }),
    }),

  returnSubmission: (submissionId: number) =>
    requestJson<{ ok: boolean; submission: TeacherSubmissionRow }>(
      `/api/v1/submissions/${submissionId}/return`,
      { method: 'POST' },
    ),

  returnAllSubmissions: (roundId: number) =>
    requestJson<{ ok: boolean; returnedCount: number }>(
      `/api/v1/rounds/${roundId}/return-all`,
      { method: 'POST' },
    ),

  angabeDownloadUrl: (roundId: number, inline = false) =>
    appUrl(`/api/v1/rounds/${roundId}/angabe${inline ? '?inline=1' : ''}`),
  solutionDownloadUrl: (roundId: number, inline = false) =>
    appUrl(`/api/v1/rounds/${roundId}/solution${inline ? '?inline=1' : ''}`),
  submissionDownloadUrl: (submissionId: number, inline = false) =>
    appUrl(`/api/v1/submissions/${submissionId}/file${inline ? '?inline=1' : ''}`),
  submissionFileDownloadUrl: (fileId: number, inline = false) =>
    appUrl(`/api/v1/submission-files/${fileId}/file${inline ? '?inline=1' : ''}`),

  getSettings: () => requestJson<AdminSettings>('/api/v1/settings'),
  updateSettings: (payload: {
    appLabel?: string;
    teacherGroup?: string;
    maxUploadMb?: number;
    generateHueApiKey?: boolean;
    clearHueApiKey?: boolean;
    aiEnabled?: boolean;
    aiBaseUrl?: string;
    aiModel?: string;
    aiSystemPrompt?: string;
    aiApiKey?: string;
    clearAiApiKey?: boolean;
    bgbbAdminUrl?: string;
    bgbbAdminApiKey?: string;
    clearBgbbAdminApiKey?: boolean;
  }) =>
    requestJson<AdminSettings>('/api/v1/settings', {
      method: 'POST',
      body: JSON.stringify(payload),
    }),
  testBgbbAdminConnection: (payload: { bgbbAdminUrl?: string; bgbbAdminApiKey?: string }) =>
    requestJson<{ ok: boolean; hasContactsPermission: boolean; message: string }>(
      '/api/v1/settings/test-bgbb-admin',
      {
        method: 'POST',
        body: JSON.stringify(payload),
      },
    ),
  getTeacherWebUntisIcs: () =>
    requestJson<{ configured: boolean }>('/api/v1/teacher/webuntis-ics'),
  updateTeacherWebUntisIcs: (icsUrl: string) =>
    requestJson<{ configured: boolean; eventCount: number; examCount: number }>(
      '/api/v1/teacher/webuntis-ics',
      {
        method: 'POST',
        body: JSON.stringify({ icsUrl }),
      },
    ),
  testAiConnection: (payload?: { aiBaseUrl?: string; aiApiKey?: string }) =>
    requestJson<{ ok: boolean; models: string[] }>('/api/v1/settings/test-ai', {
      method: 'POST',
      body: JSON.stringify(payload ?? {}),
    }),
  aiReviewSubmission: (
    submissionId: number,
    payload: {
      images: string[];
      text?: string;
      angabeImages?: string[];
      angabeText?: string;
      solutionImages?: string[];
      solutionText?: string;
    },
  ) =>
    requestJson<{ ok: boolean; submission: TeacherSubmissionRow }>(
      `/api/v1/submissions/${submissionId}/ai-review`,
      {
        method: 'POST',
        body: JSON.stringify(payload),
      },
    ),

  getStudents: () =>
    requestJson<{ students: ImportedStudent[]; classes: string[]; totalActive: number; linkedCount: number }>(
      '/api/v1/students',
    ),
  importStudentsCsv: (file: File) => {
    const formData = new FormData();
    formData.append('file', file);
    return requestJson<CsvImportResult>('/api/v1/students/import', {
      method: 'POST',
      body: formData,
    });
  },
  deleteStudent: (id: number) =>
    requestJson<{ ok: boolean }>(`/api/v1/students/${id}`, { method: 'DELETE' }),
  studentExportUrl: (id: number) => appUrl(`/api/v1/students/${id}/export`),
  purgeStudent: (id: number) =>
    requestJson<{ ok: boolean; deletedFiles: number; deletedRows: number }>(`/api/v1/students/${id}/purge`, {
      method: 'DELETE',
    }),
  getAdminSchoolYears: () =>
    requestJson<{ schoolYears: SchoolYearSummary[] }>('/api/v1/admin/school-years'),
  purgeSchoolYear: (schoolYear: string) =>
    requestJson<{ ok: boolean; deletedCourses: number }>('/api/v1/admin/school-years/purge', {
      method: 'POST',
      body: JSON.stringify({ schoolYear }),
    }),

  // Mitarbeit (wöchentlich + / ~ / − je ISO-Kalenderwoche)
  getParticipation: (courseId: number, date?: string) =>
    requestJson<ParticipationWeek>(
      `/api/v1/courses/${courseId}/participation${date ? `?date=${encodeURIComponent(date)}` : ''}`,
    ),
  getParticipationMatrix: (
    courseId: number,
    params?: { endDate?: string; weeks?: number; mode?: 'window' | 'all' },
  ) => {
    const query = new URLSearchParams();
    if (params?.endDate) query.set('endDate', params.endDate);
    if (params?.weeks !== undefined) query.set('weeks', String(params.weeks));
    if (params?.mode) query.set('mode', params.mode);
    const qs = query.toString();
    return requestJson<ParticipationMatrix>(
      `/api/v1/courses/${courseId}/participation/matrix${qs ? `?${qs}` : ''}`,
    );
  },
  setParticipation: (
    courseId: number,
    payload: { studentUid: string; date?: string; value: ParticipationValue | null; comment?: string; commentOnly?: boolean },
  ) =>
    requestJson<ParticipationWeek>(`/api/v1/courses/${courseId}/participation`, {
      method: 'POST',
      body: JSON.stringify(payload),
    }),

  // Tests & Schularbeiten
  getAssessments: (courseId: number) =>
    requestJson<{
      assessments: AssessmentSummary[];
      gradingScaleTemplates: GradingScaleTemplate[];
      defaultScale: GradeScaleThreshold[];
      gradeLabels: Record<number, string>;
    }>(`/api/v1/courses/${courseId}/assessments`),
  createAssessment: (
    courseId: number,
    payload: {
      title: string;
      /** System-Typ-Key oder Key einer eigenen Notenart. */
      type: AssessmentType | string;
      date: string;
      maxPoints: number;
      gradingScaleTemplate?: string;
      gradingScale?: GradeScaleThreshold[];
      note?: string;
      isCounted?: boolean;
      repeatOfId?: number | null;
    },
  ) =>
    requestJson<{ assessment: AssessmentSummary }>(`/api/v1/courses/${courseId}/assessments`, {
      method: 'POST',
      body: JSON.stringify(payload),
    }),
  saveGradingScale: (payload: { name: string; gradingScale: GradeScaleThreshold[]; maxPoints: number | null }) =>
    requestJson<{ template: GradingScaleTemplate; gradingScaleTemplates: GradingScaleTemplate[] }>(
      '/api/v1/grading-scales',
      { method: 'POST', body: JSON.stringify(payload) },
    ),
  deleteGradingScale: (id: string) =>
    requestJson<{ ok: boolean; gradingScaleTemplates: GradingScaleTemplate[] }>(
      `/api/v1/grading-scales/${encodeURIComponent(id)}`,
      { method: 'DELETE' },
    ),

  // Eigene Notenarten-Vorlagen (je Lehrkraft, Zuweisung per Kurs-Dialog)
  getCustomGradeTypes: () =>
    requestJson<{ templates: CustomGradeTypeTemplate[] }>('/api/v1/custom-grade-types'),
  saveCustomGradeType: (payload: { label: string; weight: number; typeKey?: string }) =>
    requestJson<{ template: CustomGradeTypeTemplate; templates: CustomGradeTypeTemplate[] }>(
      '/api/v1/custom-grade-types',
      { method: 'POST', body: JSON.stringify(payload) },
    ),
  deleteCustomGradeType: (typeKey: string) =>
    requestJson<{ ok: boolean; templates: CustomGradeTypeTemplate[] }>(
      `/api/v1/custom-grade-types/${encodeURIComponent(typeKey)}`,
      { method: 'DELETE' },
    ),
  getAssessmentRoster: (assessmentId: number) =>
    requestJson<{
      assessment: AssessmentSummary;
      roster: AssessmentRosterRow[];
      gradeLabels: Record<number, string>;
    }>(`/api/v1/assessments/${assessmentId}`),
  updateAssessment: (
    assessmentId: number,
    payload: {
      title: string;
      /** System-Typ-Key oder Key einer eigenen Notenart. */
      type: AssessmentType | string;
      date: string;
      maxPoints: number;
      gradingScaleTemplate?: string;
      gradingScale?: GradeScaleThreshold[];
      note?: string;
      isCounted?: boolean;
      repeatOfId?: number | null;
    },
  ) =>
    requestJson<{ assessment: AssessmentSummary }>(`/api/v1/assessments/${assessmentId}/update`, {
      method: 'POST',
      body: JSON.stringify(payload),
    }),
  deleteAssessment: (assessmentId: number) =>
    requestJson<{ ok: boolean }>(`/api/v1/assessments/${assessmentId}`, { method: 'DELETE' }),
  uploadAssessmentFiles: (assessmentId: number, files: File[], label: string) => {
    const fd = new FormData();
    for (const file of files) fd.append('files[]', file);
    if (label.trim()) fd.append('label', label.trim());
    return requestJson<{ ok: boolean; files: AssessmentFile[] }>(`/api/v1/assessments/${assessmentId}/files`, {
      method: 'POST',
      body: fd,
    });
  },
  deleteAssessmentFile: (fileId: number) =>
    requestJson<{ ok: boolean; files: AssessmentFile[] }>(`/api/v1/assessment-files/${fileId}`, { method: 'DELETE' }),
  assessmentFileUrl: (fileId: number) => appUrl(`/api/v1/assessment-files/${fileId}/file`),
  gradeAssessment: (
    assessmentId: number,
    payload: {
      studentUid: string;
      points: number | null;
      grade?: number | null;
      isAbsent?: boolean;
      isMadeUp?: boolean;
      note?: string;
    },
  ) =>
    requestJson<{ ok: boolean; roster: AssessmentRosterRow[]; grade: number | null }>(
      `/api/v1/assessments/${assessmentId}/grade`,
      {
        method: 'POST',
        body: JSON.stringify(payload),
      },
    ),
  returnAssessmentPaper: (assessmentId: number, payload: { studentUid: string; dueDate: string }) =>
    requestJson<{ ok: boolean; roster: AssessmentRosterRow[] }>(
      `/api/v1/assessments/${assessmentId}/return`,
      {
        method: 'POST',
        body: JSON.stringify(payload),
      },
    ),
  returnAllAssessmentPapers: (assessmentId: number, dueDate?: string) =>
    requestJson<{ ok: boolean; createdCount: number; roster: AssessmentRosterRow[] }>(
      `/api/v1/assessments/${assessmentId}/return-all`,
      {
        method: 'POST',
        body: JSON.stringify(dueDate ? { dueDate } : {}),
      },
    ),
  signAssessmentReturn: (assessmentId: number, payload: { studentUid: string; signedDate?: string }) =>
    requestJson<{ ok: boolean; roster: AssessmentRosterRow[] }>(
      `/api/v1/assessments/${assessmentId}/sign-return`,
      {
        method: 'POST',
        body: JSON.stringify(payload),
      },
    ),

  // Überprüfungen (punktuelle Beobachtungen)
  getObservations: (courseId: number) =>
    requestJson<{ observations: ObservationRow[]; gradeLabels: Record<number, string> }>(
      `/api/v1/courses/${courseId}/observations`,
    ),
  createObservation: (
    courseId: number,
    payload: { title: string; date: string; maxPoints: number; description?: string; note?: string },
  ) =>
    requestJson<{ observation: ObservationBase }>(`/api/v1/courses/${courseId}/observations`, {
      method: 'POST',
      body: JSON.stringify(payload),
    }),
  updateObservation: (
    observationId: number,
    payload: { title: string; date: string; maxPoints: number; description?: string; note?: string },
  ) =>
    requestJson<{ observation: ObservationBase }>(`/api/v1/observations/${observationId}/update`, {
      method: 'POST',
      body: JSON.stringify(payload),
    }),
  deleteObservation: (observationId: number) =>
    requestJson<{ ok: boolean }>(`/api/v1/observations/${observationId}`, { method: 'DELETE' }),
  scoreObservation: (
    observationId: number,
    payload: { studentUid: string; points: number | null; note?: string },
  ) =>
    requestJson<{ ok: boolean; score: { id: number; observationId: number; studentUid: string; points: number; note: string | null } }>(
      `/api/v1/observations/${observationId}/score`,
      {
        method: 'POST',
        body: JSON.stringify(payload),
      },
    ),

  getAssessmentAudit: (assessmentId: number) =>
    requestJson<{ entries: GradeAuditEntry[] }>(`/api/v1/assessments/${assessmentId}/audit`),
  getCourseGradeAudit: (courseId: number) =>
    requestJson<{ entries: GradeAuditEntry[] }>(`/api/v1/courses/${courseId}/grade-audit`),

  // Noten & Frühwarnung
  getGradeEvaluation: (courseId: number) =>
    requestJson<{
      evaluation: GradeEvaluation;
      gradeLabels: Record<number, string>;
      gradingScaleTemplates: GradingScaleTemplate[];
    }>(`/api/v1/courses/${courseId}/grade-evaluation`),
  updateCourseWeights: (courseId: number, weights: Partial<CourseWeights & GradeOptions>) =>
    requestJson<{ course: Course }>(`/api/v1/courses/${courseId}/weights`, {
      method: 'PUT',
      body: JSON.stringify(weights),
    }),
  saveFinalGrade: (
    courseId: number,
    payload: {
      studentUid: string;
      semester: number;
      manualGrade: number | null;
      suggestedGrade?: number | null;
      note?: string | null;
    },
  ) =>
    requestJson<{ ok: boolean; evaluation: GradeEvaluation }>(`/api/v1/courses/${courseId}/final-grades`, {
      method: 'POST',
      body: JSON.stringify(payload),
    }),
  issueEarlyWarning: (
    courseId: number,
    payload: { studentUid: string; reason: string; dueDate?: string; semester?: number },
  ) =>
    requestJson<{ ok: boolean; evaluation: GradeEvaluation }>(`/api/v1/courses/${courseId}/early-warnings`, {
      method: 'POST',
      body: JSON.stringify(payload),
    }),
  signEarlyWarning: (warningId: number, signedDate?: string) =>
    requestJson<{ ok: boolean }>(`/api/v1/early-warnings/${warningId}/sign`, {
      method: 'POST',
      body: JSON.stringify(signedDate ? { signedDate } : {}),
    }),
  resolveEarlyWarning: (warningId: number) =>
    requestJson<{ ok: boolean }>(`/api/v1/early-warnings/${warningId}/resolve`, { method: 'POST' }),
  deleteEarlyWarning: (warningId: number) =>
    requestJson<{ ok: boolean }>(`/api/v1/early-warnings/${warningId}`, { method: 'DELETE' }),
  gradeExportUrl: (courseId: number) => appUrl(`/api/v1/courses/${courseId}/grade-export`),

  // Zwischennoten / Schulnachricht (Snapshots mit Stichtag)
  getGradeSnapshots: (courseId: number) =>
    requestJson<{ snapshots: GradeSnapshot[] }>(`/api/v1/courses/${courseId}/snapshots`),
  createGradeSnapshot: (
    courseId: number,
    payload: { title: string; cutoffDate: string; visibleToStudents?: boolean },
  ) =>
    requestJson<{ snapshot: GradeSnapshot }>(`/api/v1/courses/${courseId}/snapshots`, {
      method: 'POST',
      body: JSON.stringify(payload),
    }),
  updateGradeSnapshot: (
    snapshotId: number,
    payload: { title?: string; cutoffDate?: string; visibleToStudents?: boolean },
  ) =>
    requestJson<{ snapshot: Omit<GradeSnapshot, 'entries'> }>(`/api/v1/snapshots/${snapshotId}`, {
      method: 'PUT',
      body: JSON.stringify(payload),
    }),
  deleteGradeSnapshot: (snapshotId: number) =>
    requestJson<{ ok: boolean }>(`/api/v1/snapshots/${snapshotId}`, { method: 'DELETE' }),
  saveSnapshotEntry: (
    snapshotId: number,
    payload: { studentUid: string; grade: number | null; note?: string | null },
  ) =>
    requestJson<{ entry: Omit<GradeSnapshotEntryRow, 'displayName' | 'email'> }>(
      `/api/v1/snapshots/${snapshotId}/entry`,
      {
        method: 'PUT',
        body: JSON.stringify(payload),
      },
    ),
  recalculateGradeSnapshot: (snapshotId: number) =>
    requestJson<{ snapshot: GradeSnapshot }>(`/api/v1/snapshots/${snapshotId}/recalculate`, {
      method: 'POST',
    }),
  snapshotExportUrl: (snapshotId: number) => appUrl(`/api/v1/snapshots/${snapshotId}/export`),

  // Excel-Gesamtexport (.xlsx) & Text-/Datei-Import
  courseExcelExportUrl: (courseId: number) => appUrl(`/api/v1/courses/${courseId}/export-xlsx`),
  previewCourseImport: (
    courseId: number,
    payload: { targetType: ImportTargetType; rawText?: string; file?: File | null; sheetIndex?: number | null },
  ) => {
    const fd = new FormData();
    fd.append('targetType', payload.targetType);
    if (payload.sheetIndex !== undefined && payload.sheetIndex !== null) {
      fd.append('sheetIndex', String(payload.sheetIndex));
    }
    if (payload.file) {
      fd.append('file', payload.file);
    } else if (payload.rawText !== undefined) {
      fd.append('rawText', payload.rawText);
    }
    return requestJson<ImportPreviewResponse>(`/api/v1/courses/${courseId}/import/preview`, {
      method: 'POST',
      body: fd,
    });
  },
  executeCourseImport: (
    courseId: number,
    payload: {
      targetType: ImportTargetType;
      columns: ImportColumnPlan[];
      rows: Array<{ studentUid: string | null; values: Record<string, string> }>;
      returnImmediately?: boolean;
    },
  ) =>
    requestJson<ImportExecuteResult>(`/api/v1/courses/${courseId}/import/execute`, {
      method: 'POST',
      body: JSON.stringify(payload),
    }),

  // Schüler: eigene Noten
  getMeineNoten: () =>
    requestJson<{ courses: StudentCourseGrades[]; gradeLabels: Record<number, string> }>('/api/v1/meine-noten'),
};
