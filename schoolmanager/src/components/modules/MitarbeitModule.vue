<script setup lang="ts">
import { computed, inject, reactive, ref, watch } from 'vue';
import { api } from '../../api/client';
import { formatDateDe, formatNumber, participationLabel } from '../../utils/grades';
import {
  PARTICIPATION_HINTS,
  hasHintInComment,
  toggleHintInComment,
} from '../../utils/participation-hints';
import { createSaveQueue } from '../../utils/save-queue';
import { STUDENT_INFO_KEY } from '../../utils/student-info-context';
import SaveStatus from './SaveStatus.vue';
import type {
  Course,
  ParticipationMatrix,
  ParticipationMatrixStudent,
  ParticipationMatrixWeek,
  ParticipationValue,
  ParticipationWeek,
} from '../../types';

const props = defineProps<{
  course: Course;
}>();

const openStudentInfo = inject(STUDENT_INFO_KEY, null);
const viewMode = ref<'matrix' | 'week'>('matrix');

const loading = ref(false);
const error = ref<string | null>(null);
const queue = createSaveQueue();

// Matrix state
const matrix = ref<ParticipationMatrix | null>(null);
const matrixEndDate = ref<string>(todayIso());
const matrixSpan = ref<'6' | '10' | '16' | 'all'>('10');
const matrixSearch = ref('');
const matrixSort = ref<'name' | 'score'>('name');

// Single-week state
const week = ref<ParticipationWeek | null>(null);
const focusDate = ref<string>(todayIso());
const commentDrafts = reactive<Record<string, string>>({});

// Note / Hint modal state (works for both matrix cells and single-week rows)
const noteModal = ref<{
  studentUid: string;
  displayName: string;
  weekKey: string;
  date: string;
  weekLabel: string;
  value: ParticipationValue | null;
  comment: string;
} | null>(null);

watch(
  () => props.course.id,
  () => {
    focusDate.value = todayIso();
    matrixEndDate.value = todayIso();
    noteModal.value = null;
    if (viewMode.value === 'matrix') {
      void loadMatrix();
    } else {
      void loadWeek();
    }
  },
  { immediate: true },
);

watch(viewMode, (next) => {
  noteModal.value = null;
  if (next === 'matrix') {
    void loadMatrix();
  } else {
    void loadWeek();
  }
});

function todayIso(): string {
  const now = new Date();
  const y = now.getFullYear();
  const m = String(now.getMonth() + 1).padStart(2, '0');
  const d = String(now.getDate()).padStart(2, '0');
  return `${y}-${m}-${d}`;
}

function shiftIsoDate(iso: string, days: number): string {
  const base = new Date(`${iso}T12:00:00`);
  if (Number.isNaN(base.getTime())) return iso;
  base.setDate(base.getDate() + days);
  const y = base.getFullYear();
  const m = String(base.getMonth() + 1).padStart(2, '0');
  const d = String(base.getDate()).padStart(2, '0');
  return `${y}-${m}-${d}`;
}

function shortDate(iso: string): string {
  const parts = iso.split('-');
  if (parts.length !== 3) return iso;
  return `${parts[2]}.${parts[1]}.`;
}

// ---------------------------------------------------------------------------
// Matrix loading & saving
// ---------------------------------------------------------------------------

async function loadMatrix(silent = false) {
  if (!silent) loading.value = true;
  await queue.idle();
  if (!silent) queue.reset();
  error.value = null;
  try {
    const mode = matrixSpan.value === 'all' ? 'all' : 'window';
    const weeks = matrixSpan.value === 'all' ? undefined : Number(matrixSpan.value);
    matrix.value = await api.getParticipationMatrix(props.course.id, {
      endDate: matrixEndDate.value,
      weeks,
      mode,
    });
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Mitarbeits-Tabelle konnte nicht geladen werden.';
    matrix.value = null;
  } finally {
    loading.value = false;
  }
}

