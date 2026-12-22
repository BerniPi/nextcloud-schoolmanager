export type UserRole = 'teacher' | 'student';

export interface TalkParticipant {
  ncUid: string;
  role: 'student' | 'teacher';
}

export interface TalkParticipantsResponse {
  talkRoomToken: string | null;
  roomName: string;
  participants: TalkParticipant[];
  unlinkedStudentCount: number;
  totalStudentCount: number;
}

export interface BgbbContact {
  adressart: string;
  name: string;
  adresse: string;
  emails: string[];
  telefon: string[];
  erziehungsberechtigt: string;
  schuelerWohntHier: string;
  hauptwohnsitz: string;
}

export interface BgbbStudentDetails {
  contacts: BgbbContact[];
}

export interface CourseEmailEntry {
  studentUid: string;
  displayName: string;
  email: string;
  eigenberechtigt?: boolean;
}

export interface CourseMissingEmailEntry {
  studentUid: string;
  displayName: string;
}

export interface CourseEmailsResponse {
  studentEmails: CourseEmailEntry[];
  missingStudentEmails: CourseMissingEmailEntry[];
  bgbbAdminEnabled: boolean;
  parentEmails: CourseEmailEntry[];
  missingParentEmails: CourseMissingEmailEntry[];
  bgbbAdminError?: string | null;
}

export interface TimetableEvent {
  summary: string;
  description: string;
  location: string;
  date: string;
  startTime: string | null;
  endTime: string | null;
  allDay: boolean;
  examKind: 'schularbeit' | 'test' | 'ueberpruefung' | 'muendlich' | null;
}

export interface CourseTimetableResponse {
  configured: boolean;
  nextLessons: TimetableEvent[];
  upcomingExams: TimetableEvent[];
  matchedCount: number;
  /** Termintitel aus dem Kalender, wenn keiner zum Unterricht passt. */
  sampleTitles: string[];
  error?: string;
}

/** Verknüpfung eines Unterrichts mit WebUntis (leer = keine). */
export interface UntisLink {
  untisSubject: string;
  untisClasses: string[];
  untisGroup: string;
}

/** Unterricht der Lehrkraft aus WebUntis (über BGBB_Admin). */
export interface UntisLesson {
  subject: string;
  subjectName: string;
  classes: string[];
  classLabel: string;
  group: string;
  studentsKnown: boolean;
  studentUids: string[];
  /** Schüler in WebUntis, die in der importierten Schülerliste fehlen. */
  unknownStudentCount: number;
}

export interface UntisLessonsResponse {
  enabled: boolean;
  code: string;
  schoolYear: string | null;
  lessons: UntisLesson[];
  loadError: string | null;
}

export interface TeacherCodeRow {
  uid: string;
  displayName: string;
  email: string;
  code: string;
  suggestion: string;
}

export interface StudentCourseInfo {
  studentUid: string;
  ncUid: string | null;
  displayName: string;
  email: string | null;
  className: string | null;
  linked: boolean;
  suggestedGrade: number | null;
  weightedAverage: number | null;
  finalGrade: number | null;
  finalGradeSemester: number | null;
  hasActiveEarlyWarning: boolean;
  earlyWarningSuggested: boolean;
  parentNotice: boolean;
  homework: {
    totalRounds: number;
    doneCount: number;
    openCount: number;
    missingCount: number;
  };
}

export interface StudentContactsResponse {
  /** BGBB_Admin ist eingerichtet. */
  enabled: boolean;
  /** Nur importierte Schüler werden in BGBB_Admin nachgeschlagen. */
  imported: boolean;
  contacts: BgbbStudentDetails['contacts'];
  error: string | null;
}

