<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { api } from '../api/client';
import {
  formatDeadlineDelta,
  formatDueDate,
  formatFileSize,
  formatTimestamp,
  isImageFileName,
  isPdfFileName,
  isTextFileName,
} from '../utils/hue';
import { loadPdfRenderer } from '../utils/pdf-loader';
import type { GradingPolicy, HueEvent, HueRound, SubmissionFile, TeacherSubmissionRow } from '../types';

const props = defineProps<{
  round: HueRound;
  submissions: TeacherSubmissionRow[];
  initialStudentUid: string;
  gradingPolicy: GradingPolicy | null;
  aiEnabled?: boolean;
}>();

const emit = defineEmits<{
  close: [];
  graded: [submission: TeacherSubmissionRow];
}>();

const currentUid = ref(props.initialStudentUid);
const selectedFileIdx = ref(0);
const zoomFull = ref(false);
const showTimeline = ref(false);
const draftGrade = ref<number | null>(null);
const draftComment = ref('');
const saving = ref(false);
const aiReviewing = ref(false);
const error = ref<string | null>(null);
const savedHint = ref(false);
const aiHint = ref(false);

const currentIndex = computed(() =>
  props.submissions.findIndex((s) => s.studentUid === currentUid.value),
);

const currentRow = computed<TeacherSubmissionRow | null>(() => {
  if (currentIndex.value >= 0) return props.submissions[currentIndex.value];
  return props.submissions[0] ?? null;
});

const gradedCount = computed(
  () => props.submissions.filter((s) => s.gradedAt !== null || s.grade !== null).length,
);

const maxPoints = computed(() => props.round.maxPoints ?? props.gradingPolicy?.maxPoints ?? 2);

const filesList = computed<SubmissionFile[]>(() => {
  const row = currentRow.value;
  if (!row) return [];
  if (row.files && row.files.length > 0) return row.files;
  if (row.fileName && row.submissionId) {
    return [
      {
        id: 0,
        fileName: row.fileName,
        fileSize: row.fileSize ?? 0,
        uploadedAt: row.uploadedAt ?? 0,
      },
    ];
  }
  return [];
});

const activeFile = computed<SubmissionFile | null>(
  () => filesList.value[selectedFileIdx.value] ?? filesList.value[0] ?? null,
);

function fileUrl(file: SubmissionFile, inline: boolean): string {
  const row = currentRow.value;
  if (!row) return '';
  if (file.id > 0) {
    return api.submissionFileDownloadUrl(file.id, inline);
  }
  if (row.submissionId) {
    return api.submissionDownloadUrl(row.submissionId, inline);
  }
  return '';
}

const activeInlineUrl = computed(() =>
  activeFile.value ? fileUrl(activeFile.value, true) : '',
);

const activeDownloadUrl = computed(() =>
  activeFile.value ? fileUrl(activeFile.value, false) : '',
);

const previewBlobUrl = ref<string | null>(null);
const previewLoading = ref(false);
const previewError = ref<string | null>(null);

function revokePreviewBlob() {
  if (previewBlobUrl.value) {
    URL.revokeObjectURL(previewBlobUrl.value);
    previewBlobUrl.value = null;
  }
}

watch(
  [activeFile, activeInlineUrl],
  async ([file, url]) => {
    revokePreviewBlob();
    previewError.value = null;
    if (!file || !url || (!isPdfFileName(file.fileName) && !isTextFileName(file.fileName))) {
      previewLoading.value = false;
      return;
    }

    previewLoading.value = true;
    try {
      const res = await fetch(url, { credentials: 'same-origin' });
      if (!res.ok) {
        throw new Error(`Fehler (${res.status})`);
      }
      const blob = await res.blob();
      if (activeInlineUrl.value === url) {
        previewBlobUrl.value = URL.createObjectURL(blob);
      }
    } catch (e) {
      if (activeInlineUrl.value === url) {
        previewError.value = e instanceof Error ? e.message : 'Vorschau konnte nicht geladen werden.';
      }
    } finally {
      if (activeInlineUrl.value === url) {
        previewLoading.value = false;
      }
    }
  },
  { immediate: true },
);

onBeforeUnmount(revokePreviewBlob);