function shiftMatrixWindow(weeksDelta: number) {
  if (matrixSpan.value === 'all') {
    matrixSpan.value = '10';
  }
  matrixEndDate.value = shiftIsoDate(matrixEndDate.value, weeksDelta * 7);
  void loadMatrix();
}

function goToMatrixCurrent() {
  matrixEndDate.value = todayIso();
  void loadMatrix();
}

function onMatrixSpanChange() {
  void loadMatrix();
}

const visibleMatrixStudents = computed<ParticipationMatrixStudent[]>(() => {
  if (!matrix.value) return [];
  const q = matrixSearch.value.trim().toLowerCase();
  let list = q
    ? matrix.value.students.filter((s) => s.displayName.toLowerCase().includes(q))
    : [...matrix.value.students];
  if (matrixSort.value === 'score') {
    list.sort((a, b) => {
      const sa = a.score ?? 99;
      const sb = b.score ?? 99;
      if (sb !== sa) return sb - sa;
      return a.displayName.localeCompare(b.displayName, 'de');
    });
  } else {
    list.sort((a, b) => a.displayName.localeCompare(b.displayName, 'de'));
  }
  return list;
});

const pendingCellValues = new Map<string, ParticipationValue>();

function setMatrixValue(student: ParticipationMatrixStudent, wk: ParticipationMatrixWeek, value: ParticipationValue) {
  const cellKey = `${student.studentUid}:${wk.key}`;
  if (pendingCellValues.get(cellKey) === value) return;
  pendingCellValues.set(cellKey, value);

  const courseId = props.course.id;
  const existingComment = student.entries[wk.key]?.comment ?? '';
  void queue.enqueue(cellKey, async () => {
    try {
      const res = await api.setParticipation(courseId, {
        studentUid: student.studentUid,
        date: wk.date,
        value,
        comment: existingComment,
        commentOnly: false,
      });
      applySingleWeekResponseToMatrix(wk.key, res);
    } catch (e) {
      throw new Error(`${student.displayName}: ${e instanceof Error ? e.message : 'Mitarbeit konnte nicht gespeichert werden.'}`);
    } finally {
      if (pendingCellValues.get(cellKey) === value) {
        pendingCellValues.delete(cellKey);
      }
    }
  });
}

function applySingleWeekResponseToMatrix(weekKey: string, res: ParticipationWeek) {
  if (!matrix.value) return;
  matrix.value.totals = res.totals;
  matrix.value.courseScore = res.courseScore;

  const resByUid = new Map(res.students.map((s) => [s.studentUid, s]));
  const weekTotals = { plus: 0, tilde: 0, minus: 0 };

  for (const st of matrix.value.students) {
    const updated = resByUid.get(st.studentUid);
    if (!updated) continue;
    st.totals = updated.totals;
    st.score = updated.score;
    if (updated.value) {
      st.entries[weekKey] = {
        value: updated.value,
        comment: updated.comment,
        entryDate: updated.entryDate ?? '',
      };
      weekTotals[updated.value]++;
    } else {
      delete st.entries[weekKey];
    }
  }

  const targetWeek = matrix.value.weeks.find((w) => w.key === weekKey);
  if (targetWeek) {
    targetWeek.totals = weekTotals;
  }
}

// ---------------------------------------------------------------------------
// Single-week loading & saving
// ---------------------------------------------------------------------------

function shiftFocusDate(days: number) {
  focusDate.value = shiftIsoDate(focusDate.value, days);
  void loadWeek();
}

function goToCurrentWeek() {
  focusDate.value = todayIso();
  void loadWeek();
}

async function loadWeek() {
  loading.value = true;
  await queue.idle();
  queue.reset();
  error.value = null;
  try {
    week.value = await api.getParticipation(props.course.id, focusDate.value);
    for (const st of week.value.students) {
      commentDrafts[st.studentUid] = st.comment ?? '';
    }
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Mitarbeit konnte nicht geladen werden.';
    week.value = null;
  } finally {
    loading.value = false;
  }
}

const pendingValues = new Map<string, ParticipationValue>();

function setValue(studentUid: string, value: ParticipationValue) {
  if (pendingValues.get(studentUid) === value) return;
  pendingValues.set(studentUid, value);
  save(studentUid, value, false);
}

