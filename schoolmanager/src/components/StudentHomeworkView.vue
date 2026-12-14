<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { api } from '../api/client';
import {
  detectDocumentCornersForFile,
  renderStagedThumbnail,
  type QuadCorners,
  type RotationDeg,
} from '../utils/document-scanner';
import DocumentCropModal from './DocumentCropModal.vue';
import {
  ALLOWED_EXTENSIONS,
  formatDueDate,
  formatFileSize,
  formatTimestamp,
  getStudentRoundStatus,
  isUploadLocked,
  validateUploadFile,
} from '../utils/hue';
import { mergeImagesAndPdfsToPdf, type StagedPdfSource } from '../utils/pdf-builder';
import { assessmentTypeLabel, formatDateDe, formatNumber, gradeLabel } from '../utils/grades';
import type { AssessmentType, HueRound, StudentCourseGrades } from '../types';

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
const mergingRoundId = ref<number | null>(null);
const draggingRoundId = ref<number | null>(null);
const sidebarOpen = ref(false);
const expandedRounds = ref<Record<number, boolean>>({});
const autoPortrait = { value: true };
const autoCrop = { value: true };
const isMobileCameraDevice = ref(
  typeof window !== 'undefined' &&
    (window.matchMedia?.('(pointer: coarse)').matches || /Android|iPhone|iPad|iPod/i.test(navigator.userAgent)),
);

function onVisibilityChange() {
  if (
    typeof document !== 'undefined' &&
    document.visibilityState === 'visible' &&
    uploadingRoundId.value === null &&
    mergingRoundId.value === null
  ) {
    void loadRounds();
    if (studentView.value === 'noten' && gradesLoaded) {
      void loadMeineNoten();
    }
  }
}

onMounted(() => {
  if (typeof document !== 'undefined') {
    document.addEventListener('visibilitychange', onVisibilityChange);
  }
});

interface StagedItem {
  id: string;
  kind: 'image' | 'pdf';
  file: File;
  previewUrl: string | null;
  thumbDataUrl: string | null;
  rotationDeg: RotationDeg;
  rotationManual: boolean;
  cropCorners: QuadCorners | null;
  cropSource: 'none' | 'auto' | 'manual';
}

const stagedByRound = ref<Record<number, StagedItem[]>>({});
const cropTarget = ref<{ roundId: number; itemId: string } | null>(null);

const activeCropItem = computed(() => {
  if (!cropTarget.value) return null;
  return getStaged(cropTarget.value.roundId).find((i) => i.id === cropTarget.value!.itemId) ?? null;
});

onBeforeUnmount(() => {
  if (typeof document !== 'undefined') {
    document.removeEventListener('visibilitychange', onVisibilityChange);
  }
  for (const items of Object.values(stagedByRound.value)) {
    for (const item of items) {
      if (item.previewUrl) {
        URL.revokeObjectURL(item.previewUrl);
      }
    }
  }
});

function isCompleted(round: HueRound): boolean {
  return getStudentRoundStatus(round) === 'graded';
}

function isOpenForDropzone(round: HueRound): boolean {
  const st = getStudentRoundStatus(round);
  return st === 'open' || st === 'overdue';
}

function isExpanded(round: HueRound): boolean {
  return !isCompleted(round) || !!expandedRounds.value[round.id];
}

function toggleExpand(roundId: number) {
  expandedRounds.value[roundId] = !expandedRounds.value[roundId];
}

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

// ---------------------------------------------------------------------------
// Noten-Ansicht (eigene bewertete Arbeiten + Endnote je Kurs)
// ---------------------------------------------------------------------------

const studentView = ref<'hausuebungen' | 'noten'>('hausuebungen');
const loadingGrades = ref(false);
const gradesError = ref<string | null>(null);
const gradeCourses = ref<StudentCourseGrades[]>([]);
let gradesLoaded = false;

function switchStudentView(view: 'hausuebungen' | 'noten') {
  studentView.value = view;
  sidebarOpen.value = false;
  if (view === 'noten' && !gradesLoaded) {
    void loadMeineNoten();
  }
}

async function loadMeineNoten() {
  loadingGrades.value = true;
  gradesError.value = null;
  try {
    const res = await api.getMeineNoten();
    gradeCourses.value = res.courses;
    gradesLoaded = true;
  } catch (e) {
    gradesError.value = e instanceof Error ? e.message : 'Noten konnten nicht geladen werden.';
  } finally {
    loadingGrades.value = false;
  }
}