export interface AppConfig {
  userId: string;
  displayName: string;
  role: UserRole;
  isAdmin: boolean;
  teacherGroup: string;
  maxUploadMb: number;
  aiEnabled?: boolean;
  talkEnabled?: boolean;
  bgbbAdminEnabled?: boolean;
  webUntisEnabled?: boolean;
  /** Anzeigename der App in Nextcloud (Admin-Einstellung, z. B. „Unterricht“ oder „Kurse“). */
  appLabel: string;
}

export interface StudentOption {
  uid: string;
  displayName: string;
  email: string | null;
}

export interface ClassGroup {
  id: string;
  displayName: string;
  studentCount: number;
  students: StudentOption[];
}

/** Notenarten, die je Kurs angehakt werden (Course::GRADE_TYPES). */
export type GradeType = 'hausuebungen' | 'mitarbeit' | 'tests' | 'schularbeiten' | 'muendliche_pruefungen' | 'ueberpruefungen';

/** Teilbereiche im Tab „Noten“ der Schüler (je Unterricht freischaltbar). */
export type StudentVisiblePart =
  | 'arbeiten'
  | 'hausuebungen'
  | 'ueberpruefungen'
  | 'mitarbeit'
  | 'teilnoten'
  | 'notenvorschlag'
  | 'endnote';

/** Eigene Notenart-Vorlage einer Lehrkraft (Benutzereinstellungen). */
export interface CustomGradeTypeTemplate {
  id: string;
  label: string;
  /** Default-Gewichtung in Prozent. */
  weight: number;
}

/** Dem Kurs zugewiesene eigene Notenart (Snapshot der Vorlage). */
export interface CustomGradeType {
  typeKey: string;
  label: string;
  weight: number;
}

export interface Course extends Partial<UntisLink> {
  id: number;
  teacherUid: string;
  coTeacherUids?: string[];
  isOwner?: boolean;
  groupId: string;
  groupDisplayName: string;
  subject: string;
  schoolYear: string;
  studentCount: number;
  studentUids?: string[];
  aiPrompt?: string | null;
  gradeTypes: GradeType[];
  studentVisibleParts?: StudentVisiblePart[];
  /** Zugewiesene eigene Notenarten (Lehrkraft-Vorlagen-Snapshots). */
  customGradeTypes: CustomGradeType[];
  gradeMethod?: GradeMethod;
  fiveBest?: number;
  fiveFloorPercent?: number;
  sixBelowPercent?: number;
  talkRoomToken?: string | null;
  createdAt: number;
}

export interface HueRoundStats {
  students: number;
  uploaded: number;
  graded: number;
  returned?: number;
  ungraded: number;
  late: number;
}

export interface SubmissionFile {
  id: number;
  fileName: string;
  fileSize: number;
  uploadedAt: number;
}

export interface HueEvent {
  id: number;
  eventType: 'uploaded' | 'file_deleted' | 'graded' | 'returned' | string;
  actorName: string;
  details: string | null;
  createdAt: number;
}

export interface StudentSubmission {
  submissionId: number | null;
  fileName: string | null;
  fileSize: number | null;
  uploadedAt: number | null;
  files?: SubmissionFile[];
  events?: HueEvent[];
  late: boolean;
  grade: number | null;
  comment: string | null;
  gradedAt: number | null;
  returnedAt?: number | null;
  /** Students only see this after the homework was returned. */
  notDone?: boolean;
}

export interface TeacherSubmissionRow extends StudentSubmission {
  studentUid: string;
  displayName: string;
  email: string | null;
}

export interface CourseMaterialFile {
  name: string;
  size: number;
}

export interface HueRound {
  id: number;
  courseId: number;
  groupId: string;
  className: string;
  courseSubject: string;
  title: string;
  dueDate: string;
  dueTime: string | null;
  description: string | null;
  maxPoints: number;
  allowLate: boolean;
  createdAt: number;
  hasAngabe: boolean;
  angabeFileName: string | null;
  hasSolution?: boolean;
  solutionFileName?: string | null;
  solutionNotes?: string | null;
  bookFileName?: string | null;
  bookPages?: string | null;
  solutionBookFileName?: string | null;
  solutionBookPages?: string | null;
  stats?: HueRoundStats;
  mySubmission?: StudentSubmission | null;
}

