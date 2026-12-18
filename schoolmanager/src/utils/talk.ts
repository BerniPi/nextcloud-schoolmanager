import { api, getRequestToken } from '../api/client';
import type { Course } from '../types';

export interface CourseTalkResult {
  token: string;
  url: string;
  created: boolean;
  addedCount: number;
  unlinkedStudentCount: number;
  course: Course | null;
}

export interface PrivateTalkResult {
  token: string;
  url: string;
}

interface OcsResponse<T> {
  ocs?: {
    meta?: {
      status?: string;
      statuscode?: number;
      message?: string;
    };
    data?: T;
  };
}

interface TalkRoomData {
  token?: string;
}

interface TalkParticipantData {
  actorType?: string;
  actorId?: string;
}

class OcsRequestError extends Error {
  constructor(
    message: string,
    public readonly status: number,
  ) {
    super(message);
    this.name = 'OcsRequestError';
  }
}

export function ocsUrl(path: string): string {
  const clean = path.startsWith('/') ? path : `/${path}`;
  const rawRoot =
    typeof window !== 'undefined'
      ? (window.OC?.getRootPath?.() ?? window.OC?.webroot ?? '')
      : '';
  const root = rawRoot.replace(/\/+$/, '');
  return `${root}/ocs/v2.php${clean}`;
}

export function talkRoomUrl(token: string): string {
  const encoded = encodeURIComponent(token);
  if (typeof window !== 'undefined' && window.OC?.generateUrl) {
    return window.OC.generateUrl(`/call/${encoded}`);
  }
  return `/index.php/call/${encoded}`;
}

async function ocsTalkRequest<T>(path: string, init: RequestInit = {}): Promise<T> {
  const headers = new Headers(init.headers);
  headers.set('OCS-APIRequest', 'true');
  headers.set('Accept', 'application/json');
  const token = getRequestToken();
  if (token) {
    headers.set('requesttoken', token);
  }
  if (init.body && !(init.body instanceof FormData) && !headers.has('Content-Type')) {
    headers.set('Content-Type', 'application/json');
  }

  const res = await fetch(ocsUrl(path), {
    ...init,
    headers,
    credentials: 'same-origin',
  });

  const payload = (await res.json().catch(() => ({}))) as OcsResponse<T>;
  const metaMsg = payload.ocs?.meta?.message;
  if (!res.ok) {
    throw new OcsRequestError(metaMsg || `Nextcloud Talk Fehler (${res.status})`, res.status);
  }
  if (payload.ocs?.data === undefined) {
    throw new OcsRequestError(metaMsg || 'Unerwartete Antwort von Nextcloud Talk.', res.status);
  }
  return payload.ocs.data;
}

async function addParticipantsInBatches(token: string, ncUids: string[]): Promise<number> {
  const batchSize = 5;
  let added = 0;
  for (let i = 0; i < ncUids.length; i += batchSize) {
    const batch = ncUids.slice(i, i + batchSize);
    const results = await Promise.allSettled(
      batch.map((ncUid) =>
        ocsTalkRequest<unknown>(`/apps/spreed/api/v4/room/${encodeURIComponent(token)}/participants?format=json`, {
          method: 'POST',
          body: JSON.stringify({ newParticipant: ncUid, source: 'users' }),
        }),
      ),
    );
    for (const r of results) {
      if (r.status === 'fulfilled') {
        added++;
      }
    }
  }
  return added;
}

/**
 * Öffnet die Talk-Gruppe des Unterrichts oder legt sie beim ersten Mal an.
 * Fehlende bzw. neu verknüpfte Schüler und Co-Lehrkräfte werden nachgetragen.
 */
export async function openOrCreateCourseTalkRoom(
  courseId: number,
  isOwner: boolean,
): Promise<CourseTalkResult> {
  const info = await api.getCourseTalkParticipants(courseId);
  const allNcUids = info.participants.map((p) => p.ncUid);

  if (info.talkRoomToken) {
    const existingToken = info.talkRoomToken;
    try {
      await ocsTalkRequest<TalkRoomData>(
        `/apps/spreed/api/v4/room/${encodeURIComponent(existingToken)}?format=json`,
      );
      const currentParticipants = await ocsTalkRequest<TalkParticipantData[]>(
        `/apps/spreed/api/v4/room/${encodeURIComponent(existingToken)}/participants?format=json`,
      );
      const existingUserIds = new Set(
        currentParticipants
          .filter((p) => p.actorType === 'users' && typeof p.actorId === 'string')
          .map((p) => p.actorId as string),
      );
      const missing = allNcUids.filter((uid) => !existingUserIds.has(uid));
      const addedCount = missing.length > 0 ? await addParticipantsInBatches(existingToken, missing) : 0;
      return {
        token: existingToken,
        url: talkRoomUrl(existingToken),
        created: false,
        addedCount,
        unlinkedStudentCount: info.unlinkedStudentCount,
        course: null,
      };
    } catch (e) {
      if (e instanceof OcsRequestError && (e.status === 403 || e.status === 404)) {
        if (!isOwner) {
          throw new Error(
            'Die Talk-Gruppe dieses Unterrichts existiert bereits, du bist dort aber noch nicht Mitglied. Bitte die leitende Lehrkraft, einmal auf „Talk-Gruppe“ zu klicken.',
          );
        }
        // Leitende Lehrkraft: Raum wurde vermutlich in Talk gelöscht → neu anlegen.
      } else {
        throw e;
      }
    }
  }

  const createdRoom = await ocsTalkRequest<TalkRoomData>('/apps/spreed/api/v4/room?format=json', {
    method: 'POST',
    body: JSON.stringify({
      roomType: 2,
      roomName: info.roomName,
    }),
  });
  const newToken = createdRoom.token?.trim() ?? '';
  if (!newToken) {
    throw new Error('Nextcloud Talk hat kein Raum-Token zurückgegeben.');
  }

  const saved = await api.updateCourseTalkRoom(courseId, newToken);
  const addedCount = allNcUids.length > 0 ? await addParticipantsInBatches(newToken, allNcUids) : 0;

  return {
    token: newToken,
    url: talkRoomUrl(newToken),
    created: true,
    addedCount,
    unlinkedStudentCount: info.unlinkedStudentCount,
    course: saved.course,
  };
}

/**
 * Öffnet oder erstellt eine 1:1-Konversation mit einem Nextcloud-Benutzer.
 */
export async function openPrivateTalkChat(ncUid: string): Promise<PrivateTalkResult> {
  const room = await ocsTalkRequest<TalkRoomData>('/apps/spreed/api/v4/room?format=json', {
    method: 'POST',
    body: JSON.stringify({
      roomType: 1,
      invite: ncUid,
    }),
  });
  const token = room.token?.trim() ?? '';
  if (!token) {
    throw new Error('Nextcloud Talk hat keinen Chat-Raum zurückgegeben.');
  }
  return {
    token,
    url: talkRoomUrl(token),
  };
}

/**
 * Navigiert ein synchron vorab geöffnetes Browser-Tab zur Ziel-URL.
 */
export function openTabOrFallback(popup: Window | null, url: string): boolean {
  if (!popup || popup.closed) {
    return false;
  }
  try {
    popup.location.href = url;
    return true;
  } catch {
    return false;
  }
}