const timelineEvents = computed<Array<HueEvent & { label: string }>>(() => {
  const row = currentRow.value;
  if (!row) return [];
  const raw = row.events ?? [];
  if (raw.length > 0) {
    return raw.map((ev) => ({
      ...ev,
      label:
        ev.eventType === 'uploaded'
          ? 'Datei hochgeladen'
          : ev.eventType === 'file_deleted'
            ? 'Datei entfernt'
            : ev.eventType === 'graded'
              ? 'Bewertet (Entwurf)'
              : ev.eventType === 'returned'
                ? 'Zurückgegeben'
                : ev.eventType,
    }));
  }

  const fallback: Array<HueEvent & { label: string }> = [];
  if (row.gradedAt) {
    fallback.push({
      id: -2,
      eventType: 'graded',
      actorName: 'Lehrkraft',
      details: `${row.grade}/2 Punkte${row.comment ? ` · ${row.comment}` : ''}`,
      createdAt: row.gradedAt,
      label: 'Bewertet',
    });
  }
  if (row.uploadedAt) {
    fallback.push({
      id: -1,
      eventType: 'uploaded',
      actorName: row.displayName,
      details: row.fileName,
      createdAt: row.uploadedAt,
      label: 'Datei hochgeladen',
    });
  }
  return fallback;
});

watch(
  currentRow,
  (row) => {
    selectedFileIdx.value = 0;
    zoomFull.value = false;
    error.value = null;
    savedHint.value = false;
    aiHint.value = false;
    draftGrade.value = row?.grade ?? null;
    draftComment.value = row?.comment ?? '';
  },
  { immediate: true },
);

function goPrev() {
  if (currentIndex.value > 0) {
    currentUid.value = props.submissions[currentIndex.value - 1].studentUid;
  }
}

function goNext() {
  if (currentIndex.value >= 0 && currentIndex.value < props.submissions.length - 1) {
    currentUid.value = props.submissions[currentIndex.value + 1].studentUid;
  }
}

function studentOptionPrefix(row: TeacherSubmissionRow): string {
  if (row.returnedAt) {
    return maxPoints.value > 0 && row.grade !== null ? `✓ (${row.grade}/${maxPoints.value})` : '✓ Zurückgegeben';
  }
  if (row.gradedAt !== null || row.grade !== null) {
    return maxPoints.value > 0 && row.grade !== null ? `✎ Entwurf (${row.grade}/${maxPoints.value})` : '✎ Entwurf';
  }
  if (row.late) return '⚠ Verspätet';
  if (row.fileName) return '● Abgegeben';
  return '○ Fehlt';
}

async function runAiReview() {
  const row = currentRow.value;
  if (!row || !row.submissionId || filesList.value.length === 0 || aiReviewing.value) return;
  const targetUid = row.studentUid;
  aiReviewing.value = true;
  error.value = null;
  savedHint.value = false;
  aiHint.value = false;
  try {
    const filePayload = filesList.value.map((f) => ({
      url: fileUrl(f, false),
      fileName: f.fileName,
    }));
    const pdf = await loadPdfRenderer();
    const rendered = await pdf.renderSubmissionFilesForAi(filePayload);
    const refs = await pdf.collectRoundMaterialsForAi(props.round, {
      angabeUrl: api.angabeDownloadUrl(props.round.id),
      solutionUrl: api.solutionDownloadUrl(props.round.id),
      listMaterials: async () => (await api.getCourseMaterials(props.round.courseId)).files,
      materialUrl: (name) => api.courseMaterialDownloadUrl(props.round.courseId, name),
    });

    const res = await api.aiReviewSubmission(row.submissionId, {
      images: rendered.images,
      text: rendered.text,
      angabeImages: refs.angabeImages,
      angabeText: refs.angabeText,
      solutionImages: refs.solutionImages,
      solutionText: refs.solutionText,
    });
    emit('graded', res.submission);
    if (currentUid.value === targetUid) {
      draftGrade.value = res.submission.grade;
      draftComment.value = res.submission.comment ?? '';
      aiHint.value = true;
    }
  } catch (e) {
    if (currentUid.value === targetUid) {
      error.value = e instanceof Error ? e.message : 'KI-Vorkontrolle fehlgeschlagen.';
    }
  } finally {
    aiReviewing.value = false;
  }
}