export interface GradingPolicy {
  maxPoints: number;
  completenessOnly: boolean;
  lateGraceHours: number;
  latePenaltyPoints: number;
}

export interface AdminSettings {
  appLabel: string;
  teacherGroup: string;
  maxUploadMb: number;
  hasHueApiKey: boolean;
  generatedHueApiKey?: string | null;
  aiEnabled: boolean;
  aiBaseUrl: string;
  aiModel: string;
  aiSystemPrompt: string;
  hasAiApiKey: boolean;
  bgbbAdminUrl?: string;
  hasBgbbAdminApiKey?: boolean;
}

export interface ImportedStudent {
  id: number;
  studentKey: string;
  className: string;
  firstName: string;
  lastName: string;
  displayName: string;
  email: string;
  schkz: string | null;
  ncUid: string | null;
  linked: boolean;
  isActive: boolean;
}

export interface CsvImportResult {
  imported: number;
  updated: number;
  skipped: number;
  linked: number;
  /** Schüler, deren bisherige Kurse, Abgaben und Noten übernommen wurden. */
  migrated?: number;
  totalActive: number;
  errors: string[];
}

// ---------------------------------------------------------------------------
// Mitarbeit (wöchentlich + / ~ / − je ISO-Kalenderwoche)
// ---------------------------------------------------------------------------

export type ParticipationValue = 'plus' | 'tilde' | 'minus';

export interface ParticipationTotals {
  plus: number;
  tilde: number;
  minus: number;
}

export interface ParticipationWeekStudent {
  studentUid: string;
  displayName: string;
  email: string | null;
  value: ParticipationValue | null;
  comment: string | null;
  entryDate: string | null;
  totals: ParticipationTotals;
  score: number | null;
}

export interface ParticipationWeek {
  courseId: number;
  weekNumber: number;
  weekYear: number;
  weekStart: string;
  weekEnd: string;
  isCurrentWeek: boolean;
  totals: ParticipationTotals;
  courseScore: number | null;
  students: ParticipationWeekStudent[];
}

export interface ParticipationMatrixWeek {
  key: string;
  weekNumber: number;
  weekYear: number;
  date: string;
  weekStart: string;
  weekEnd: string;
  isCurrentWeek: boolean;
  totals: ParticipationTotals;
}

export interface ParticipationCellEntry {
  value: ParticipationValue;
  comment: string | null;
  entryDate: string;
}

export interface ParticipationMatrixStudent {
  studentUid: string;
  displayName: string;
  email: string | null;
  totals: ParticipationTotals;
  score: number | null;
  entries: Record<string, ParticipationCellEntry>;
}

export interface ParticipationMatrix {
  courseId: number;
  weeks: ParticipationMatrixWeek[];
  totals: ParticipationTotals;
  courseScore: number | null;
  students: ParticipationMatrixStudent[];
}

export type HomeworkMatrixCellStatus =
  /** als „nicht gemacht“ (x) eingetragen – zählt wie 0 Punkte */
  | 'missing'
  /** Frist vorbei, noch nichts eingetragen – zählt nicht */
  | 'overdue'
  | 'graded'
  | 'checked'
  | 'late'
  | 'submitted'
  | 'open';

export interface HomeworkMatrixCell {
  status: HomeworkMatrixCellStatus;
  grade: number | null;
  /** „nicht gemacht“ (x/-/n/f) – grade ist dann 0 und zählt wie 0 Punkte. */
  notDone: boolean;
  comment: string | null;
  maxPoints: number;
  isLate: boolean;
  uploadedAt: number | null;
  gradedAt: number | null;
  returnedAt: number | null;
}

