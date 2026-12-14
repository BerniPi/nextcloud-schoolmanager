import { describe, expect, it } from 'vitest';
import { createSaveQueue } from './save-queue';

describe('createSaveQueue', () => {
  it('runs saves one after another and waits in idle()', async () => {
    const queue = createSaveQueue();
    const log: string[] = [];
    void queue.enqueue('a', async () => {
      await new Promise((r) => setTimeout(r, 20));
      log.push('a');
    });
    void queue.enqueue('b', async () => {
      log.push('b');
    });
    expect(queue.state.pending).toBe(2);
    await queue.idle();
    expect(log).toEqual(['a', 'b']);
    expect(queue.state.pending).toBe(0);
  });

  it('keeps errors per key, continues with others and retries', async () => {
    const queue = createSaveQueue();
    let broken = true;
    void queue.enqueue('a', async () => {
      if (broken) throw new Error('kaputt');
    });
    void queue.enqueue('b', async () => {});
    await queue.idle();
    expect([...queue.state.errors.keys()]).toEqual(['a']);
    broken = false;
    queue.retryFailed();
    await queue.idle();
    expect(queue.state.errors.size).toBe(0);
  });

  it('drops errors of saves started before reset()', async () => {
    const queue = createSaveQueue();
    void queue.enqueue('a', async () => {
      throw new Error('alt');
    });
    queue.reset();
    await queue.idle();
    expect(queue.state.errors.size).toBe(0);
  });
});
