import type { ParticipationValue } from '../types';

export interface ParticipationHintPreset {
  label: string;
  defaultValue: ParticipationValue;
}

export const PARTICIPATION_HINTS: readonly ParticipationHintPreset[] = [
  { label: 'Heft vergessen', defaultValue: 'minus' },
  { label: 'Buch vergessen', defaultValue: 'minus' },
  { label: 'Schwätzen', defaultValue: 'minus' },
  { label: 'Unaufmerksam', defaultValue: 'minus' },
  { label: 'Material fehlt', defaultValue: 'minus' },
  { label: 'Stört Unterricht', defaultValue: 'minus' },
  { label: 'Sehr aktiv', defaultValue: 'plus' },
  { label: 'Gute Mitarbeit', defaultValue: 'plus' },
  { label: 'Hilfsbereit', defaultValue: 'plus' },
] as const;

function splitCommentTokens(comment: string): string[] {
  return comment
    .split(',')
    .map((part) => part.trim())
    .filter((part) => part.length > 0);
}

/**
 * Checks whether a comma-separated hint is already present in the comment (case-insensitive).
 */
export function hasHintInComment(comment: string, hint: string): boolean {
  const needle = hint.trim().toLowerCase();
  if (!needle) return false;
  return splitCommentTokens(comment).some((token) => token.toLowerCase() === needle);
}

/**
 * Toggles a predefined hint in a comma-separated comment string while preserving free text.
 */
export function toggleHintInComment(comment: string, hint: string): string {
  const trimmedHint = hint.trim();
  if (!trimmedHint) return comment.trim();

  const needle = trimmedHint.toLowerCase();
  const tokens = splitCommentTokens(comment);
  const exists = tokens.some((token) => token.toLowerCase() === needle);

  const next = exists
    ? tokens.filter((token) => token.toLowerCase() !== needle)
    : [...tokens, trimmedHint];

  return next.join(', ');
}