export interface HomeworkMatrixRound {
  id: number;
  title: string;
  dueDate: string;
  dueTime: string | null;
  maxPoints: number;
  isPastDue: boolean;
  submittedCount: number;
  missingCount: number;
  overdueCount: number;
  gradedCount: number;
  /** Bewertet bzw. geprüft, aber noch nicht zurückgegeben (Schüler sehen es noch nicht). */
  unreturnedCount: number;
}

export interface HomeworkMatrixStudent {
  studentUid: string;
  displayName: string;
  email: string | null;
  missingCount: number;
  overdueCount: number;
  submittedCount: number;
  lateCount: number;
  pointsEarned: number;
  pointsPossible: number;
  cells: Record<string, HomeworkMatrixCell>;
}

export interface HomeworkMatrix {
  courseId: number;
  rounds: HomeworkMatrixRound[];
  students: HomeworkMatrixStudent[];
}

// ---------------------------------------------------------------------------
// Tests & Schularbeiten
// ---------------------------------------------------------------------------

export type AssessmentType = 'schularbeit' | 'test' | 'wiederholung' | 'muendlich';

export interface GradeScaleThreshold {
  grade: number;
  minPercent: number;
  /** Nur bei Punkteschlüsseln gesetzt; dann zählen allein die Punkte. */
  minPoints?: number;
}

export interface GradingScaleTemplate {
  id: string;
  name: string;
  description: string;
  scale: GradeScaleThreshold[];
  isDefault: boolean;
  /** Eigene, löschbare Vorlage der Lehrkraft. */
  isOwn?: boolean;
  /** Maximalpunkte, für die eine Punkte-Vorlage angelegt wurde. */
  maxPoints?: number | null;
}

export interface GradeInterval {
  grade: number;
  label: string;
  minPercent: number;
  minPoints: number;
  description: string;
}

export interface AssessmentFile {
  id: number;
  /** z. B. „Angabe A“, „Lösung“ – frei wählbar, optional. */
  label: string | null;
  fileName: string;
  fileSize: number;
  uploadedAt: number;
}

export interface AssessmentSummary {
  id: number;
  title: string;
  /** System-Typ-Key oder Key einer eigenen Notenart (Lehrkraft-Vorlage). */
  type: AssessmentType | string;
  /** Label der eigenen Notenart aus dem Kurs-Snapshot; null = System-Typ. */
  typeLabel: string | null;
  date: string;
  maxPoints: number;
  gradingScale: GradeScaleThreshold[];
  gradeIntervals: GradeInterval[];
  isCounted: boolean;
  note: string | null;
  /** Hinterlegte Dateien (Angabe, Lösung …) – nur für Lehrkräfte. */
  files: AssessmentFile[];
  repeatOfId: number | null;
  repeatOfTitle: string | null;
  repeatAssessmentId: number | null;
  repeatAssessmentTitle: string | null;
  negativeCount: number;
  gradedGradeCount: number;
  needsRepeat: boolean;
  totalStudents: number;
  gradedCount: number;
  absentCount: number;
  averagePoints: number | null;
  averageGrade: number | null;
  signedCount: number;
  overdueCount: number;
}

export interface AssessmentRosterRow {
  studentUid: string;
  displayName: string;
  email: string | null;
  points: number | null;
  grade: number | null;
  isAbsent: boolean;
  isMadeUp: boolean;
  note: string | null;
  returnId: number | null;
  returnedDate: string | null;
  dueDate: string | null;
  isSigned: boolean;
  signedDate: string | null;
  isOverdue: boolean;
}

// ---------------------------------------------------------------------------
// Überprüfungen (punktuelle Beobachtungen)
// ---------------------------------------------------------------------------

export interface ObservationStudentScore {
  studentUid: string;
  displayName: string;
  points: number | null;
  note: string | null;
}

export interface ObservationBase {
  id: number;
  courseId: number;
  title: string;
  date: string;
  maxPoints: number;
  description: string | null;
  note: string | null;
  createdAt: number;
}

