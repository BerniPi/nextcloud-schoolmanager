<script setup lang="ts">
import { computed, ref } from 'vue';
import { api } from '../api/client';
import {
  ALLOWED_EXTENSIONS,
  formatDueDate,
  formatFileSize,
  formatTimestamp,
  getStudentRoundStatus,
  validateUploadFile,
} from '../utils/hue';
import type { HueRound } from '../types';

const props = defineProps<{
  maxUploadMb: number;
}>();

const loading = ref(true);
const error = ref<string | null>(null);
const successMsg = ref<string | null>(null);
const rounds = ref<HueRound[]>([]);
const filter = ref<'open' | 'submitted' | 'graded' | 'all'>('open');
const subjectFilter = ref<string>('all');
const uploadingRoundId = ref<number | null>(null);
const draggingRoundId = ref<number | null>(null);
const sidebarOpen = ref(false);

async function loadRounds() {
  loading.value = true;
  error.value = null;
  try {
    const res = await api.getRounds();
    rounds.value = res.rounds;
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Hausübungen konnten nicht geladen werden.';
  } finally {
    loading.value = false;
  }
}

loadRounds();

const subjects = computed(() => {
  const set = new Set(rounds.value.map((r) => r.courseSubject));
  return Array.from(set).sort((a, b) => a.localeCompare(b, 'de'));
});

const counts = computed(() => {
  let open = 0;
  let submitted = 0;
  let graded = 0;
  for (const r of rounds.value) {
    const st = getStudentRoundStatus(r);
    if (st === 'graded') graded++;
    else if (st === 'submitted' || st === 'late') submitted++;
    else open++;
  }
  return { open, submitted, graded, all: rounds.value.length };
});

const filteredRounds = computed(() => {
  return rounds.value.filter((r) => {
    if (subjectFilter.value !== 'all' && r.courseSubject !== subjectFilter.value) {
      return false;
    }
    const st = getStudentRoundStatus(r);
    if (filter.value === 'open') return st === 'open' || st === 'overdue';
    if (filter.value === 'submitted') return st === 'submitted' || st === 'late';
    if (filter.value === 'graded') return st === 'graded';
    return true;
  });
});

function statusLabel(round: HueRound): string {
  const st = getStudentRoundStatus(round);
  switch (st) {
    case 'graded':
      return round.maxPoints > 0 && round.mySubmission?.grade !== null && round.mySubmission?.grade !== undefined
        ? `Bewertet (${round.mySubmission.grade}/${round.maxPoints})`
        : 'Zurückgegeben';
    case 'late':
      return 'Verspätet abgegeben';
    case 'submitted':
      return 'Abgegeben';
    case 'overdue':
      return 'Frist abgelaufen';
    default:
      return 'Offen';
  }
}

function statusClass(round: HueRound): string {
  const st = getStudentRoundStatus(round);
  if (st === 'graded') return 'sm-badge-graded';
  if (st === 'submitted') return 'sm-badge-submitted';
  if (st === 'late' || st === 'overdue') return 'sm-badge-late';
  return 'sm-badge-open';
}

async function handleFilesUpload(round: HueRound, fileList: FileList | File[] | null | undefined) {
  const files = fileList ? Array.from(fileList) : [];
  if (files.length === 0) return;
  error.value = null;
  successMsg.value = null;

  for (const file of files) {
    const validationError = validateUploadFile(file, props.maxUploadMb);
    if (validationError) {
      error.value = `${file.name}: ${validationError}`;
      return;
    }
  }

  uploadingRoundId.value = round.id;
  try {
    const res = await api.uploadSubmission(round.id, files);
    const idx = rounds.value.findIndex((r) => r.id === round.id);
    if (idx !== -1) {
      rounds.value[idx] = { ...rounds.value[idx], mySubmission: res.submission };
    }
    if (filter.value === 'open' && res.submission.grade === null) {
      filter.value = 'submitted';
    }
    successMsg.value =
      files.length === 1
        ? `Abgabe für „${round.title}“ hochgeladen.`
        : `${files.length} Dateien für „${round.title}“ hochgeladen.`;
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Upload fehlgeschlagen.';
  } finally {
    uploadingRoundId.value = null;
    draggingRoundId.value = null;
  }
}

async function removeFile(round: HueRound, fileId: number, fileName: string) {
  if (!confirm(`Datei „${fileName}“ wirklich entfernen?`)) return;
  error.value = null;
  successMsg.value = null;
  try {
    const res = await api.deleteSubmissionFile(fileId);
    const idx = rounds.value.findIndex((r) => r.id === round.id);
    if (idx !== -1) {
      rounds.value[idx] = { ...rounds.value[idx], mySubmission: res.submission };
    }
    successMsg.value = `Datei „${fileName}“ entfernt.`;
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Datei konnte nicht entfernt werden.';
  }
}