function commentChanged(studentUid: string): boolean {
  const row = week.value?.students.find((s) => s.studentUid === studentUid);
  return !!row && (commentDrafts[studentUid] ?? '').trim() !== (row.comment ?? '');
}

function saveComment(studentUid: string) {
  const row = week.value?.students.find((s) => s.studentUid === studentUid);
  if (!row || row.value === null || !commentChanged(studentUid)) return;
  save(studentUid, row.value, true);
}

function save(studentUid: string, value: ParticipationValue, commentOnly: boolean) {
  const courseId = props.course.id;
  const date = focusDate.value;
  void queue.enqueue(studentUid, async () => {
    const row = week.value?.students.find((s) => s.studentUid === studentUid);
    if (commentOnly && (!row?.value || !commentChanged(studentUid))) return;
    const comment = commentDrafts[studentUid] ?? '';
    try {
      const res = await api.setParticipation(courseId, {
        studentUid,
        date,
        value: commentOnly ? row!.value : value,
        comment,
        commentOnly,
      });
      week.value = res;
      const saved = res.students.find((s) => s.studentUid === studentUid);
      if (saved?.value && commentDrafts[studentUid] === comment) {
        commentDrafts[studentUid] = saved.comment ?? '';
      }
    } catch (e) {
      throw new Error(`${row?.displayName ?? studentUid}: ${e instanceof Error ? e.message : 'Mitarbeit konnte nicht gespeichert werden.'}`);
    } finally {
      if (!commentOnly && pendingValues.get(studentUid) === value) pendingValues.delete(studentUid);
    }
  });
}

const weekRangeLabel = computed(() => {
  if (!week.value) return '';
  return `${formatDateDe(week.value.weekStart)} – ${formatDateDe(week.value.weekEnd)}`;
});

const currentWeekIsPast = computed(() => {
  if (!week.value || week.value.isCurrentWeek) return false;
  return week.value.weekEnd < todayIso();
});

// ---------------------------------------------------------------------------
// Note / Hint Modal
// ---------------------------------------------------------------------------

function openMatrixNoteModal(student: ParticipationMatrixStudent, wk: ParticipationMatrixWeek) {
  const existing = student.entries[wk.key];
  noteModal.value = {
    studentUid: student.studentUid,
    displayName: student.displayName,
    weekKey: wk.key,
    date: wk.date,
    weekLabel: `KW ${wk.weekNumber} (${shortDate(wk.weekStart)}–${shortDate(wk.weekEnd)})`,
    value: existing?.value ?? null,
    comment: existing?.comment ?? '',
  };
}

function openWeekNoteModal(studentUid: string, displayName: string, value: ParticipationValue | null) {
  if (!week.value) return;
  const weekKey = `${week.value.weekYear}-W${String(week.value.weekNumber).padStart(2, '0')}`;
  noteModal.value = {
    studentUid,
    displayName,
    weekKey,
    date: focusDate.value,
    weekLabel: `KW ${week.value.weekNumber} (${weekRangeLabel.value})`,
    value,
    comment: commentDrafts[studentUid] ?? '',
  };
}

function toggleModalHint(label: string, defaultValue: ParticipationValue) {
  if (!noteModal.value) return;
  const wasActive = hasHintInComment(noteModal.value.comment, label);
  noteModal.value.comment = toggleHintInComment(noteModal.value.comment, label);
  if (!wasActive && noteModal.value.value === null) {
    noteModal.value.value = defaultValue;
  }
}

