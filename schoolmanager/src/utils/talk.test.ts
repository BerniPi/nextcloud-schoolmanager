import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
  ocsUrl,
  openOrCreateCourseTalkRoom,
  openPrivateTalkChat,
  talkRoomUrl,
} from './talk';

describe('talk utils', () => {
  const originalFetch = globalThis.fetch;
  const originalWindow = globalThis.window;

  beforeEach(() => {
    vi.restoreAllMocks();
    (globalThis as unknown as { window?: unknown }).window = {
      OC: {
        getRootPath: () => '/nextcloud',
        generateUrl: (p: string) => `/nextcloud/index.php${p}`,
        requestToken: 'tok-123',
      },
    };
  });

  afterEach(() => {
    globalThis.fetch = originalFetch;
    (globalThis as unknown as { window?: unknown }).window = originalWindow;
  });

  it('builds OCS and Talk room URLs using window.OC', () => {
    expect(ocsUrl('/apps/spreed/api/v4/room')).toBe('/nextcloud/ocs/v2.php/apps/spreed/api/v4/room');
    expect(talkRoomUrl('abc123')).toBe('/nextcloud/index.php/call/abc123');
  });

  it('creates a new course Talk room, saves token, and adds participants in batches', async () => {
    const fetchMock = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = String(input);
      if (url.endsWith('/api/v1/courses/7/talk-participants')) {
        return new Response(
          JSON.stringify({
            talkRoomToken: null,
            roomName: '7A · Mathematik (2026/27)',
            participants: [
              { ncUid: 's1', role: 'student' },
              { ncUid: 's2', role: 'student' },
              { ncUid: 's3', role: 'student' },
              { ncUid: 's4', role: 'student' },
              { ncUid: 's5', role: 'student' },
              { ncUid: 'co1', role: 'teacher' },
            ],
            unlinkedStudentCount: 1,
            totalStudentCount: 6,
          }),
          { status: 200 },
        );
      }
      if (url.endsWith('/ocs/v2.php/apps/spreed/api/v4/room?format=json') && init?.method === 'POST') {
        return new Response(JSON.stringify({ ocs: { data: { token: 'room99' } } }), { status: 201 });
      }
      if (url.endsWith('/api/v1/courses/7/talk-room') && init?.method === 'PUT') {
        return new Response(JSON.stringify({ course: { id: 7, talkRoomToken: 'room99' } }), { status: 200 });
      }
      if (url.includes('/ocs/v2.php/apps/spreed/api/v4/room/room99/participants')) {
        return new Response(JSON.stringify({ ocs: { data: {} } }), { status: 200 });
      }
      return new Response('{}', { status: 404 });
    });
    globalThis.fetch = fetchMock as unknown as typeof fetch;

    const result = await openOrCreateCourseTalkRoom(7, true);
    expect(result.created).toBe(true);
    expect(result.token).toBe('room99');
    expect(result.url).toBe('/nextcloud/index.php/call/room99');
    expect(result.addedCount).toBe(6);
    expect(result.unlinkedStudentCount).toBe(1);
    expect(result.course?.talkRoomToken).toBe('room99');
  });

  it('syncs only missing participants when room already exists', async () => {
    const addedParticipants: string[] = [];
    const fetchMock = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = String(input);
      if (url.endsWith('/api/v1/courses/7/talk-participants')) {
        return new Response(
          JSON.stringify({
            talkRoomToken: 'existing1',
            roomName: '7A · Mathematik',
            participants: [
              { ncUid: 's1', role: 'student' },
              { ncUid: 's2', role: 'student' },
            ],
            unlinkedStudentCount: 0,
            totalStudentCount: 2,
          }),
          { status: 200 },
        );
      }
      if (url.endsWith('/room/existing1?format=json')) {
        return new Response(JSON.stringify({ ocs: { data: { token: 'existing1' } } }), { status: 200 });
      }
      if (url.endsWith('/room/existing1/participants?format=json') && (!init?.method || init.method === 'GET')) {
        return new Response(
          JSON.stringify({ ocs: { data: [{ actorType: 'users', actorId: 's1' }] } }),
          { status: 200 },
        );
      }
      if (url.endsWith('/room/existing1/participants?format=json') && init?.method === 'POST') {
        const body = JSON.parse(String(init.body)) as { newParticipant: string };
        addedParticipants.push(body.newParticipant);
        return new Response(JSON.stringify({ ocs: { data: {} } }), { status: 200 });
      }
      return new Response('{}', { status: 404 });
    });
    globalThis.fetch = fetchMock as unknown as typeof fetch;

    const result = await openOrCreateCourseTalkRoom(7, true);
    expect(result.created).toBe(false);
    expect(result.addedCount).toBe(1);
    expect(addedParticipants).toEqual(['s2']);
  });

  it('blocks co-teacher from recreating room on 404 and explains why', async () => {
    const fetchMock = vi.fn(async (input: RequestInfo | URL) => {
      const url = String(input);
      if (url.endsWith('/api/v1/courses/7/talk-participants')) {
        return new Response(
          JSON.stringify({
            talkRoomToken: 'lockedRoom',
            roomName: '7A · Mathematik',
            participants: [],
            unlinkedStudentCount: 0,
            totalStudentCount: 0,
          }),
          { status: 200 },
        );
      }
      if (url.endsWith('/room/lockedRoom?format=json')) {
        return new Response(JSON.stringify({ ocs: { meta: { message: 'Not found' } } }), { status: 404 });
      }
      return new Response('{}', { status: 500 });
    });
    globalThis.fetch = fetchMock as unknown as typeof fetch;

    await expect(openOrCreateCourseTalkRoom(7, false)).rejects.toThrow(/leitende Lehrkraft/);
  });

  it('recreates room for owner when existing room returns 404', async () => {
    const fetchMock = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = String(input);
      if (url.endsWith('/api/v1/courses/7/talk-participants')) {
        return new Response(
          JSON.stringify({
            talkRoomToken: 'deletedRoom',
            roomName: '7A · Mathematik',
            participants: [{ ncUid: 's1', role: 'student' }],
            unlinkedStudentCount: 0,
            totalStudentCount: 1,
          }),
          { status: 200 },
        );
      }
      if (url.endsWith('/room/deletedRoom?format=json')) {
        return new Response(JSON.stringify({ ocs: { meta: { message: 'Not found' } } }), { status: 404 });
      }
      if (url.endsWith('/apps/spreed/api/v4/room?format=json') && init?.method === 'POST') {
        return new Response(JSON.stringify({ ocs: { data: { token: 'recreated1' } } }), { status: 201 });
      }
      if (url.endsWith('/api/v1/courses/7/talk-room') && init?.method === 'PUT') {
        return new Response(JSON.stringify({ course: { id: 7, talkRoomToken: 'recreated1' } }), { status: 200 });
      }
      if (url.endsWith('/room/recreated1/participants?format=json')) {
        return new Response(JSON.stringify({ ocs: { data: {} } }), { status: 200 });
      }
      return new Response('{}', { status: 500 });
    });
    globalThis.fetch = fetchMock as unknown as typeof fetch;

    const result = await openOrCreateCourseTalkRoom(7, true);
    expect(result.created).toBe(true);
    expect(result.token).toBe('recreated1');
    expect(result.addedCount).toBe(1);
  });

  it('opens a 1:1 private chat via roomType 1', async () => {
    const fetchMock = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = String(input);
      if (url.endsWith('/apps/spreed/api/v4/room?format=json') && init?.method === 'POST') {
        const body = JSON.parse(String(init.body)) as { roomType: number; invite: string };
        expect(body).toEqual({ roomType: 1, invite: 'student1' });
        return new Response(JSON.stringify({ ocs: { data: { token: 'dm42' } } }), { status: 200 });
      }
      return new Response('{}', { status: 404 });
    });
    globalThis.fetch = fetchMock as unknown as typeof fetch;

    const res = await openPrivateTalkChat('student1');
    expect(res.token).toBe('dm42');
    expect(res.url).toBe('/nextcloud/index.php/call/dm42');
  });
});