export interface ObservationRow extends ObservationBase {
  students: ObservationStudentScore[];
}

// ---------------------------------------------------------------------------
// Noten & Frühwarnung
// ---------------------------------------------------------------------------

export interface CourseWeights {
  weightSchularbeiten: number;
  weightTests: number;
  weightMuendlichePruefungen: number;
  weightParticipation: number;
  weightObservations: number;
  weightHomework: number;
  /** Gewichtung je eigener Notenart (typeKey => Prozent). */
  customWeights: Record<string, number>;
}

export type GradeMethod = 'mean' | 'median';

/** Berechnung des Notenvorschlags je Kurs. */
export interface GradeOptions {
  /** 'mean' = gewichtetes Mittel, 'median' = gewichteter Median über Kommanoten. */
  gradeMethod: GradeMethod;
  /** Kommanote des besten Fünfers (knapp unter der Grenze zur 4), 4,5–5,0. */
  fiveBest: number;
  /** Unter diesem Prozentsatz gilt fix 5,0. */
  fiveFloorPercent: number;
  /** Mittel: Fünfer unter diesem Prozentsatz zählen als 6 (0 = aus). */
  sixBelowPercent: number;
}

export interface GradeBreakdown {
  gradeMethod: GradeMethod;
  /** Gewichtetes Mittel (mit 6er-Regel, falls aktiv). */
  meanAverage: number | null;
  /** Gewichteter Median über Kommanoten. */
  medianAverage: number | null;
  /** Anzahl Fünfer, die im Mittel als 6 zählen. */
  sixCount: number;
  schularbeitenAverage: number | null;
  testsAverage: number | null;
  muendlichePruefungenAverage: number | null;
  /** Ø Note je eigener Notenart (typeKey); null = ohne Daten. */
  customAverages: Record<string, number | null>;
  participationScore: number | null;
  observationsScore: number | null;
  homeworkScore: number | null;
  rawAverage: number | null;
  calculatedAverage: number | null;
  suggestedGrade: number | null;
  activeWeight: number;
  weightsUsed: Record<string, number>;
}

export interface EarlyWarningSuggestion {
  shouldWarn: boolean;
  reasons: string[];
  suggestedSemester: number;
  parentNotice?: string | null;
  forgottenHomeworkCount?: number;
}

export interface CourseFinalGradeRow {
  id: number;
  courseId: number;
  studentUid: string;
  semester: number;
  suggestedGrade: number | null;
  manualGrade: number | null;
  note: string | null;
}

export interface EvaluationHomework {
  roundId: number;
  title: string;
  dueDate: string;
  points: number;
  maxPoints: number;
  isReturned: boolean;
}

export interface CourseStudentEvaluation {
  homework: EvaluationHomework[];
  studentUid: string;
  displayName: string;
  email: string | null;
  breakdown: GradeBreakdown;
  earlyWarningSuggestion: EarlyWarningSuggestion;
  hasActiveEarlyWarning: boolean;
  finalGrade: CourseFinalGradeRow | null;
}

export interface EarlyWarningRow {
  id: number;
  studentUid: string;
  studentName: string;
  semester: number;
  issuedDate: string;
  reason: string;
  dueDate: string;
  isSigned: boolean;
  signedDate: string | null;
  status: 'draft' | 'issued' | 'resolved' | string;
  daysOverdue: number;
  isOverdue: boolean;
}

export interface GradeEvaluation {
  weights: CourseWeights;
  gradeOptions: GradeOptions;
  firstSemesterEnd: string;
  suggestedSemester: number;
  students: CourseStudentEvaluation[];
  earlyWarnings: EarlyWarningRow[];
}

// ---------------------------------------------------------------------------
// Schüleransicht: eigene Noten
// ---------------------------------------------------------------------------

