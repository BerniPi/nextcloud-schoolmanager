<script setup lang="ts">
import { ref } from 'vue';
import { api } from '../../api/client';
import { formatDateDe, formatNumber } from '../../utils/grades';
import { openPrivateTalkChat, openTabOrFallback } from '../../utils/talk';
import type { Course, StudentCourseInfo } from '../../types';

const props = defineProps<{
  talkEnabled?: boolean;
}>();

const show = ref(false);
const loading = ref(false);
const error = ref<string | null>(null);
const talkBusy = ref(false);
const talkError = ref<string | null>(null);
const fallbackTalkUrl = ref<string | null>(null);
const courseRef = ref<Course | null>(null);
const fallbackName = ref('');
const info = ref<StudentCourseInfo | null>(null);

async function open(course: Course, studentUid: string, displayName?: string) {
  courseRef.value = course;
  fallbackName.value = displayName || studentUid;
  info.value = null;
  error.value = null;
  talkError.value = null;
  fallbackTalkUrl.value = null;
  show.value = true;
  loading.value = true;

  try {
    const res = await api.getCourseStudentInfo(course.id, studentUid);
    info.value = res.student;
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Schülerinfo konnte nicht geladen werden.';
  } finally {
    loading.value = false;
  }
}

async function startPrivateChat() {
  const ncUid = info.value?.ncUid;
  if (!ncUid || talkBusy.value) return;
  talkBusy.value = true;
  talkError.value = null;
  fallbackTalkUrl.value = null;

  const popup = window.open('about:blank', '_blank');
  if (popup) {
    try {
      popup.opener = null;
    } catch {
      // Cross-origin opener assignment may be blocked
    }
  }

  try {
    const res = await openPrivateTalkChat(ncUid);
    if (!openTabOrFallback(popup, res.url)) {
      fallbackTalkUrl.value = res.url;
    }
  } catch (e) {
    if (popup && !popup.closed) {
      popup.close();
    }
    talkError.value = e instanceof Error ? e.message : 'Privat-Chat konnte nicht geöffnet werden.';
  } finally {
    talkBusy.value = false;
  }
}

defineExpose({ open });
</script>

