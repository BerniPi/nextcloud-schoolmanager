import type { HueRound, StudentSubmission } from '../types';

export const HUE_MAX_POINTS = 2;
export const LATE_GRACE_MS = 24 * 60 * 60 * 1000;

export const ALLOWED_EXTENSIONS = [
  '.pdf',
  '.png',
  '.jpg',
  '.jpeg',
  '.webp',
  '.gif',
  '.docx',
  '.odt',
  '.txt',
];

export type StudentRoundStatus = 'graded' | 'late' | 'submitted' | 'overdue' | 'open';

/**
 * Computes deadline timestamp in ms from YYYY-MM-DD and optional HH:MM (default 23:59).
 */
export function deadlineMs(dueDate: string, dueTime?: string | null): number {
  const [y, m, d] = dueDate.split('-').map(Number);
  const [hh, mm] = (dueTime || '23:59').split(':').map(Number);
  return new Date(y, (m || 1) - 1, d || 1, hh ?? 23, mm ?? 59, 0, 0).getTime();
}

/**
 * Strict > 24h after deadline counts as late (exact 24h is still on time).
 */
export function isSubmissionLate(
  uploadedAtMs: number | null,
  dueDate: string,
  dueTime?: string | null,
): boolean {
  if (uploadedAtMs === null) return false;
  return uploadedAtMs > deadlineMs(dueDate, dueTime) + LATE_GRACE_MS;
}

export function getStudentRoundStatus(
  round: Pick<HueRound, 'dueDate' | 'dueTime' | 'mySubmission'>,
  nowMs: number = Date.now(),
): StudentRoundStatus {
  const sub: StudentSubmission | null | undefined = round.mySubmission;
  if (sub && (sub.returnedAt != null || sub.grade !== null)) return 'graded';
  if (sub && sub.fileName !== null) {
    return sub.late ? 'late' : 'submitted';
  }
  if (nowMs > deadlineMs(round.dueDate, round.dueTime)) {
    return 'overdue';
  }
  return 'open';
}

export function formatDueDate(dueDate: string, dueTime?: string | null): string {
  const [y, m, d] = dueDate.split('-');
  if (!y || !m || !d) return dueDate;
  const timePart = dueTime || '23:59';
  return `${d}.${m}.${y}, ${timePart} Uhr`;
}

export function formatTimestamp(ms: number | null | undefined): string {
  if (!ms) return '–';
  return new Intl.DateTimeFormat('de-AT', {
    dateStyle: 'medium',
    timeStyle: 'short',
  }).format(new Date(ms));
}

export function formatFileSize(bytes: number | null | undefined): string {
  if (!bytes || bytes <= 0) return '';
  if (bytes < 1024) return `${bytes} B`;
  if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
  return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
}

export function isAllowedFileName(name: string): boolean {
  const lower = name.toLowerCase();
  return ALLOWED_EXTENSIONS.some((ext) => lower.endsWith(ext));
}

export function validateUploadFile(file: { name: string; size: number }, maxUploadMb: number): string | null {
  if (!isAllowedFileName(file.name)) {
    return 'Dateityp nicht erlaubt. Erlaubt: PDF, Bilder (PNG, JPG, WEBP, GIF), DOCX, ODT, TXT.';
  }
  if (file.size <= 0) {
    return 'Die ausgewählte Datei ist leer.';
  }
  if (file.size > maxUploadMb * 1024 * 1024) {
    return `Die Datei ist größer als ${maxUploadMb} MB.`;
  }
  return null;
}

export function isUploadLocked(
  round: Pick<HueRound, 'dueDate' | 'dueTime' | 'allowLate'>,
  nowMs: number = Date.now(),
): boolean {
  if (round.allowLate !== false) return false;
  return nowMs > deadlineMs(round.dueDate, round.dueTime);
}

export function isImageFileName(name: string): boolean {
  return /\.(png|jpe?g|webp|gif)$/i.test(name);
}

export function isPdfFileName(name: string): boolean {
  return /\.pdf$/i.test(name);
}

export function isTextFileName(name: string): boolean {
  return /\.txt$/i.test(name);
}

export function formatDeadlineDelta(
  uploadedAtMs: number | null | undefined,
  dueDate: string,
  dueTime?: string | null,
): string {
  if (!uploadedAtMs) return '';
  const diffMs = uploadedAtMs - deadlineMs(dueDate, dueTime);
  const absMins = Math.round(Math.abs(diffMs) / 60000);
  if (absMins < 60) {
    return diffMs <= 0 ? `${absMins} Min. vor Frist` : `${absMins} Min. nach Frist`;
  }
  const absHours = Math.round(absMins / 60);
  if (absHours < 48) {
    return diffMs <= 0 ? `${absHours} Std. vor Frist` : `${absHours} Std. nach Frist`;
  }
  const absDays = Math.round(absHours / 24);
  return diffMs <= 0 ? `${absDays} Tage vor Frist` : `${absDays} Tage nach Frist`;
}

export function isDeadlineInPast(
  dueDate: string,
  dueTime?: string | null,
  nowMs: number = Date.now(),
): boolean {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(dueDate)) return false;
  return deadlineMs(dueDate, dueTime) < nowMs;
}

export function todayIsoDate(now: Date = new Date()): string {
  const y = now.getFullYear();
  const m = String(now.getMonth() + 1).padStart(2, '0');
  const d = String(now.getDate()).padStart(2, '0');
  return `${y}-${m}-${d}`;
}