function onInputChange(round: HueRound, event: Event) {
  const input = event.target as HTMLInputElement;
  const files = input.files ? Array.from(input.files) : [];
  input.value = '';
  void handleFilesUpload(round, files);
}

function onDrop(round: HueRound, event: DragEvent) {
  event.preventDefault();
  draggingRoundId.value = null;
  void handleFilesUpload(round, event.dataTransfer?.files);
}
</script>

<template>
  <div class="sm-shell">
    <aside class="sm-sidebar" :class="{ open: sidebarOpen }">
      <div class="sm-sidebar-header">
        <span class="sm-sidebar-brand">SchoolManager</span>
        <button
          v-if="sidebarOpen"
          type="button"
          class="sm-btn sm-btn-sm"
          @click="sidebarOpen = false"
        >
          ✕
        </button>
      </div>

      <div class="sm-nav-section">
        <div class="sm-nav-section-header">
          <span class="sm-nav-section-title">Hausübungen</span>
        </div>
        <button
          type="button"
          class="sm-nav-item"
          :class="{ active: filter === 'open' }"
          @click="filter = 'open'; sidebarOpen = false"
        >
          <span class="sm-nav-item-label">Offen</span>
          <span class="sm-nav-count">{{ counts.open }}</span>
        </button>
        <button
          type="button"
          class="sm-nav-item"
          :class="{ active: filter === 'submitted' }"
          @click="filter = 'submitted'; sidebarOpen = false"
        >
          <span class="sm-nav-item-label">Abgegeben</span>
          <span class="sm-nav-count">{{ counts.submitted }}</span>
        </button>
        <button
          type="button"
          class="sm-nav-item"
          :class="{ active: filter === 'graded' }"
          @click="filter = 'graded'; sidebarOpen = false"
        >
          <span class="sm-nav-item-label">Bewertet</span>
          <span class="sm-nav-count">{{ counts.graded }}</span>
        </button>
        <button
          type="button"
          class="sm-nav-item"
          :class="{ active: filter === 'all' }"
          @click="filter = 'all'; sidebarOpen = false"
        >
          <span class="sm-nav-item-label">Alle</span>
          <span class="sm-nav-count">{{ counts.all }}</span>
        </button>
      </div>

      <div v-if="subjects.length > 0" class="sm-nav-section">
        <div class="sm-nav-section-header">
          <span class="sm-nav-section-title">Fächer</span>
        </div>
        <button
          type="button"
          class="sm-nav-item"
          :class="{ active: subjectFilter === 'all' }"
          @click="subjectFilter = 'all'; sidebarOpen = false"
        >
          <span class="sm-nav-item-label">Alle Fächer</span>
        </button>
        <button
          v-for="subj in subjects"
          :key="subj"
          type="button"
          class="sm-nav-item"
          :class="{ active: subjectFilter === subj }"
          @click="subjectFilter = subj; sidebarOpen = false"
        >
          <span class="sm-nav-item-label">{{ subj }}</span>
        </button>
      </div>
    </aside>

    <main class="sm-main">
      <div class="sm-mobile-bar">
        <button type="button" class="sm-btn sm-btn-sm" @click="sidebarOpen = !sidebarOpen">
          ☰ Filter
        </button>
        <strong>Hausübungen</strong>
      </div>

      <div v-if="error" class="sm-alert sm-alert-error">{{ error }}</div>
      <div v-if="successMsg" class="sm-alert sm-alert-success">{{ successMsg }}</div>

      <div v-if="loading" class="sm-card sm-muted">Lade Hausübungen …</div>

      <div v-else-if="filteredRounds.length === 0" class="sm-card sm-muted">
        Keine Hausübungen in dieser Ansicht.
      </div>

      <div v-for="round in filteredRounds" :key="round.id" class="sm-card">
      <div class="sm-row-between" style="margin-bottom: 8px">
        <div>
          <span class="sm-muted">{{ round.courseSubject }} · {{ round.className }}</span>
          <h3 style="margin: 2px 0 0; font-size: 17px">{{ round.title }}</h3>
        </div>
        <span class="sm-badge" :class="statusClass(round)">{{ statusLabel(round) }}</span>
      </div>

      <p class="sm-muted" style="margin: 0 0 10px">
        Frist: <strong>{{ formatDueDate(round.dueDate, round.dueTime) }}</strong>
      </p>

      <p v-if="round.description" style="margin: 0 0 12px; white-space: pre-wrap">
        {{ round.description }}
      </p>

      <div v-if="round.hasAngabe" style="margin-bottom: 12px">
        <a
          class="sm-btn sm-btn-sm"
          :href="api.angabeDownloadUrl(round.id)"
          target="_blank"
          rel="noopener"
        >
          Angabe herunterladen ({{ round.angabeFileName || 'Datei' }})
        </a>
      </div>

      <!-- Existing submission + feedback -->
      <div
        v-if="round.mySubmission?.fileName || (round.mySubmission?.files && round.mySubmission.files.length > 0)"
        style="padding: 10px 12px; border-radius: 8px; background: var(--sm-bg-hover); margin-bottom: 12px"
      >
        <div style="margin-bottom: 6px">
          <strong>Deine Abgabe:</strong>
          <span class="sm-muted" style="margin-left: 6px">
            Zuletzt hochgeladen am {{ formatTimestamp(round.mySubmission?.uploadedAt) }}
            <span v-if="round.mySubmission?.late" style="color: var(--sm-warning); font-weight: 600">
              · > 24 h nach Frist (−1 Punkt Abzug möglich)
            </span>
          </span>
        </div>

        <div
          v-if="round.mySubmission?.files && round.mySubmission.files.length > 0"
          style="display: flex; flex-direction: column; gap: 6px"
        >
          <div
            v-for="f in round.mySubmission.files"
            :key="f.id || f.fileName"
            class="sm-row-between"
            style="gap: 8px"
          >
            <div>
              <span>{{ f.fileName }}</span>
              <span v-if="f.fileSize" class="sm-muted"> ({{ formatFileSize(f.fileSize) }})</span>
            </div>
            <div class="sm-flex-gap">
              <a
                class="sm-btn sm-btn-sm"
                :href="
                  f.id > 0
                    ? api.submissionFileDownloadUrl(f.id)
                    : api.submissionDownloadUrl(round.mySubmission.submissionId!)
                "
                target="_blank"
                rel="noopener"
              >
                Öffnen
              </a>
              <button
                v-if="f.id > 0"
                type="button"
                class="sm-btn sm-btn-danger sm-btn-sm"
                title="Datei entfernen"
                @click="removeFile(round, f.id, f.fileName)"
              >
                ✕
              </button>
            </div>
          </div>
        </div>

        <div v-else class="sm-row-between">
          <div>
            {{ round.mySubmission?.fileName }}
            <span v-if="round.mySubmission?.fileSize" class="sm-muted">
              ({{ formatFileSize(round.mySubmission.fileSize) }})
            </span>
          </div>
          <a
            v-if="round.mySubmission?.submissionId"
            class="sm-btn sm-btn-sm"
            :href="api.submissionDownloadUrl(round.mySubmission.submissionId)"
            target="_blank"
            rel="noopener"
          >
            Öffnen
          </a>
        </div>
      </div>

      <div
        v-if="round.mySubmission && (round.mySubmission.returnedAt != null || round.mySubmission.grade !== null)"
        style="padding: 10px 12px; border-radius: 8px; border: 1px solid var(--sm-border); margin-bottom: 12px"
      >
        <div>
          <strong v-if="round.maxPoints > 0 && round.mySubmission.grade !== null">
            Bewertung: {{ round.mySubmission.grade }} / {{ round.maxPoints }} Punkte
          </strong>
          <strong v-else>Rückmeldung der Lehrkraft</strong>
          <span v-if="round.mySubmission.returnedAt || round.mySubmission.gradedAt" class="sm-muted">
            · {{ formatTimestamp(round.mySubmission.returnedAt || round.mySubmission.gradedAt) }}
          </span>
        </div>
        <div v-if="round.mySubmission.comment" style="margin-top: 4px; white-space: pre-wrap">
          {{ round.mySubmission.comment }}
        </div>
      </div>

      <!-- Upload dropzone -->
      <div
        class="sm-dropzone"
        :class="{ dragging: draggingRoundId === round.id }"
        @dragover.prevent="draggingRoundId = round.id"
        @dragleave="draggingRoundId = null"
        @drop="onDrop(round, $event)"
      >
        <div style="margin-bottom: 8px; font-size: 14px">
          {{
            round.mySubmission?.fileName
              ? 'Weitere Datei(en) hinzufügen (mehrere gleichzeitig möglich)'
              : 'Datei(en) hierher ziehen oder auswählen (mehrere gleichzeitig möglich)'
          }}
        </div>
        <label class="sm-btn sm-btn-primary sm-btn-sm">
          <span>{{ uploadingRoundId === round.id ? 'Wird hochgeladen …' : 'Dateien auswählen / Foto' }}</span>
          <input
            type="file"
            multiple
            :accept="ALLOWED_EXTENSIONS.join(',')"
            :disabled="uploadingRoundId === round.id"
            style="display: none"
            @change="onInputChange(round, $event)"
          />
        </label>
        <div class="sm-muted" style="margin-top: 6px">
          Erlaubt: PDF, Bilder, DOCX, ODT, TXT · max. {{ maxUploadMb }} MB
        </div>
      </div>
    </div>
    </main>
  </div>
</template>
