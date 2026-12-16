import { describe, expect, it } from 'vitest';
import {
  PARTICIPATION_HINTS,
  hasHintInComment,
  toggleHintInComment,
} from './participation-hints';

describe('participation-hints', () => {
  it('contains standard negative and positive hints', () => {
    const labels = PARTICIPATION_HINTS.map((h) => h.label);
    expect(labels).toContain('Heft vergessen');
    expect(labels).toContain('Schwätzen');
    expect(labels).toContain('Sehr aktiv');
  });

  it('adds a hint to an empty comment', () => {
    expect(toggleHintInComment('', 'Heft vergessen')).toBe('Heft vergessen');
    expect(hasHintInComment('Heft vergessen', 'Heft vergessen')).toBe(true);
  });

  it('appends and removes hints while preserving free text', () => {
    const added = toggleHintInComment('Reihe 2', 'Schwätzen');
    expect(added).toBe('Reihe 2, Schwätzen');
    expect(hasHintInComment(added, 'schwätzen')).toBe(true);

    const addedSecond = toggleHintInComment(added, 'Heft vergessen');
    expect(addedSecond).toBe('Reihe 2, Schwätzen, Heft vergessen');

    const removed = toggleHintInComment(addedSecond, 'SCHWÄTZEN');
    expect(removed).toBe('Reihe 2, Heft vergessen');
    expect(hasHintInComment(removed, 'Schwätzen')).toBe(false);
    expect(hasHintInComment(removed, 'Heft vergessen')).toBe(true);
  });
});