function assessmentTypeBadgeClass(type: AssessmentType): string {
  if (type === 'schularbeit') return 'sm-badge-graded';
  if (type === 'test') return 'sm-badge-submitted';
  return 'sm-badge-open';
}

function gradeBadgeClass(grade: number): string {
  if (grade >= 4) return 'sm-badge-missing';
  if (grade >= 3) return 'sm-badge-late';
  return 'sm-badge-graded';
}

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
    await loadRounds();
  }
}

function onInputChange(round: HueRound, event: Event) {
  const input = event.target as HTMLInputElement;
  const files = input.files ? Array.from(input.files) : [];
  input.value = '';
  void handleFilesUpload(round, files);
}

function isImageFile(file: File): boolean {
  if (file.type.startsWith('image/')) return true;
  const lower = file.name.toLowerCase();
  return ['.png', '.jpg', '.jpeg', '.webp', '.gif'].some((ext) => lower.endsWith(ext));
}

function isPdfFile(file: File): boolean {
  return file.type === 'application/pdf' || file.name.toLowerCase().endsWith('.pdf');
}

function getStaged(roundId: number): StagedItem[] {
  return stagedByRound.value[roundId] ?? [];
}

function isRoundBusy(roundId: number): boolean {
  return uploadingRoundId.value === roundId || mergingRoundId.value === roundId;
}

function refreshThumbnailForItem(roundId: number, itemId: string) {
  const item = getStaged(roundId).find((i) => i.id === itemId);
  if (!item || item.kind !== 'image') return;
  const effectiveCrop =
    item.cropSource === 'manual' || (item.cropSource === 'auto' && autoCrop.value) ? item.cropCorners : null;
  void renderStagedThumbnail(item.file, {
    rotationDeg: item.rotationDeg,
    autoPortrait: item.rotationManual ? false : autoPortrait.value,
    cropCorners: effectiveCrop,
  })
    .then((dataUrl) => {
      const list = stagedByRound.value[roundId];
      if (!list) return;
      stagedByRound.value = {
        ...stagedByRound.value,
        [roundId]: list.map((i) => (i.id === itemId ? { ...i, thumbDataUrl: dataUrl } : i)),
      };
    })
    .catch(() => {
      // Fallback to object URL preview
    });
}

function runAutoDetectForItem(
  roundId: number,
  itemId: string,
  file: File,
  rotationDeg: RotationDeg,
  itemAutoPortrait: boolean,
) {
  void detectDocumentCornersForFile(file, rotationDeg, itemAutoPortrait)
    .then((detected) => {
      if (!detected) return;
      const list = stagedByRound.value[roundId];
      if (!list) return;
      stagedByRound.value = {
        ...stagedByRound.value,
        [roundId]: list.map((item) =>
          item.id === itemId && item.cropSource === 'none'
            ? { ...item, cropCorners: detected, cropSource: 'auto' }
            : item,
        ),
      };
      refreshThumbnailForItem(roundId, itemId);
    })
    .catch(() => {
      // Ignore auto-detect failures; user can still crop manually
    });
}

function addFilesToRound(round: HueRound, fileList: FileList | File[] | null | undefined) {
  const files = fileList ? Array.from(fileList) : [];
  if (files.length === 0) return;

  error.value = null;
  successMsg.value = null;

  const current = [...getStaged(round.id)];
  const otherFiles: File[] = [];
  const newlyAddedImages: StagedItem[] = [];

  for (const file of files) {
    const validationError = validateUploadFile(file, props.maxUploadMb);
    if (validationError) {
      error.value = `${file.name}: ${validationError}`;
      return;
    }

    if (isImageFile(file)) {
      const item: StagedItem = {
        id: `${Date.now()}-${Math.random().toString(36).slice(2, 9)}`,
        kind: 'image',
        file,
        previewUrl: URL.createObjectURL(file),
        thumbDataUrl: null,
        rotationDeg: 0,
        rotationManual: false,
        cropCorners: null,
        cropSource: 'none',
      };
      current.push(item);
      newlyAddedImages.push(item);
    } else if (isPdfFile(file)) {
      current.push({
        id: `${Date.now()}-${Math.random().toString(36).slice(2, 9)}`,
        kind: 'pdf',
        file,
        previewUrl: null,
        thumbDataUrl: null,
        rotationDeg: 0,
        rotationManual: false,
        cropCorners: null,
        cropSource: 'none',
      });
    } else {
      otherFiles.push(file);
    }
  }

  stagedByRound.value = {
    ...stagedByRound.value,
    [round.id]: current,
  };

  for (const imgItem of newlyAddedImages) {
    refreshThumbnailForItem(round.id, imgItem.id);
    runAutoDetectForItem(round.id, imgItem.id, imgItem.file, imgItem.rotationDeg, autoPortrait.value);
  }

  if (otherFiles.length > 0) {
    void handleFilesUpload(round, otherFiles);
  }
}

