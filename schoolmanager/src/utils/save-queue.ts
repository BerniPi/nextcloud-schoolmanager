import { reactive } from 'vue';

interface SaveError {
  message: string;
  /** Missing for invalid input, which only the user can fix. */
  retry?: () => Promise<void>;
}

/**
 * Runs automatic saves strictly one after another, so that responses can never
 * arrive out of order and overwrite newer data. Errors are kept per key (e.g.
 * student) until that key is saved successfully or cleared.
 */
export function createSaveQueue() {
  const state = reactive({ pending: 0, saved: false, errors: new Map<string, SaveError>() });
  let chain: Promise<void> = Promise.resolve();
  let generation = 0;

  function enqueue(key: string, save: () => Promise<void>): Promise<void> {
    const started = generation;
    state.pending++;
    chain = chain.then(async () => {
      try {
        await save();
        if (started === generation) {
          state.errors.delete(key);
          state.saved = true;
        }
      } catch (e) {
        if (started === generation) {
          state.errors.set(key, { message: e instanceof Error ? e.message : 'Speichern fehlgeschlagen.', retry: save });
        }
      } finally {
        state.pending--;
      }
    });
    return chain;
  }

  return {
    state,
    enqueue,
    /** Marks invalid input that was not sent. */
    fail(key: string, message: string) {
      state.errors.set(key, { message });
    },
    clear(key: string) {
      state.errors.delete(key);
    },
    /** Waits for all running saves; call before loading or leaving a view. */
    async idle() {
      while (state.pending > 0) await chain;
    },
    retryFailed() {
      for (const [key, error] of [...state.errors]) {
        if (error.retry) void enqueue(key, error.retry);
      }
    },
    /** Forgets errors, e.g. after switching to another course. */
    reset() {
      generation++;
      state.errors.clear();
      state.saved = false;
    },
  };
}

export type SaveQueue = ReturnType<typeof createSaveQueue>;

/** True if a number/date input contains something the browser cannot parse (its value is then ''). */
export function hasBadInput(event?: Event): boolean {
  return event?.target instanceof HTMLInputElement && event.target.validity.badInput;
}