<template>
  <div v-if="show" class="sm-modal-backdrop" @click.self="show = false">
    <div class="sm-modal" style="max-width: 520px">
      <h2>{{ info?.displayName || fallbackName }}</h2>
      <div v-if="courseRef" class="sm-muted" style="margin: -6px 0 12px; font-size: 13px">
        {{ courseRef.groupDisplayName }} · {{ courseRef.subject }}
      </div>

      <div v-if="loading" class="sm-muted">Lade Schülerdaten …</div>
      <div v-else-if="error" class="sm-alert sm-alert-error">{{ error }}</div>

      <template v-else-if="info">
        <div class="sm-info-grid">
          <div class="sm-info-stat">
            <span class="sm-muted">Klasse</span>
            <strong>{{ info.className || '–' }}</strong>
          </div>
          <div class="sm-info-stat">
            <span class="sm-muted">E-Mail</span>
            <a v-if="info.email" :href="`mailto:${info.email}`">{{ info.email }}</a>
            <span v-else class="sm-muted">–</span>
          </div>
          <div class="sm-info-stat">
            <span class="sm-muted">Nextcloud-Konto</span>
            <span v-if="info.linked && info.ncUid">
              <span class="sm-badge sm-badge-submitted">Verknüpft</span>
              <span class="sm-muted" style="display: block; margin-top: 4px; font-size: 12px">{{ info.ncUid }}</span>
            </span>
            <span v-else class="sm-badge sm-badge-late">Noch nicht verknüpft</span>
          </div>
        </div>

        <div class="sm-info-grid" style="margin-top: 10px">
          <div class="sm-info-stat">
            <span class="sm-muted">Notenvorschlag</span>
            <strong v-if="info.suggestedGrade !== null">
              Note {{ info.suggestedGrade }}
              <span v-if="info.weightedAverage !== null" class="sm-muted" style="font-weight: 400; font-size: 12px">
                (Ø {{ formatNumber(info.weightedAverage, 2) }})
              </span>
            </strong>
            <span v-else class="sm-muted">–</span>
          </div>
          <div class="sm-info-stat">
            <span class="sm-muted">Endnote</span>
            <strong v-if="info.finalGrade !== null">
              Note {{ info.finalGrade }}
              <span v-if="info.finalGradeSemester" class="sm-muted" style="font-weight: 400; font-size: 12px">
                ({{ info.finalGradeSemester }}. Sem.)
              </span>
            </strong>
            <span v-else class="sm-muted">–</span>
          </div>
          <div class="sm-info-stat">
            <span class="sm-muted">Hausübungen ({{ info.homework.totalRounds }})</span>
            <span>
              {{ info.homework.doneCount }} erledigt · {{ info.homework.openCount }} offen ·
              {{ info.homework.missingCount }} fehlt
            </span>
          </div>
        </div>

        <div
          v-if="info.hasActiveEarlyWarning || info.earlyWarningSuggested || info.parentNotice"
          class="sm-flex-gap"
          style="margin-top: 10px"
        >
          <span v-if="info.hasActiveEarlyWarning" class="sm-badge sm-badge-missing">Frühwarnung aktiv</span>
          <span v-else-if="info.earlyWarningSuggested" class="sm-badge sm-badge-late">Frühwarnung empfohlen</span>
          <span v-if="info.parentNotice" class="sm-badge sm-badge-late">Eltern-Hinweis (HÜ)</span>
        </div>

        <!-- BGBB_Admin: Stammdaten & Elternkontakte -->
        <div v-if="info.bgbbAdminError" class="sm-muted" style="margin-top: 12px; font-size: 12px">
          BGBB_Admin nicht erreichbar: {{ info.bgbbAdminError }}
        </div>
        <div v-else-if="info.bgbbAdmin" style="margin-top: 14px; padding-top: 12px; border-top: 1px solid var(--sm-border)">
          <div class="sm-row-between" style="margin-bottom: 8px">
            <strong style="font-size: 13px">Kontaktdaten &amp; Erziehungsberechtigte (BGBB_Admin)</strong>
            <span v-if="info.bgbbAdmin.birthDate || info.bgbbAdmin.religion" class="sm-muted" style="font-size: 12px">
              <template v-if="info.bgbbAdmin.birthDate">Geb. {{ formatDateDe(info.bgbbAdmin.birthDate) }}</template>
              <template v-if="info.bgbbAdmin.birthDate && info.bgbbAdmin.religion"> · </template>
              <template v-if="info.bgbbAdmin.religion">{{ info.bgbbAdmin.religion }}</template>
            </span>
          </div>
          <div v-if="info.bgbbAdmin.contacts.length === 0" class="sm-muted" style="font-size: 12px">
            Keine Kontaktdaten in BGBB_Admin hinterlegt.
          </div>
          <div v-else style="display: flex; flex-direction: column; gap: 8px">
            <div
              v-for="(c, idx) in info.bgbbAdmin.contacts"
              :key="idx"
              class="sm-info-stat"
              style="padding: 8px 10px"
            >
              <div class="sm-row-between" style="gap: 6px; flex-wrap: wrap">
                <strong>{{ c.name || c.adressart }}</strong>
                <div class="sm-flex-gap" style="gap: 4px">
                  <span class="sm-badge sm-badge-open">{{ c.adressart }}</span>
                  <span v-if="c.erziehungsberechtigt && c.erziehungsberechtigt !== '0'" class="sm-badge sm-badge-graded">
                    Erziehungsberechtigt
                  </span>
                  <span v-if="c.hauptwohnsitz && c.hauptwohnsitz !== '0'" class="sm-badge sm-badge-submitted">
                    Hauptwohnsitz
                  </span>
                </div>
              </div>
              <div v-if="c.adresse" class="sm-muted" style="font-size: 12px">{{ c.adresse }}</div>
              <div v-if="c.emails.length > 0" style="font-size: 12px">
                <template v-for="(em, eIdx) in c.emails" :key="em">
                  <a :href="`mailto:${em}`">{{ em }}</a><span v-if="eIdx < c.emails.length - 1">, </span>
                </template>
              </div>
              <div v-if="c.telefon.length > 0" style="font-size: 12px">
                <template v-for="(tel, tIdx) in c.telefon" :key="tel">
                  <a :href="`tel:${tel}`">{{ tel }}</a><span v-if="tIdx < c.telefon.length - 1">, </span>
                </template>
              </div>
            </div>
          </div>
        </div>

        <div v-if="talkError" class="sm-alert sm-alert-error" style="margin-top: 12px; padding: 8px 10px; font-size: 13px">
          {{ talkError }}
        </div>
        <div v-if="fallbackTalkUrl" class="sm-alert sm-alert-success" style="margin-top: 12px; padding: 8px 10px; font-size: 13px">
          Popup blockiert –
          <a :href="fallbackTalkUrl" target="_blank" rel="noopener noreferrer">Privat-Chat in Talk öffnen</a>
        </div>
        <p v-if="talkEnabled && (!info.linked || !info.ncUid)" class="sm-muted" style="margin: 12px 0 0; font-size: 12px">
          Privat-Chat ist erst verfügbar, wenn der Schüler sich einmal in Nextcloud angemeldet hat.
        </p>
      </template>

      <div class="sm-flex-gap" style="justify-content: flex-end; margin-top: 16px">
        <button
          v-if="talkEnabled && info"
          type="button"
          class="sm-btn sm-btn-primary"
          :disabled="!info.linked || !info.ncUid || talkBusy"
          @click="startPrivateChat"
        >
          {{ talkBusy ? 'Öffne Talk …' : 'Privat-Chat in Talk' }}
        </button>
        <button type="button" class="sm-btn" @click="show = false">Schließen</button>
      </div>
    </div>
  </div>
</template>