async function save(options: { advanceAfter?: boolean; returnAfter?: boolean; explicitGrade?: number } = {}) {
  const row = currentRow.value;
  if (!row) return;
  const targetUid = row.studentUid;
  const grade = maxPoints.value === 0 ? null : (options.explicitGrade ?? draftGrade.value);
  if (maxPoints.value > 0 && grade === null) {
    error.value = `Bitte zuerst Punkte (0–${maxPoints.value}) wählen.`;
    return;
  }

  draftGrade.value = grade;
  saving.value = true;
  error.value = null;
  savedHint.value = false;

  try {
    const res = row.submissionId
      ? await api.gradeSubmission(row.submissionId, grade, draftComment.value)
      : await api.gradeStudent(props.round.id, row.studentUid, grade, draftComment.value);

    let finalSub = res.submission;
    if (options.returnAfter && finalSub.submissionId) {
      const retRes = await api.returnSubmission(finalSub.submissionId);
      finalSub = retRes.submission;
    }

    const updated: TeacherSubmissionRow = {
      ...row,
      submissionId: finalSub.submissionId,
      grade: finalSub.grade,
      comment: finalSub.comment,
      gradedAt: finalSub.gradedAt,
      returnedAt: finalSub.returnedAt,
      events: finalSub.events ?? row.events,
    };
    emit('graded', updated);

    if (currentUid.value === targetUid) {
      savedHint.value = true;
      if (options.advanceAfter && currentIndex.value < props.submissions.length - 1) {
        goNext();
      }
    }
  } catch (e) {
    if (currentUid.value === targetUid) {
      error.value = e instanceof Error ? e.message : 'Bewertung konnte nicht gespeichert werden.';
    }
  } finally {
    saving.value = false;
  }
}
</script>

