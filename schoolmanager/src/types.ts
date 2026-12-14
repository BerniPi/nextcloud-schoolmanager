export type UserRole = 'teacher' | 'student';

export interface AppConfig {
  userId: string;
  displayName: string;
  role: UserRole;
  isAdmin: boolean;
  teacherGroup: string;
  maxUploadMb: number;
  aiEnabled?: boolean;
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

export interface Course {
  id: number;
  teacherUid: string;
  groupId: string;
  groupDisplayName: string;
  subject: string;
  schoolYear: string;
  studentCount: number;
  studentUids?: string[];
  aiPrompt?: string | null;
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
  teacherGroup: string;
  maxUploadMb: number;
  hasHueApiKey: boolean;
  generatedHueApiKey?: string | null;
  aiEnabled: boolean;
  aiBaseUrl: string;
  aiModel: string;
  aiSystemPrompt: string;
  hasAiApiKey: boolean;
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
  totalActive: number;
  errors: string[];
}