function saveNoteModal() {
  const modal = noteModal.value;
  if (!modal) return;
  const courseId = props.course.id;
  const trimmedComment = modal.comment.trim();
  // Falls nur ein Hinweis eingegeben wurde ohne Wert, standardmäßig neutral (~) wählen.
  const valueToSave: ParticipationValue | null =
    modal.value ?? (trimmedComment !== '' ? 'tilde' : null);

  noteModal.value = null;

  if (viewMode.value === 'week') {
    commentDrafts[modal.studentUid] = trimmedComment;
  }

  const queueKey = viewMode.value === 'matrix' ? `${modal.studentUid}:${modal.weekKey}` : modal.studentUid;
  void queue.enqueue(queueKey, async () => {
    try {
      const res = await api.setParticipation(courseId, {
        studentUid: modal.studentUid,
        date: modal.date,
        value: valueToSave,
        comment: trimmedComment,
        commentOnly: valueToSave !== null,
      });
      if (viewMode.value === 'matrix') {
        applySingleWeekResponseToMatrix(modal.weekKey, res);
      } else {
        week.value = res;
        const saved = res.students.find((s) => s.studentUid === modal.studentUid);
        commentDrafts[modal.studentUid] = saved?.comment ?? '';
      }
    } catch (e) {
      throw new Error(`${modal.displayName}: ${e instanceof Error ? e.message : 'Hinweis konnte nicht gespeichert werden.'}`);
    }
  });
}

function clearNoteModalEntry() {
  const modal = noteModal.value;
  if (!modal) return;
  modal.value = null;
  modal.comment = '';
  saveNoteModal();
}
</script>

