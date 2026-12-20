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

/** Returned as "not done": the student may still hand it in, as long as late uploads are allowed. */
export function canResubmitNotDone(
  round: Pick<HueRound, 'dueDate' | 'dueTime' | 'allowLate' | 'mySubmission'>,
  nowMs: number = Date.now(),
): boolean {
  return round.mySubmission?.notDone === true && !isUploadLocked(round, nowMs);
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

/**
 * Parses page specifications like "45", "45-47", or "45, 48-49" into sorted unique 1-based page numbers.
 */
export function parsePageNumbers(
  spec: string | null | undefined,
  maxPage: number,
  maxCount = 4,
): number[] {
  if (maxPage <= 0 || maxCount <= 0) return [];
  const raw = (spec ?? '').trim();
  if (!raw) {
    const out: number[] = [];
    for (let p = 1; p <= Math.min(maxPage, maxCount); p++) out.push(p);
    return out;
  }

  const seen = new Set<number>();
  const parts = raw.split(/[;,]+/);
  for (const part of parts) {
    const token = part.trim();
    if (!token) continue;
    const rangeMatch = /^(\d+)\s*[-–]\s*(\d+)$/.exec(token);
    if (rangeMatch) {
      let start = Number(rangeMatch[1]);
      let end = Number(rangeMatch[2]);
      if (start > end) [start, end] = [end, start];
      for (let p = Math.max(1, start); p <= Math.min(maxPage, end); p++) {
        seen.add(p);
        if (seen.size >= maxCount) break;
      }
    } else if (/^\d+$/.test(token)) {
      const p = Number(token);
      if (p >= 1 && p <= maxPage) {
        seen.add(p);
      }
    }
    if (seen.size >= maxCount) break;
  }

  return Array.from(seen).sort((a, b) => a - b);
}

const SEARCH_STOP_WORDS = new Set([
  'hausübung',
  'hausuebung',
  'aufgabe',
  'aufgaben',
  'buch',
  'seite',
  'seiten',
  'nummer',
  'beispiel',
  'beispiele',
  'übung',
  'uebung',
  'bitte',
  'alles',
  'fertig',
  'machen',
  'bis',
  'und',
  'oder',
  'mit',
  'für',
  'fuer',
  'vom',
  'zum',
  'zur',
  'der',
  'die',
  'das',
  'den',
  'dem',
  'des',
  'ein',
  'eine',
  'einer',
  'eines',
  'auch',
  'noch',
  'nicht',
]);

export function extractMaterialSearchTerms(
  title: string,
  description?: string | null,
): { exerciseNumbers: string[]; keywords: string[] } {
  const combined = `${title || ''}\n${description || ''}`;
  // Strip dates like 17.12.2026 or 17.12. so day/month/year aren't mistaken for exercise numbers
  const withoutDates = combined.replace(/\b\d{1,2}\.\d{1,2}\.(?:\d{2,4})?\b/g, ' ');

  const exerciseSet = new Set<string>();
  const numRegex = /\b(\d{2,5})([a-zA-Z]{0,2})\b/g;
  let match: RegExpExecArray | null;
  while ((match = numRegex.exec(withoutDates)) !== null) {
    const baseNum = match[1];
    const sub = match[2].toLowerCase();
    const asInt = Number(baseNum);
    // Skip plausible standalone calendar years (e.g. 2024..2035)
    if (baseNum.length === 4 && asInt >= 2020 && asInt <= 2040 && !sub) {
      continue;
    }
    exerciseSet.add(baseNum);
    if (sub) {
      exerciseSet.add(`${baseNum}${sub}`);
    }
  }

  const keywordSet = new Set<string>();
  const wordRegex = /[a-zA-ZäöüÄÖÜß]{4,}/g;
  while ((match = wordRegex.exec(withoutDates)) !== null) {
    const w = match[0].toLowerCase();
    if (!SEARCH_STOP_WORDS.has(w)) {
      keywordSet.add(w);
    }
  }

  return {
    exerciseNumbers: Array.from(exerciseSet),
    keywords: Array.from(keywordSet).slice(0, 12),
  };
}

export function rankMaterialPages(
  pageTexts: string[],
  query: { exerciseNumbers: string[]; keywords: string[] },
  maxPages = 4,
): number[] {
  if (pageTexts.length === 0 || maxPages <= 0) return [];
  if (query.exerciseNumbers.length === 0 && query.keywords.length === 0) return [];

  const scored: Array<{ page: number; score: number }> = [];
  for (let i = 0; i < pageTexts.length; i++) {
    const raw = pageTexts[i] || '';
    if (!raw.trim()) continue;
    const lower = raw.toLowerCase();

    let score = 0;
    for (const num of query.exerciseNumbers) {
      const escaped = num.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
      if (new RegExp(`\\b${escaped}\\b`, 'i').test(raw)) {
        score += num.length >= 3 ? 10 : 5;
      }
    }
    for (const kw of query.keywords) {
      if (lower.includes(kw)) {
        score += 3;
      }
    }

    if (score <= 0) continue;

    // Down-weight table-of-contents / index pages
    if (lower.includes('inhaltsverzeichnis') || /\.{5,}/.test(raw)) {
      score *= 0.25;
    }

    scored.push({ page: i + 1, score });
  }

  scored.sort((a, b) => (b.score !== a.score ? b.score - a.score : a.page - b.page));
  return scored
    .slice(0, maxPages)
    .map((s) => s.page)
    .sort((a, b) => a - b);
}