function rotateStagedItem(roundId: number, itemId: string) {
  let rotatedItem: StagedItem | null = null;
  const items = getStaged(roundId).map((item) => {
    if (item.id !== itemId) return item;
    const nextRot = ((item.rotationDeg + 90) % 360) as RotationDeg;
    rotatedItem = { ...item, rotationDeg: nextRot, rotationManual: true, cropCorners: null, cropSource: 'none' };
    return rotatedItem;
  });
  stagedByRound.value = { ...stagedByRound.value, [roundId]: items };
  refreshThumbnailForItem(roundId, itemId);
  if (rotatedItem && autoCrop.value) {
    const target: StagedItem = rotatedItem;
    runAutoDetectForItem(roundId, target.id, target.file, target.rotationDeg, false);
  }
}

function openCropModal(roundId: number, itemId: string) {
  cropTarget.value = { roundId, itemId };
}

function applyCropToStagedItem(payload: {
  corners: QuadCorners | null;
  rotationDeg: RotationDeg;
  rotationManual: boolean;
}) {
  if (!cropTarget.value) return;
  const { roundId, itemId } = cropTarget.value;
  const items = getStaged(roundId).map((item) =>
    item.id === itemId
      ? {
          ...item,
          rotationDeg: payload.rotationDeg,
          rotationManual: item.rotationManual || payload.rotationManual,
          cropCorners: payload.corners,
          cropSource: payload.corners ? ('manual' as const) : ('none' as const),
        }
      : item,
  );
  stagedByRound.value = { ...stagedByRound.value, [roundId]: items };
  cropTarget.value = null;
  refreshThumbnailForItem(roundId, itemId);
}

function moveStagedItem(roundId: number, index: number, delta: -1 | 1) {
  const items = [...getStaged(roundId)];
  const targetIdx = index + delta;
  if (targetIdx < 0 || targetIdx >= items.length) return;
  const [moved] = items.splice(index, 1);
  items.splice(targetIdx, 0, moved);
  stagedByRound.value = { ...stagedByRound.value, [roundId]: items };
}

function removeStagedItem(roundId: number, itemId: string) {
  const items = getStaged(roundId);
  const target = items.find((i) => i.id === itemId);
  if (target?.previewUrl) {
    URL.revokeObjectURL(target.previewUrl);
  }
  stagedByRound.value = {
    ...stagedByRound.value,
    [roundId]: items.filter((i) => i.id !== itemId),
  };
}

function clearStagedRound(roundId: number) {
  for (const item of getStaged(roundId)) {
    if (item.previewUrl) {
      URL.revokeObjectURL(item.previewUrl);
    }
  }
  const next = { ...stagedByRound.value };
  delete next[roundId];
  stagedByRound.value = next;
}