<template>
  <div>
    <div v-if="error" class="sm-alert sm-alert-error">{{ error }}</div>

    <div class="sm-card">
      <div class="sm-row-between" style="margin-bottom: 12px">
        <div>
          <h3 style="margin: 0 0 4px; font-size: 17px">Mitarbeitsaufzeichnungen</h3>
          <p class="sm-muted" style="margin: 0; font-size: 13px">
            Wöchentliche Mitarbeit (+ / ~ / −) &amp; Hinweise (z. B. Heft vergessen, Schwätzen). Score: 3,0 = neutral.
          </p>
        </div>

        <div class="sm-segmented" role="group" aria-label="Ansicht">
          <button
            type="button"
            class="sm-segmented-btn"
            :class="{ active: viewMode === 'matrix' }"
            @click="viewMode = 'matrix'"
          >
            Tabelle (Wochen)
          </button>
          <button
            type="button"
            class="sm-segmented-btn"
            :class="{ active: viewMode === 'week' }"
            @click="viewMode = 'week'"
          >
            Einzelwoche
          </button>
        </div>
      </div>

      <!-- TABELLE (WOCHEN) -->
      <template v-if="viewMode === 'matrix'">
        <div class="sm-row-between" style="margin-bottom: 10px">
          <div class="sm-flex-gap">
            <button type="button" class="sm-btn sm-btn-sm" @click="shiftMatrixWindow(-4)">← 4 Wochen</button>
            <button type="button" class="sm-btn sm-btn-sm" @click="goToMatrixCurrent">Aktuelle Woche</button>
            <button type="button" class="sm-btn sm-btn-sm" @click="shiftMatrixWindow(4)">4 Wochen →</button>

            <select v-model="matrixSpan" class="sm-select" style="width: auto" @change="onMatrixSpanChange">
              <option value="6">6 Wochen</option>
              <option value="10">10 Wochen</option>
              <option value="16">16 Wochen</option>
              <option value="all">Alle mit Einträgen</option>
            </select>
          </div>

          <div class="sm-flex-gap">
            <select v-model="matrixSort" class="sm-select" style="width: auto">
              <option value="name">Name A–Z</option>
              <option value="score">Score (auffällig zuerst)</option>
            </select>
            <input
              v-model="matrixSearch"
              type="search"
              class="sm-input"
              style="width: 200px"
              placeholder="Schüler suchen …"
            />
          </div>
        </div>

        <div v-if="loading" class="sm-muted">Lade Mitarbeitstabelle …</div>
        <div v-else-if="!matrix" class="sm-muted">Keine Daten verfügbar.</div>
        <template v-else>
          <div class="sm-row-between" style="margin-bottom: 8px">
            <div class="sm-muted">
              Unterrichts-Summe:
              <strong>{{ matrix.totals.plus }}×</strong> Plus ·
              <strong>{{ matrix.totals.tilde }}×</strong> Neutral ·
              <strong>{{ matrix.totals.minus }}×</strong> Minus
              <span v-if="matrix.courseScore !== null">
                · Mitarbeit-Score: <strong>{{ formatNumber(matrix.courseScore, 2) }}</strong>
              </span>
            </div>
            <SaveStatus :queue="queue" />
          </div>

          <div class="sm-sheet-wrap">
            <table class="sm-sheet">
              <thead>
                <tr>
                  <th class="sm-sheet-sticky-col">Schüler</th>
                  <th style="text-align: center; white-space: nowrap">+/~/−</th>
                  <th style="text-align: center; width: 64px">Score</th>
                  <th
                    v-for="wk in matrix.weeks"
                    :key="wk.key"
                    style="text-align: center"
                    :class="{ 'sm-sheet-col-current': wk.isCurrentWeek }"
                    :title="`${formatDateDe(wk.weekStart)} – ${formatDateDe(wk.weekEnd)}`"
                  >
                    <div>KW {{ wk.weekNumber }}</div>
                    <div class="sm-muted" style="font-size: 11px; font-weight: 400">
                      {{ shortDate(wk.weekStart) }}
                    </div>
                  </th>
                </tr>
              </thead>
              <tbody>
                <tr v-if="visibleMatrixStudents.length === 0">
                  <td :colspan="3 + matrix.weeks.length" class="sm-muted" style="text-align: center; padding: 18px">
                    Keine Schüler in diesem Unterricht.
                  </td>
                </tr>
                <tr v-for="st in visibleMatrixStudents" :key="st.studentUid">
                  <td class="sm-sheet-sticky-col">
                    <button
                      v-if="openStudentInfo"
                      type="button"
                      class="sm-student-link"
                      @click="openStudentInfo(st.studentUid, st.displayName)"
                    >
                      {{ st.displayName }}
                    </button>
                    <template v-else>{{ st.displayName }}</template>
                  </td>
                  <td style="text-align: center; white-space: nowrap" class="sm-muted">
                    {{ st.totals.plus }}/{{ st.totals.tilde }}/{{ st.totals.minus }}
                  </td>
                  <td style="text-align: center">
                    <span
                      v-if="st.score !== null"
                      class="sm-badge"
                      :class="st.score <= 2.5 ? 'sm-badge-graded' : st.score <= 3.5 ? 'sm-badge-open' : 'sm-badge-missing'"
                    >
                      {{ formatNumber(st.score, 2) }}
                    </span>
                    <span v-else class="sm-muted">–</span>
                  </td>
                  <td
                    v-for="wk in matrix.weeks"
                    :key="wk.key"
                    class="sm-sheet-cell"
                    :class="{ 'sm-sheet-col-current': wk.isCurrentWeek }"
                  >
                    <div class="sm-mini-pills">
                      <button
                        v-for="val in (['plus', 'tilde', 'minus'] as ParticipationValue[])"
                        :key="val"
                        type="button"
                        class="sm-mini-pill"
                        :class="[
                          `sm-mini-pill-${val}`,
                          { selected: st.entries[wk.key]?.value === val },
                        ]"
                        :title="`${st.displayName} · KW ${wk.weekNumber}: ${participationLabel(val)}`"
                        @click="setMatrixValue(st, wk, val)"
                      >
                        {{ participationLabel(val) }}
                      </button>
                      <button
                        type="button"
                        class="sm-cell-note-btn"
                        :class="{ 'has-note': !!st.entries[wk.key]?.comment }"
                        :title="st.entries[wk.key]?.comment || 'Hinweis hinzufügen (z. B. Heft vergessen, Schwätzen)'"
                        @click="openMatrixNoteModal(st, wk)"
                      >
                        ✎
                      </button>
                    </div>
                    <span
                      v-if="st.entries[wk.key]?.comment"
                      class="sm-cell-note-tag"
                      :title="st.entries[wk.key]?.comment ?? ''"
                      @click="openMatrixNoteModal(st, wk)"
                    >
                      {{ st.entries[wk.key]?.comment }}
                    </span>
                  </td>
                </tr>
              </tbody>
              <tfoot>
                <tr>
                  <td class="sm-sheet-sticky-col">Summe ({{ matrix.students.length }})</td>
                  <td style="text-align: center">
                    {{ matrix.totals.plus }}/{{ matrix.totals.tilde }}/{{ matrix.totals.minus }}
                  </td>
                  <td style="text-align: center">
                    {{ matrix.courseScore !== null ? formatNumber(matrix.courseScore, 2) : '–' }}
                  </td>
                  <td
                    v-for="wk in matrix.weeks"
                    :key="wk.key"
                    style="text-align: center"
                    :class="{ 'sm-sheet-col-current': wk.isCurrentWeek }"
                    class="sm-muted"
                  >
                    {{ wk.totals.plus }}/{{ wk.totals.tilde }}/{{ wk.totals.minus }}
                  </td>
                </tr>
              </tfoot>
            </table>
          </div>
        </template>
      </template>

      <!-- EINZELWOCHE -->
      <template v-else>
        <div class="sm-row-between" style="margin-bottom: 10px">
          <div class="sm-muted">
            {{ weekRangeLabel || '…' }}
            <span v-if="week?.isCurrentWeek" class="sm-badge sm-badge-open" style="margin-left: 6px">Aktuelle Woche</span>
            <span v-else-if="currentWeekIsPast" class="sm-badge sm-badge-late" style="margin-left: 6px">Vergangene Woche</span>
          </div>
          <div class="sm-flex-gap">
            <button type="button" class="sm-btn sm-btn-sm" @click="shiftFocusDate(-7)">← Vorwoche</button>
            <button type="button" class="sm-btn sm-btn-sm" @click="goToCurrentWeek">Aktuelle Woche</button>
            <button type="button" class="sm-btn sm-btn-sm" @click="shiftFocusDate(7)">Folgewoche →</button>
          </div>
        </div>

        <div v-if="loading" class="sm-muted">Lade Mitarbeit …</div>
        <div v-else-if="!week" class="sm-muted">Keine Daten verfügbar.</div>

        <template v-else>
          <div class="sm-row-between" style="margin-bottom: 10px">
            <div class="sm-muted">
              Unterrichts-Summe:
              <strong>{{ week.totals.plus }}×</strong> Plus ·
              <strong>{{ week.totals.tilde }}</strong> Neutral ·
              <strong>{{ week.totals.minus }}</strong> Minus
              <span v-if="week.courseScore !== null"> · Mitarbeit-Score: <strong>{{ formatNumber(week.courseScore, 2) }}</strong></span>
            </div>
          </div>

          <SaveStatus :queue="queue" />
          <div class="sm-table-wrap">
            <table class="sm-table">
              <thead>
                <tr>
                  <th>Schüler</th>
                  <th style="width: 150px">Diese Woche</th>
                  <th>Kommentar &amp; Hinweise</th>
                  <th style="width: 170px">Summe (+/~/−)</th>
                  <th style="width: 90px">Score</th>
                </tr>
              </thead>
              <tbody>
                <tr v-if="week.students.length === 0">
                  <td colspan="5" class="sm-muted" style="text-align: center; padding: 18px">
                    Keine Schüler in diesem Unterricht.
                  </td>
                </tr>
                <tr v-for="st in week.students" :key="st.studentUid">
                  <td style="font-weight: 600">
                    <button
                      v-if="openStudentInfo"
                      type="button"
                      class="sm-student-link"
                      @click="openStudentInfo(st.studentUid, st.displayName)"
                    >
                      {{ st.displayName }}
                    </button>
                    <template v-else>{{ st.displayName }}</template>
                  </td>
                  <td>
                    <div class="sm-grade-pills">
                      <button
                        v-for="val in (['plus', 'tilde', 'minus'] as ParticipationValue[])"
                        :key="val"
                        type="button"
                        class="sm-grade-pill"
                        :class="{ selected: st.value === val }"
                        :title="`Mitarbeit: ${participationLabel(val)}`"
                        @click="setValue(st.studentUid, val)"
                      >
                        {{ participationLabel(val) }}
                      </button>
                    </div>
                  </td>
                  <td style="min-width: 240px">
                    <div class="sm-flex-gap" style="flex-wrap: nowrap">
                      <input
                        v-model="commentDrafts[st.studentUid]"
                        type="text"
                        class="sm-input"
                        placeholder="Kommentar …"
                        maxlength="512"
                        @keydown.enter.prevent="saveComment(st.studentUid)"
                        @blur="saveComment(st.studentUid)"
                      />
                      <button
                        type="button"
                        class="sm-btn sm-btn-sm"
                        title="Schnell-Hinweise auswählen (z. B. Heft vergessen, Schwätzen)"
                        @click="openWeekNoteModal(st.studentUid, st.displayName, st.value)"
                      >
                        Hinweise
                      </button>
                    </div>
                    <div v-if="st.value === null && commentChanged(st.studentUid)" class="sm-muted" style="font-size: 12px">
                      Wird zusammen mit + / ~ / − gespeichert.
                    </div>
                  </td>
                  <td class="sm-muted">
                    {{ st.totals.plus }}× + · {{ st.totals.tilde }}× ~ · {{ st.totals.minus }}× −
                  </td>
                  <td>
                    <span
                      v-if="st.score !== null"
                      class="sm-badge"
                      :class="st.score <= 2.5 ? 'sm-badge-graded' : st.score <= 3.5 ? 'sm-badge-open' : 'sm-badge-missing'"
                      :title="`Mitarbeit-Score 1–5 (3,0 = neutral)`"
                    >
                      {{ formatNumber(st.score, 2) }}
                    </span>
                    <span v-else class="sm-muted">–</span>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </template>
      </template>
    </div>

    <!-- Hinweis-/Kommentar-Modal -->
    <div v-if="noteModal" class="sm-modal-backdrop" @click.self="noteModal = null">
      <div class="sm-modal" style="max-width: 520px">
        <h2>{{ noteModal.displayName }} · {{ noteModal.weekLabel }}</h2>

        <div class="sm-field">
          <label>Mitarbeit</label>
          <div class="sm-flex-gap">
            <div class="sm-grade-pills">
              <button
                v-for="val in (['plus', 'tilde', 'minus'] as ParticipationValue[])"
                :key="val"
                type="button"
                class="sm-grade-pill"
                :class="{ selected: noteModal.value === val }"
                @click="noteModal.value = noteModal.value === val ? null : val"
              >
                {{ participationLabel(val) }}
              </button>
            </div>
            <button
              v-if="noteModal.value !== null"
              type="button"
              class="sm-btn sm-btn-sm"
              @click="clearNoteModalEntry"
            >
              Eintrag entfernen
            </button>
          </div>
        </div>

        <div class="sm-field">
          <label>Schnell-Hinweise (anklicken zum Hinzufügen/Entfernen)</label>
          <div class="sm-hint-chips">
            <button
              v-for="hint in PARTICIPATION_HINTS"
              :key="hint.label"
              type="button"
              class="sm-hint-chip"
              :class="{ active: hasHintInComment(noteModal.comment, hint.label) }"
              @click="toggleModalHint(hint.label, hint.defaultValue)"
            >
              {{ hint.label }}
            </button>
          </div>
        </div>

        <div class="sm-field">
          <label>Hinweis / Kommentar</label>
          <input
            v-model="noteModal.comment"
            type="text"
            class="sm-input"
            maxlength="512"
            placeholder="z. B. Heft vergessen, Schwätzen …"
            @keydown.enter.prevent="saveNoteModal"
          />
        </div>

        <div class="sm-flex-gap" style="justify-content: flex-end; margin-top: 16px">
          <button type="button" class="sm-btn" @click="noteModal = null">Abbrechen</button>
          <button type="button" class="sm-btn sm-btn-primary" @click="saveNoteModal">Speichern</button>
        </div>
      </div>
    </div>
  </div>
</template>
