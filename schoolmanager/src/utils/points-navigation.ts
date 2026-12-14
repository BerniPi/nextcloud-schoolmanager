/**
 * Spreadsheet-like navigation between the points inputs of a student table:
 * Enter / arrow down = next student, Shift+Enter / arrow up = previous one.
 * Arrow keys would otherwise silently change the number in the input.
 */
export function pointsNavigationStep(event: KeyboardEvent): 1 | -1 | null {
  if (event.key === 'Enter') return event.shiftKey ? -1 : 1;
  if (event.key === 'ArrowDown') return 1;
  if (event.key === 'ArrowUp') return -1;
  return null;
}

/** Focuses the neighbouring enabled `input[data-points]` of the same table; false at its end. */
export function focusNeighbourPoints(current: HTMLInputElement, step: 1 | -1): boolean {
  const inputs = Array.from(
    current.closest('tbody')?.querySelectorAll<HTMLInputElement>('input[data-points]:not(:disabled)') ?? [],
  );
  const target = inputs[inputs.indexOf(current) + step];
  if (!target) return false;
  target.focus();
  target.select();
  return true;
}