export interface StudentAssessmentGrade {
  assessmentId: number;
  title: string;
  /** System-Typ-Key oder Key einer eigenen Notenart (Lehrkraft-Vorlage). */
  type: AssessmentType | string;
  /** Label der eigenen Notenart aus dem Kurs-Snapshot; null = System-Typ. */
  typeLabel: string | null;
  repeatOfTitle?: string | null;
  date: string;
  maxPoints: number;
  points: number | null;
  grade: number | null;
  isAbsent: boolean;
}

export interface TeacherOption {
  uid: string;
  displayName: string;
}

export interface SchoolYearSummary {
  schoolYear: string;
  courseCount: number;
}

export interface GradeAuditEntry {
  id: number;
  courseId: number;
  entityType: 'assessment_result' | 'final_grade' | string;
  entityId: number;
  entityTitle: string;
  studentUid: string;
  studentName: string;
  actorUid: string;
  actorName: string;
  action: string;
  oldValue: Record<string, unknown> | null;
  newValue: Record<string, unknown> | null;
  createdAt: number;
}

export interface StudentHomeworkGrade {
  roundId: number;
  title: string;
  dueDate: string;
  points: number | null;
  /** 0 = Hausübung ohne Punkte */
  maxPoints: number;
  comment: string | null;
}

export interface StudentObservationGrade {
  observationId: number;
  title: string;
  date: string;
  points: number;
  maxPoints: number;
}

export interface StudentParticipationSummary {
  plus: number;
  tilde: number;
  minus: number;
  score: number | null;
}

export interface StudentPartAverages {
  schularbeitenAverage: number | null;
  testsAverage: number | null;
  muendlichePruefungenAverage: number | null;
  customAverages: Array<{ typeKey: string; label: string; average: number }>;
  participationScore: number | null;
  observationsScore: number | null;
  homeworkScore: number | null;
}

export interface StudentGradeSnapshot {
  id: number;
  title: string;
  cutoffDate: string;
  grade: number;
}

export interface GradeSnapshotEntryRow {
  studentUid: string;
  displayName: string;
  email: string | null;
  suggestedGrade: number | null;
  suggestedDecimal: string | null;
  grade: number | null;
  note: string | null;
  updatedAt: number | null;
}

export interface GradeSnapshot {
  id: number;
  courseId: number;
  title: string;
  cutoffDate: string;
  visibleToStudents: boolean;
  createdBy: string;
  createdAt: number;
  entries: GradeSnapshotEntryRow[];
}

export interface StudentCourseGrades {
  courseId: number;
  className: string;
  subject: string;
  schoolYear: string;
  visibleParts?: StudentVisiblePart[];
  assessments: StudentAssessmentGrade[];
  homework: StudentHomeworkGrade[];
  observations?: StudentObservationGrade[] | null;
  participation?: StudentParticipationSummary | null;
  partAverages?: StudentPartAverages | null;
  suggestedGrade?: number | null;
  finalGrade: { semester: number; grade: number } | null;
  snapshots?: StudentGradeSnapshot[];
}

export type ImportTargetType = 'homework' | 'observations' | 'assessments';

export interface ImportColumnPlan {
  index: number;
  header: string;
  include: boolean;
  title: string;
  date: string;
  maxPoints: number;
  assessmentType: string;
  valueMode: 'points' | 'grade';
  nonEmptyCount: number;
}

export interface ImportPreviewRow {
  rowNumber: number;
  rawLabel: string;
  studentUid: string | null;
  studentName: string | null;
  values: Record<string, string>;
}

export interface ImportPreviewResponse {
  sheets: Array<{ index: number; name: string; rowCount: number }>;
  selectedSheetIndex: number;
  hasHeaderRow: boolean;
  roster: Array<{ uid: string; displayName: string }>;
  columns: ImportColumnPlan[];
  previewRows: ImportPreviewRow[];
  matchedCount: number;
  unmatchedCount: number;
}

export interface ImportExecuteResult {
  createdItems: number;
  updatedItems: number;
  importedEntries: number;
  skippedRows: number;
}