async function submitStagedPdf(round: HueRound) {
  const items = getStaged(round.id);
  if (items.length === 0) return;

  error.value = null;
  successMsg.value = null;
  mergingRoundId.value = round.id;

  try {
    const sources: StagedPdfSource[] = items.map((item) =>
      item.kind === 'image'
        ? {
            kind: 'image',
            file: item.file,
            rotationDeg: item.rotationDeg,
            autoPortrait: item.rotationManual ? false : autoPortrait.value,
            cropCorners:
              item.cropSource === 'manual' || (item.cropSource === 'auto' && autoCrop.value)
                ? item.cropCorners
                : null,
          }
        : {
            kind: 'pdf',
            file: item.file,
          },
    );

    const safeTitle =
      round.title
        .replace(/[\\/:*?"<>|]+/g, '_')
        .trim()
        .replace(/\.+$/, '') || 'Hausuebung';
    const mergedPdf = await mergeImagesAndPdfsToPdf(sources, {
      applyDocFilter: false,
      fileName: `${safeTitle}.pdf`,
    });

    const sizeError = validateUploadFile(mergedPdf, props.maxUploadMb);
    if (sizeError) {
      error.value = `Zusammengeführtes PDF: ${sizeError}`;
      return;
    }

    mergingRoundId.value = null;
    uploadingRoundId.value = round.id;

    const res = await api.uploadSubmission(round.id, [mergedPdf]);
    const idx = rounds.value.findIndex((r) => r.id === round.id);
    if (idx !== -1) {
      rounds.value[idx] = { ...rounds.value[idx], mySubmission: res.submission };
    }
    clearStagedRound(round.id);
    if (filter.value === 'open' && res.submission.grade === null) {
      filter.value = 'submitted';
    }
    successMsg.value = `PDF-Abgabe für „${round.title}“ hochgeladen (${items.length} ${items.length === 1 ? 'Datei' : 'Dateien'}).`;
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'PDF-Erstellung oder Upload fehlgeschlagen.';
  } finally {
    mergingRoundId.value = null;
    uploadingRoundId.value = null;
  }
}

function onOpenInputChange(round: HueRound, event: Event) {
  const input = event.target as HTMLInputElement;
  const files = input.files ? Array.from(input.files) : [];
  input.value = '';
  addFilesToRound(round, files);
}

function onDrop(round: HueRound, event: DragEvent) {
  event.preventDefault();
  draggingRoundId.value = null;
  addFilesToRound(round, event.dataTransfer?.files);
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

      <div v-if="studentView === 'hausuebungen'" class="sm-nav-section">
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

      <div v-if="studentView === 'hausuebungen' && subjects.length > 0" class="sm-nav-section">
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
        <button
          v-if="studentView === 'hausuebungen'"
          type="button"
          class="sm-btn sm-btn-sm"
          @click="sidebarOpen = !sidebarOpen"
        >
          ☰ Filter
        </button>
        <strong>{{ studentView === 'noten' ? 'Noten' : 'Hausübungen' }}</strong>
      </div>

      <div class="sm-course-tabs">
        <button
          type="button"
          class="sm-course-tab"
          :class="{ active: studentView === 'hausuebungen' }"
          @click="switchStudentView('hausuebungen')"
        >
          Hausübungen
        </button>
        <button
          type="button"
          class="sm-course-tab"
          :class="{ active: studentView === 'noten' }"
          @click="switchStudentView('noten')"
        >
          Noten
        </button>
      </div>

      <template v-if="studentView === 'hausuebungen'">
        <div v-if="error" class="sm-alert sm-alert-error">{{ error }}</div>
        <div v-if="successMsg" class="sm-alert sm-alert-success">{{ successMsg }}</div>

        <div v-if="loading" class="sm-card sm-muted">Lade Hausübungen …</div>

      <div v-else-if="filteredRounds.length === 0" class="sm-card sm-muted">
        Keine Hausübungen in dieser Ansicht.
      </div>

      <div v-for="round in filteredRounds" :key="round.id" class="sm-card">
        <div
          class="sm-row-between"
          :style="isCompleted(round) ? 'cursor: pointer; user-select: none' : ''"
          @click="isCompleted(round) && toggleExpand(round.id)"
        >
          <div>
            <span class="sm-muted">{{ round.courseSubject }} · {{ round.className }}</span>
            <h3 style="margin: 2px 0 0; font-size: 17px">{{ round.title }}</h3>
          </div>
          <div class="sm-flex-gap">
            <span class="sm-badge" :class="statusClass(round)">{{ statusLabel(round) }}</span>
            <svg
              v-if="isCompleted(round)"
              width="16"
              height="16"
              viewBox="0 0 24 24"
              fill="none"
              stroke="currentColor"
              stroke-width="2"
              stroke-linecap="round"
              stroke-linejoin="round"
              :style="{ transform: isExpanded(round) ? 'rotate(180deg)' : 'rotate(0deg)', transition: 'transform 0.15s ease' }"
              aria-hidden="true"
            >
              <polyline points="6 9 12 15 18 9" />
            </svg>
          </div>
        </div>

        <p class="sm-muted" :style="{ margin: isExpanded(round) ? '6px 0 10px' : '4px 0 0' }">
          Frist: <strong>{{ formatDueDate(round.dueDate, round.dueTime) }}</strong>
        </p>

        <template v-if="isExpanded(round)">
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
            <div class="sm-row-between" style="margin-bottom: 6px">
              <div>
                <strong>Deine Abgabe:</strong>
                <span class="sm-muted" style="margin-left: 6px">
                  Zuletzt hochgeladen am {{ formatTimestamp(round.mySubmission?.uploadedAt) }}
                  <span v-if="round.mySubmission?.late" style="color: var(--sm-warning); font-weight: 600">
                    · > 24 h nach Frist (−1 Punkt Abzug möglich)
                  </span>
                </span>
              </div>

              <div v-if="!isCompleted(round) && !isUploadLocked(round)" class="sm-flex-gap" style="flex-wrap: wrap">
                <label v-if="isMobileCameraDevice" class="sm-btn sm-btn-primary sm-btn-sm">
                  <span>+ Foto</span>
                  <input
                    type="file"
                    accept="image/*"
                    capture="environment"
                    :disabled="isRoundBusy(round.id)"
                    style="display: none"
                    @change="onOpenInputChange(round, $event)"
                  />
                </label>
                <label class="sm-btn sm-btn-sm">
                  <span>{{ isRoundBusy(round.id) ? 'Lädt …' : '+ Weitere Datei' }}</span>
                  <input
                    type="file"
                    multiple
                    :accept="ALLOWED_EXTENSIONS.join(',')"
                    :disabled="isRoundBusy(round.id)"
                    style="display: none"
                    @change="onOpenInputChange(round, $event)"
                  />
                </label>
              </div>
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
                    v-if="f.id > 0 && !isCompleted(round) && !isUploadLocked(round)"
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
            style="padding: 10px 12px; border-radius: 8px; border: 1px solid var(--sm-border-dark); margin-bottom: 12px"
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

          <!-- Upload dropzone only for open tasks -->
          <template v-if="isOpenForDropzone(round)">
            <div v-if="isUploadLocked(round)" class="sm-alert sm-alert-error" style="margin-bottom: 0">
              Die Abgabefrist ist abgelaufen. Verspätete Abgaben sind für diese Hausübung nicht erlaubt.
            </div>
            <div
              v-else
              class="sm-dropzone"
              :class="{ dragging: draggingRoundId === round.id }"
              @dragover.prevent="draggingRoundId = round.id"
              @dragleave="draggingRoundId = null"
              @drop="onDrop(round, $event)"
            >
              <div style="margin-bottom: 10px; font-size: 14px">
                {{
                  isMobileCameraDevice
                    ? 'Fotos oder PDFs hierher ziehen, fotografieren oder auswählen – werden zu 1 PDF zusammengefasst'
                    : 'Dateien oder Bilder hierher ziehen oder auswählen – Bilder & PDFs werden zu 1 PDF zusammengefasst'
                }}
              </div>
              <div class="sm-flex-gap" style="justify-content: center; flex-wrap: wrap">
                <label v-if="isMobileCameraDevice" class="sm-btn sm-btn-primary sm-btn-sm">
                  <svg
                    width="15"
                    height="15"
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="2"
                    stroke-linecap="round"
                    stroke-linejoin="round"
                    style="vertical-align: -2px; margin-right: 5px"
                    aria-hidden="true"
                  >
                    <path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z" />
                    <circle cx="12" cy="13" r="4" />
                  </svg>
                  <span>Mit Kamera fotografieren</span>
                  <input
                    type="file"
                    accept="image/*"
                    capture="environment"
                    :disabled="isRoundBusy(round.id)"
                    style="display: none"
                    @change="onOpenInputChange(round, $event)"
                  />
                </label>

                <label class="sm-btn sm-btn-sm" :class="{ 'sm-btn-primary': !isMobileCameraDevice }">
                  <span>Dateien auswählen</span>
                  <input
                    type="file"
                    multiple
                    :accept="ALLOWED_EXTENSIONS.join(',')"
                    :disabled="isRoundBusy(round.id)"
                    style="display: none"
                    @change="onOpenInputChange(round, $event)"
                  />
                </label>
              </div>
              <div class="sm-muted" style="margin-top: 8px">
                Erlaubt: PDF, Bilder (als PDF), DOCX, ODT, TXT · max. {{ maxUploadMb }} MB
              </div>
            </div>
          </template>

          <!-- Staged pages queue for PDF merge (also visible when adding to submitted task) -->
          <div
            v-if="!isCompleted(round) && !isUploadLocked(round) && getStaged(round.id).length > 0"
            style="margin-top: 12px; padding: 12px; border-radius: 8px; border: 1px solid var(--sm-border-dark); background: var(--sm-bg-hover)"
          >
              <div class="sm-row-between" style="margin-bottom: 10px">
                <strong>Seiten für PDF-Abgabe ({{ getStaged(round.id).length }})</strong>
                <button
                  type="button"
                  class="sm-btn sm-btn-sm"
                  :disabled="isRoundBusy(round.id)"
                  @click="clearStagedRound(round.id)"
                >
                  Liste leeren
                </button>
              </div>

              <div style="display: flex; flex-direction: column; gap: 8px; margin-bottom: 12px">
                <div
                  v-for="(item, idx) in getStaged(round.id)"
                  :key="item.id"
                  class="sm-row-between"
                  style="gap: 10px; padding: 8px; border-radius: 6px; background: var(--sm-bg); border: 1px solid var(--sm-border)"
                >
                  <div class="sm-flex-gap" style="min-width: 0; flex: 1">
                    <button
                      v-if="item.kind === 'image' && (item.thumbDataUrl || item.previewUrl)"
                      type="button"
                      title="Zum Zuschneiden &amp; Drehen antippen"
                      style="width: 96px; height: 128px; flex-shrink: 0; display: flex; align-items: center; justify-content: center; overflow: hidden; border-radius: 6px; background: #fff; border: 1px solid var(--sm-border); padding: 2px; cursor: pointer"
                      :disabled="isRoundBusy(round.id)"
                      @click="openCropModal(round.id, item.id)"
                    >
                      <img
                        :src="item.thumbDataUrl || item.previewUrl!"
                        :alt="item.file.name"
                        style="max-width: 100%; max-height: 100%; object-fit: contain"
                      />
                    </button>
                    <div
                      v-else
                      style="width: 96px; height: 128px; flex-shrink: 0; display: flex; align-items: center; justify-content: center; border-radius: 6px; background: var(--sm-bg-hover); border: 1px solid var(--sm-border); font-weight: 700; font-size: 13px"
                    >
                      PDF
                    </div>
                    <div style="min-width: 0">
                      <div style="font-size: 13px; font-weight: 500; overflow: hidden; text-overflow: ellipsis; white-space: nowrap">
                        {{ idx + 1 }}. {{ item.file.name }}
                      </div>
                      <div class="sm-muted" style="font-size: 12px">
                        {{ formatFileSize(item.file.size) }}
                        <span v-if="item.kind === 'image' && item.rotationDeg !== 0"> · {{ item.rotationDeg }}° gedreht</span>
                        <span v-if="item.kind === 'image' && item.cropSource === 'manual'"> · Zugeschnitten</span>
                        <span v-else-if="item.kind === 'image' && item.cropSource === 'auto' && autoCrop"> · Auto-Zuschnitt</span>
                      </div>
                    </div>
                  </div>

                  <div class="sm-flex-gap" style="flex-shrink: 0; flex-wrap: wrap; justify-content: flex-end">
                    <button
                      v-if="item.kind === 'image'"
                      type="button"
                      class="sm-btn sm-btn-sm"
                      title="Zuschneiden &amp; Trapezkorrektur"
                      :disabled="isRoundBusy(round.id)"
                      @click="openCropModal(round.id, item.id)"
                    >
                      Zuschneiden
                    </button>
                    <button
                      v-if="item.kind === 'image'"
                      type="button"
                      class="sm-btn sm-btn-sm"
                      title="90° drehen"
                      :disabled="isRoundBusy(round.id)"
                      @click="rotateStagedItem(round.id, item.id)"
                    >
                      ↻ 90°
                    </button>
                    <button
                      type="button"
                      class="sm-btn sm-btn-sm"
                      title="Nach oben"
                      :disabled="idx === 0 || isRoundBusy(round.id)"
                      @click="moveStagedItem(round.id, idx, -1)"
                    >
                      ↑
                    </button>
                    <button
                      type="button"
                      class="sm-btn sm-btn-sm"
                      title="Nach unten"
                      :disabled="idx === getStaged(round.id).length - 1 || isRoundBusy(round.id)"
                      @click="moveStagedItem(round.id, idx, 1)"
                    >
                      ↓
                    </button>
                    <button
                      type="button"
                      class="sm-btn sm-btn-danger sm-btn-sm"
                      title="Entfernen"
                      :disabled="isRoundBusy(round.id)"
                      @click="removeStagedItem(round.id, item.id)"
                    >
                      ✕
                    </button>
                  </div>
                </div>
              </div>

              <button
                type="button"
                class="sm-btn sm-btn-primary"
                :disabled="isRoundBusy(round.id)"
                @click="submitStagedPdf(round)"
              >
                <template v-if="mergingRoundId === round.id">PDF wird erstellt …</template>
                <template v-else-if="uploadingRoundId === round.id">Wird hochgeladen …</template>
                <template v-else>Als 1 PDF abgeben ({{ getStaged(round.id).length }})</template>
              </button>
            </div>
        </template>
      </div>
      </template>

      <!-- Noten-Ansicht: eigene bewertete Arbeiten + Endnote je Kurs -->
      <template v-else>
        <div v-if="gradesError" class="sm-alert sm-alert-error">{{ gradesError }}</div>

        <div v-if="loadingGrades" class="sm-card sm-muted">Lade Noten …</div>

        <div v-else-if="gradeCourses.length === 0" class="sm-card sm-muted">
          Für dich liegen noch keine bewerteten Schularbeiten oder Tests vor.
        </div>

        <div v-for="gradeCourse in gradeCourses" :key="gradeCourse.courseId" class="sm-card">
          <div class="sm-row-between" style="margin-bottom: 10px; flex-wrap: wrap; gap: 8px">
            <div>
              <h3 style="margin: 0; font-size: 17px">
                {{ gradeCourse.className }} · {{ gradeCourse.subject }}
              </h3>
              <div class="sm-muted" style="font-size: 13px">Schuljahr {{ gradeCourse.schoolYear }}</div>
            </div>
            <span
              v-if="gradeCourse.finalGrade"
              class="sm-badge sm-badge-graded"
              style="font-size: 14px; padding: 6px 12px"
            >
              Endnote {{ gradeCourse.finalGrade.semester }}. Halbjahr:
              {{ gradeCourse.finalGrade.grade }} · {{ gradeLabel(gradeCourse.finalGrade.grade) }}
            </span>
          </div>

          <div v-if="gradeCourse.assessments.length === 0" class="sm-muted" style="font-size: 13px">
            Noch keine bewerteten Schularbeiten oder Tests in diesem Kurs.
          </div>
          <div v-else class="sm-table-wrap">
            <table class="sm-table">
              <thead>
                <tr>
                  <th>Arbeit</th>
                  <th style="width: 130px">Art</th>
                  <th style="width: 110px">Datum</th>
                  <th style="width: 130px">Punkte</th>
                  <th style="width: 150px">Note</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="grade in gradeCourse.assessments" :key="grade.assessmentId">
                  <td style="font-weight: 600">{{ grade.title }}</td>
                  <td>
                    <span class="sm-badge" :class="assessmentTypeBadgeClass(grade.type)">
                      {{ assessmentTypeLabel(grade.type) }}
                    </span>
                  </td>
                  <td>{{ formatDateDe(grade.date) }}</td>
                  <td>
                    <span v-if="grade.isAbsent" class="sm-badge sm-badge-missing">Entschuldigt</span>
                    <span v-else>{{ formatNumber(grade.points, 2) }} / {{ formatNumber(grade.maxPoints, 2) }}</span>
                  </td>
                  <td>
                    <span
                      v-if="grade.grade !== null"
                      class="sm-badge"
                      :class="gradeBadgeClass(grade.grade)"
                      :title="gradeLabel(grade.grade)"
                    >
                      {{ grade.grade }} · {{ gradeLabel(grade.grade) }}
                    </span>
                    <span v-else class="sm-muted">–</span>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
      </template>
    </main>

    <DocumentCropModal
      v-if="cropTarget && activeCropItem && activeCropItem.kind === 'image'"
      :file="activeCropItem.file"
      :rotation-deg="activeCropItem.rotationDeg"
      :auto-portrait="!activeCropItem.rotationManual"
      :initial-corners="activeCropItem.cropCorners"
      @close="cropTarget = null"
      @apply="applyCropToStagedItem"
    />
  </div>
</template>