<template>
  <div class="sm-teams-shell">
    <!-- Slim Teams-style Topbar -->
    <div class="sm-teams-topbar">
      <div class="sm-flex-gap" style="min-width: 0">
        <strong style="font-size: 15px">{{ currentRow?.displayName || 'Kontrollansicht' }}</strong>
        <span class="sm-muted">· {{ round.title }} ({{ round.className }} · {{ round.courseSubject }})</span>
      </div>

      <div class="sm-flex-gap">
        <button
          v-if="activeFile && isImageFileName(activeFile.fileName)"
          type="button"
          class="sm-btn sm-btn-sm"
          @click="zoomFull = !zoomFull"
        >
          {{ zoomFull ? 'Einpassen' : '100 % Zoom' }}
        </button>
        <a
          v-if="activeFile"
          class="sm-btn sm-btn-sm"
          :href="activeDownloadUrl"
          target="_blank"
          rel="noopener"
        >
          Herunterladen
        </a>
        <button type="button" class="sm-btn sm-btn-primary sm-btn-sm" @click="emit('close')">
          Schließen
        </button>
      </div>
    </div>

    <!-- 3-column Teams body: Left File Rail | Center Preview | Right Grading Sidebar -->
    <div v-if="currentRow" class="sm-teams-body">
      <!-- Left: Vertical File List -->
      <aside class="sm-file-rail">
        <div class="sm-nav-section-header" style="padding: 0 4px 6px">
          <span class="sm-nav-section-title">Abgaben ({{ filesList.length }})</span>
        </div>

        <div v-if="filesList.length === 0" class="sm-muted" style="padding: 6px 4px">
          Keine Datei hochgeladen.
        </div>

        <button
          v-for="(f, idx) in filesList"
          :key="f.id || f.fileName"
          type="button"
          class="sm-file-rail-item"
          :class="{ active: idx === selectedFileIdx }"
          @click="selectedFileIdx = idx; zoomFull = false"
        >
          <span class="sm-file-rail-name">{{ f.fileName }}</span>
          <span v-if="f.fileSize" class="sm-muted" style="font-size: 12px">
            {{ formatFileSize(f.fileSize) }}
          </span>
        </button>
      </aside>

      <!-- Center: Full-height Preview -->
      <section class="sm-teams-preview">
        <div v-if="!activeFile" class="sm-preview-empty">
          <strong>Keine Datei abgegeben</strong>
          <p class="sm-muted" style="margin: 6px 0 0">
            {{ currentRow.displayName }} hat für diese Hausübung noch keine Datei hochgeladen.
          </p>
        </div>

        <template v-else>
          <img
            v-if="isImageFileName(activeFile.fileName)"
            :src="activeInlineUrl"
            :alt="activeFile.fileName"
            class="sm-preview-img"
            :class="{ zoomed: zoomFull }"
          />
          <template v-else-if="isPdfFileName(activeFile.fileName) || isTextFileName(activeFile.fileName)">
            <div v-if="previewLoading" class="sm-preview-empty">
              <span class="sm-muted">Lade Vorschau …</span>
            </div>
            <div v-else-if="previewError" class="sm-preview-empty">
              <strong>Vorschau konnte nicht geladen werden</strong>
              <p class="sm-muted" style="margin: 6px 0 12px">{{ previewError }}</p>
              <a class="sm-btn sm-btn-primary sm-btn-sm" :href="activeDownloadUrl" target="_blank" rel="noopener">
                Datei herunterladen
              </a>
            </div>
            <iframe
              v-else-if="previewBlobUrl"
              :key="previewBlobUrl"
              :src="previewBlobUrl"
              class="sm-preview-frame"
              :title="activeFile.fileName"
            ></iframe>
          </template>
          <div v-else class="sm-preview-empty">
            <strong>Vorschau für {{ activeFile.fileName }} im Browser nicht verfügbar</strong>
            <p class="sm-muted" style="margin: 6px 0 12px">
              {{ formatFileSize(activeFile.fileSize) }}
            </p>
            <a class="sm-btn sm-btn-primary sm-btn-sm" :href="activeDownloadUrl" target="_blank" rel="noopener">
              Datei öffnen / herunterladen
            </a>
          </div>
        </template>
      </section>

      <!-- Right: Compact Teams Grading Sidebar -->
      <aside class="sm-teams-sidebar">
        <!-- Student Switcher -->
        <div class="sm-flex-gap" style="flex-wrap: nowrap; margin-bottom: 10px">
          <button
            type="button"
            class="sm-btn sm-btn-sm"
            :disabled="currentIndex <= 0"
            title="Vorheriger Schüler"
            aria-label="Vorheriger Schüler"
            @click="goPrev"
          >
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <polyline points="15 18 9 12 15 6" />
            </svg>
          </button>
          <select v-model="currentUid" class="sm-select" style="flex: 1; min-width: 0">
            <option v-for="s in submissions" :key="s.studentUid" :value="s.studentUid">
              {{ s.displayName }} — {{ studentOptionPrefix(s) }}
            </option>
          </select>
          <button
            type="button"
            class="sm-btn sm-btn-sm"
            :disabled="currentIndex < 0 || currentIndex >= submissions.length - 1"
            title="Nächster Schüler"
            aria-label="Nächster Schüler"
            @click="goNext"
          >
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <polyline points="9 18 15 12 9 6" />
            </svg>
          </button>
        </div>

        <div class="sm-row-between" style="margin-bottom: 10px">
          <span v-if="currentRow.returnedAt" class="sm-badge sm-badge-submitted">Zurückgegeben</span>
          <span v-else-if="!currentRow.fileName" class="sm-badge sm-badge-missing">Fehlt</span>
          <span v-else-if="currentRow.late" class="sm-badge sm-badge-late">Verspätet</span>
          <span v-else class="sm-badge sm-badge-submitted">Abgegeben</span>

          <span class="sm-muted">{{ gradedCount }}/{{ submissions.length }} bewertet</span>
        </div>

        <div class="sm-meta-box">
          <div>
            <strong>Frist:</strong> {{ formatDueDate(round.dueDate, round.dueTime) }}
          </div>
          <div v-if="currentRow.uploadedAt">
            <strong>Abgegeben:</strong> {{ formatTimestamp(currentRow.uploadedAt) }}
            <span class="sm-muted">
              ({{ formatDeadlineDelta(currentRow.uploadedAt, round.dueDate, round.dueTime) }})
            </span>
          </div>
          <div v-if="currentRow.gradedAt">
            <strong>Bewertet:</strong> {{ formatTimestamp(currentRow.gradedAt) }}
            <span v-if="!currentRow.returnedAt" class="sm-muted">(Entwurf)</span>
          </div>
          <div style="margin-top: 2px">
            <button
              type="button"
              class="sm-link-btn"
              @click="showTimeline = !showTimeline"
            >
              {{ showTimeline ? 'Verlauf ausblenden' : `Verlauf anzeigen (${timelineEvents.length})` }}
            </button>
          </div>
        </div>

        <div v-if="showTimeline" style="margin-bottom: 14px">
          <div v-if="timelineEvents.length === 0" class="sm-muted">
            Noch keine Aktivitäten protokolliert.
          </div>
          <ul v-else class="sm-timeline">
            <li v-for="ev in timelineEvents" :key="ev.id" class="sm-timeline-item">
              <div class="sm-timeline-dot" :class="'type-' + ev.eventType"></div>
              <div class="sm-timeline-body">
                <div>
                  <strong>{{ ev.label }}</strong>
                  <span class="sm-muted"> · {{ ev.actorName }}</span>
                </div>
                <div v-if="ev.details" class="sm-timeline-details">{{ ev.details }}</div>
                <div class="sm-muted" style="font-size: 12px">{{ formatTimestamp(ev.createdAt) }}</div>
              </div>
            </li>
          </ul>
        </div>

        <div v-if="error" class="sm-alert sm-alert-error">{{ error }}</div>
        <div v-if="savedHint" class="sm-alert sm-alert-success">Bewertung gespeichert.</div>
        <div v-if="aiHint" class="sm-alert sm-alert-success">KI-Entwurf gespeichert.</div>

        <div v-if="aiEnabled && currentRow.submissionId && filesList.length > 0" style="margin-bottom: 12px">
          <button
            type="button"
            class="sm-btn sm-btn-sm"
            style="width: 100%"
            :disabled="aiReviewing || saving || !!currentRow.returnedAt"
            @click="runAiReview"
          >
            {{ aiReviewing ? 'KI prüft Abgabe …' : 'Mit KI vorkontrollieren (Entwurf)' }}
          </button>
          <p v-if="currentRow.returnedAt" class="sm-muted" style="margin: 4px 0 0; font-size: 12px">
            Bereits zurückgegeben – die KI würde die sichtbare Bewertung überschreiben.
          </p>
        </div>

        <div class="sm-field">
          <label>Feedback</label>
          <textarea
            v-model="draftComment"
            class="sm-textarea"
            rows="5"
            maxlength="1000"
            placeholder="Rückmeldung eingeben …"
          ></textarea>
        </div>

        <div v-if="maxPoints === 0" class="sm-field">
          <label>Punkte</label>
          <div class="sm-muted">Ohne Punkte – nur Rückmeldung.</div>
        </div>
        <div v-else class="sm-field">
          <label>Punkte (0–{{ maxPoints }})</label>
          <div v-if="maxPoints <= 5 && Number.isInteger(maxPoints)" class="sm-grade-pills" style="gap: 6px; flex-wrap: wrap; margin-bottom: 6px">
            <button
              v-for="pts in Array.from({ length: maxPoints + 1 }, (_, i) => i)"
              :key="pts"
              type="button"
              class="sm-grade-pill"
              style="min-width: 42px; height: 36px; font-size: 15px"
              :class="{ selected: draftGrade === pts }"
              :disabled="saving"
              @click="draftGrade = pts"
            >
              {{ pts }}
            </button>
          </div>
          <div class="sm-flex-gap">
            <input
              v-model.number="draftGrade"
              type="number"
              min="0"
              :max="maxPoints"
              step="any"
              class="sm-input"
              style="width: 100px; font-size: 15px"
              placeholder="z. B. 1,5"
            />
            <span class="sm-muted">/ {{ maxPoints }}</span>
          </div>
        </div>

        <div style="display: flex; flex-direction: column; gap: 8px; margin-top: 14px">
          <button
            v-if="!currentRow.returnedAt"
            type="button"
            class="sm-btn sm-btn-primary"
            :disabled="saving || (maxPoints > 0 && draftGrade === null)"
            @click="save({ returnAfter: true })"
          >
            {{ saving ? 'Speichern …' : 'Zurückgeben' }}
          </button>
          <div class="sm-flex-gap">
            <button
              type="button"
              class="sm-btn"
              style="flex: 1"
              :disabled="saving || (maxPoints > 0 && draftGrade === null)"
              @click="save()"
            >
              Entwurf
            </button>
            <button
              type="button"
              class="sm-btn"
              style="flex: 1"
              :disabled="saving || (maxPoints > 0 && draftGrade === null)"
              @click="save({ advanceAfter: true })"
            >
              <template v-if="currentIndex < submissions.length - 1">
                <span>Nächster</span>
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                  <polyline points="9 18 15 12 9 6" />
                </svg>
              </template>
              <span v-else>Speichern</span>
            </button>
          </div>
        </div>
      </aside>
    </div>
  </div>
</template>
