<script setup lang="ts">
import { computed, inject, nextTick, reactive, ref, watch } from 'vue';
import { api } from '../../api/client';
import { formatDateDe } from '../../utils/grades';
import { parseThreshold } from '../../utils/assessment-grade';
import { createSaveQueue } from '../../utils/save-queue';
import { STUDENT_INFO_KEY } from '../../utils/student-info-context';
import SaveStatus from './SaveStatus.vue';
import type {
  HomeworkMatrix,
  HomeworkMatrixCell,
  HomeworkMatrixRound,
  HomeworkMatrixStudent,
  HueRound,
} from '../../types';

const props = defineProps<{
  courseId: number;
  refreshKey?: number;
}>();

const emit = defineEmits<{
  openRound: [roundId: number, studentUid?: string];
  roundCreated: [round: HueRound];
}>();

const openStudentInfo = inject(STUDENT_INFO_KEY, null);
const loading = ref(false);
const error = ref<string | null>(null);
const matrix = ref<HomeworkMatrix | null>(null);
const sortBy = ref<'missing' | 'name'>('missing');
const filterMode = ref<'all' | 'missingOnly'>('all');
const search = ref('');
const queue = createSaveQueue();

// Reihenfolge der Zeilen wird nur beim Laden bzw. Umsortieren festgelegt, damit Zeilen beim
// Eintragen (Fehlt-Zähler ändert sich) nicht unter dem Cursor wegspringen.
const rowOrder = ref<string[]>([]);

watch(
  () => [props.courseId, props.refreshKey] as const,
  () => {
    void loadMatrix();
  },
  { immediate: true },
);

watch(sortBy, () => computeRowOrder());

async function loadMatrix(silent = false) {
  if (!silent) loading.value = true;
  await queue.idle();
  if (!silent) queue.reset();
  error.value = null;
  try {
    matrix.value = await api.getHomeworkMatrix(props.courseId);
    if (!silent) computeRowOrder();
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Hausübungs-Übersicht konnte nicht geladen werden.';
    if (!silent) matrix.value = null;
  } finally {
    loading.value = false;
  }
}

let refreshScheduled = false;
/** Lädt Zähler und Status nach, sobald alle Speichervorgänge durch sind (einmal je Schwung). */
function refreshSoon() {
  if (refreshScheduled) return;
  refreshScheduled = true;
  void queue.idle().then(async () => {
    refreshScheduled = false;
    await loadMatrix(true);
  });
}

function computeRowOrder() {
  if (!matrix.value) {
    rowOrder.value = [];
    return;
  }
  const list = [...matrix.value.students];
  if (sortBy.value === 'missing') {
    list.sort((a, b) => {
      if (b.missingCount !== a.missingCount) return b.missingCount - a.missingCount;
      if (b.overdueCount !== a.overdueCount) return b.overdueCount - a.overdueCount;
      return a.displayName.localeCompare(b.displayName, 'de');
    });
  } else {
    list.sort((a, b) => a.displayName.localeCompare(b.displayName, 'de'));
  }
  rowOrder.value = list.map((s) => s.studentUid);
}

const studentsWithMissingCount = computed(() => {
  if (!matrix.value) return 0;
  return matrix.value.students.filter((s) => s.missingCount > 0 || s.overdueCount > 0).length;
});

const hasAnyPointsRound = computed(() => {
  if (!matrix.value) return false;
  return matrix.value.rounds.some((r) => r.maxPoints > 0);
});

const visibleStudents = computed<HomeworkMatrixStudent[]>(() => {
  if (!matrix.value) return [];
  const q = search.value.trim().toLowerCase();
  const position = new Map(rowOrder.value.map((uid, i) => [uid, i]));
  return matrix.value.students
    .filter((s) => {
      if (filterMode.value === 'missingOnly' && s.missingCount === 0 && s.overdueCount === 0) return false;
      if (q && !s.displayName.toLowerCase().includes(q)) return false;
      return true;
    })
    .sort((a, b) => (position.get(a.studentUid) ?? 1e9) - (position.get(b.studentUid) ?? 1e9));
});

function shortDate(iso: string): string {
  const parts = iso.split('-');
  if (parts.length !== 3) return iso;
  return `${parts[2]}.${parts[1]}.`;
}

/** Eingaben für „nicht gemacht“ im Punktefeld (zählt wie 0 Punkte). */
const NOT_DONE_TOKENS = ['x', '-', 'n', 'f', '✗', '–'];
const NOT_DONE_LABEL = 'x';

function isNotDoneInput(raw: string): boolean {
  return NOT_DONE_TOKENS.includes(raw.trim().toLowerCase());
}

/** Wert im Punktefeld: Punkte, „x“ für nicht gemacht oder leer. */
function pointsValue(cell: HomeworkMatrixCell | undefined): string {
  if (!cell) return '';
  if (cell.notDone) return NOT_DONE_LABEL;
  return cell.grade === null ? '' : String(cell.grade);
}

/** Kurzer Status für leere Punktefelder und Prüf-Knöpfe. */
function statusHint(cell: HomeworkMatrixCell | undefined): string {
  if (!cell) return '';
  if (cell.status === 'missing') return 'fehlt';
  if (cell.status === 'overdue') return 'offen';
  if (cell.status === 'late') return 'Versp.';
  if (cell.status === 'submitted') return 'Abg.';
  return '';
}

function cellClass(cell: HomeworkMatrixCell | undefined): string {
  if (!cell) return 'sm-hw-cell-open';
  if (cell.notDone) return 'sm-hw-cell-missing sm-hw-cell-notdone';
  if (cell.status === 'missing') return 'sm-hw-cell-missing';
  if (cell.status === 'overdue') return 'sm-hw-cell-overdue';
  if (cell.status === 'checked') return 'sm-hw-cell-checked';
  if (cell.status === 'late') return 'sm-hw-cell-late';
  if (cell.status === 'submitted') return 'sm-hw-cell-submitted';
  if (cell.status === 'graded' && cell.grade !== null) {
    if (cell.grade === 0) return 'sm-hw-cell-graded-zero';
    if (cell.maxPoints > 0 && cell.grade >= cell.maxPoints) return 'sm-hw-cell-graded-full';
    return 'sm-hw-cell-graded-part';
  }
  return 'sm-hw-cell-open';
}

function cellTitle(round: HomeworkMatrixRound, cell: HomeworkMatrixCell | undefined): string {
  const header = `${round.title} (Frist ${formatDateDe(round.dueDate)})`;
  if (!cell) return header;
  const manual = cell.uploadedAt === null ? ' – ohne Abgabe eingetragen' : '';
  let text: string;
  if (cell.notDone) text = `Nicht gemacht (zählt wie 0/${cell.maxPoints} Punkte)`;
  else if (cell.status === 'overdue') text = 'Offen – noch nicht beurteilt (zählt nicht)';
  else if (cell.status === 'graded' && cell.grade !== null) {
    text = `${cell.grade}/${cell.maxPoints} Punkte${cell.isLate ? ' (verspätet)' : ''}${manual}`;
  } else if (cell.status === 'checked') text = `Geprüft${manual}`;
  else if (cell.status === 'late') text = 'Verspätet abgegeben (unbewertet)';
  else if (cell.status === 'submitted') text = 'Abgegeben (unbewertet)';
  else text = 'Offen';
  const returned = cell.gradedAt !== null && cell.returnedAt === null ? ' · noch nicht zurückgegeben' : '';
  const comment = cell.comment ? `\nKommentar: ${cell.comment}` : '';
  return `${header}: ${text}${returned}${comment}`;
}

// ---------------------------------------------------------------------------
// Direkt eintragen (auch ohne Abgabe)
// ---------------------------------------------------------------------------

function cellKey(student: HomeworkMatrixStudent, round: HomeworkMatrixRound): string {
  return `${student.studentUid}:${round.id}`;
}

function savePoints(student: HomeworkMatrixStudent, round: HomeworkMatrixRound, event: Event) {
  const key = cellKey(student, round);
  const cell = student.cells[String(round.id)];
  const input = event.target as HTMLInputElement;
  const raw = input.value.trim();
  const label = `${student.displayName} · ${round.title}`;

  const previous = cell?.grade ?? null;
  const previousNotDone = cell?.notDone ?? false;
  const notDone = isNotDoneInput(raw);
  if (notDone) {
    if (cell?.uploadedAt) {
      queue.fail(key, `${label}: Es liegt eine Abgabe vor – bitte Punkte eintragen (0 = sehr schlecht gemacht).`);
      return;
    }
    queue.clear(key);
    input.value = NOT_DONE_LABEL;
    if (previousNotDone) return;
  } else if (raw === '') {
    queue.clear(key);
    if (previous === null) return;
  } else {
    const normalized = raw.replace(',', '.');
    const value = Number(normalized);
    if (!Number.isFinite(value) || value < 0 || value > round.maxPoints) {
      queue.fail(
        key,
        `${label}: Punkte 0–${round.maxPoints} (auch z. B. 1,5) eingeben oder x / - / n / f für „nicht gemacht“.`,
      );
      return;
    }
    const rounded = Math.round(value * 100) / 100;
    queue.clear(key);
    if (rounded === previous && !previousNotDone) return;
  }

  const grade = notDone ? 0 : raw === '' ? null : Math.round(Number(raw.replace(',', '.')) * 100) / 100;
  const comment = cell?.comment ?? '';
  void queue.enqueue(key, async () => {
    try {
      if (notDone) {
        await api.markStudentNotDone(round.id, student.studentUid, comment);
      } else if (grade === null) {
        await api.clearStudentGrade(round.id, student.studentUid);
      } else {
        await api.gradeStudent(round.id, student.studentUid, grade, comment);
      }
    } catch (e) {
      throw new Error(`${label}: ${e instanceof Error ? e.message : 'Punkte konnten nicht gespeichert werden.'}`);
    }
    if (cell) {
      cell.grade = grade;
      cell.notDone = notDone;
      cell.gradedAt = grade === null ? null : Date.now();
    }
    refreshSoon();
  });
}

function toggleChecked(student: HomeworkMatrixStudent, round: HomeworkMatrixRound) {
  const key = cellKey(student, round);
  const cell = student.cells[String(round.id)];
  const isChecked = cell?.status === 'checked';
  const label = `${student.displayName} · ${round.title}`;
  if (cell) {
    // Sofort sichtbar umschalten; der Nachlade-Schritt setzt den echten Status.
    cell.status = isChecked
      ? cell.uploadedAt !== null
        ? 'submitted'
        : round.isPastDue
          ? 'overdue'
          : 'open'
      : 'checked';
    cell.gradedAt = isChecked ? null : Date.now();
  }
  void queue.enqueue(key, async () => {
    try {
      if (isChecked) {
        await api.clearStudentGrade(round.id, student.studentUid);
      } else {
        await api.gradeStudent(round.id, student.studentUid, null, cell?.comment ?? '');
      }
    } catch (e) {
      throw new Error(`${label}: ${e instanceof Error ? e.message : 'Konnte nicht gespeichert werden.'}`);
    } finally {
      refreshSoon();
    }
  });
}

/** Enter/Pfeiltasten springen wie in einer Tabellenkalkulation zur Nachbarzelle derselben Spalte. */
function onPointsKeydown(event: KeyboardEvent, rowIndex: number, roundId: number) {
  let delta = 0;
  if (event.key === 'Enter' || event.key === 'ArrowDown') delta = 1;
  else if (event.key === 'ArrowUp') delta = -1;
  if (delta === 0) return;
  event.preventDefault();
  const target = document.querySelector<HTMLInputElement>(
    `#schoolmanager-app [data-hw-cell="${rowIndex + delta}:${roundId}"]`,
  );
  if (target) {
    target.focus();
    target.select();
  } else {
    (event.target as HTMLInputElement).blur();
  }
}

// ---------------------------------------------------------------------------
// Rückgabe
// ---------------------------------------------------------------------------

async function returnRound(round: HomeworkMatrixRound) {
  if (!confirm(`${round.unreturnedCount} Bewertung(en) von „${round.title}“ an die Schüler zurückgeben?`)) return;
  await queue.idle();
  try {
    await api.returnAllSubmissions(round.id);
    await loadMatrix(true);
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Zurückgeben fehlgeschlagen.';
  }
}

// ---------------------------------------------------------------------------
// Hausübung direkt anlegen (manuell, z. B. auf Papier)
// ---------------------------------------------------------------------------

function todayIso(): string {
  const now = new Date();
  return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`;
}

const showQuickAdd = ref(false);
const quickAdd = reactive({ title: '', dueDate: todayIso(), maxPoints: '2', saving: false, error: null as string | null });
const quickAddTitleInput = ref<HTMLInputElement | null>(null);

async function openQuickAdd() {
  showQuickAdd.value = true;
  quickAdd.title = '';
  quickAdd.dueDate = todayIso();
  quickAdd.error = null;
  await nextTick();
  quickAddTitleInput.value?.focus();
}

async function submitQuickAdd() {
  const title = quickAdd.title.trim();
  const parsedMax = parseThreshold(quickAdd.maxPoints);
  if (!title) {
    quickAdd.error = 'Bitte einen Titel eingeben.';
    return;
  }
  if (!/^\d{4}-\d{2}-\d{2}$/.test(quickAdd.dueDate)) {
    quickAdd.error = 'Bitte ein gültiges Datum wählen.';
    return;
  }
  if (parsedMax === null || parsedMax < 0 || parsedMax > 1000) {
    quickAdd.error = 'Maximalpunkte müssen zwischen 0 und 1000 liegen.';
    return;
  }
  const maxPoints = Math.round(parsedMax * 100) / 100;
  quickAdd.saving = true;
  quickAdd.error = null;
  try {
    const fd = new FormData();
    fd.append('courseId', String(props.courseId));
    fd.append('title', title);
    fd.append('dueDate', quickAdd.dueDate);
    fd.append('maxPoints', String(maxPoints));
    // Manuell geführt: Frist darf vergangen sein, keine Benachrichtigung, keine verspätete Abgabe.
    fd.append('manualEntry', '1');
    fd.append('allowLate', '0');
    const { round } = await api.createRound(fd);
    emit('roundCreated', round);
    showQuickAdd.value = false;
    await loadMatrix(true);
  } catch (e) {
    quickAdd.error = e instanceof Error ? e.message : 'Hausübung konnte nicht angelegt werden.';
  } finally {
    quickAdd.saving = false;
  }
}
</script>

<template>
  <div class="sm-card">
    <div v-if="error" class="sm-alert sm-alert-error">{{ error }}</div>

    <div class="sm-row-between" style="margin-bottom: 10px">
      <div class="sm-flex-gap">
        <div class="sm-segmented" role="group" aria-label="Sortierung">
          <button
            type="button"
            class="sm-segmented-btn"
            :class="{ active: sortBy === 'missing' }"
            @click="sortBy = 'missing'"
          >
            Meiste fehlend/offen zuerst
          </button>
          <button
            type="button"
            class="sm-segmented-btn"
            :class="{ active: sortBy === 'name' }"
            @click="sortBy = 'name'"
          >
            Name A–Z
          </button>
        </div>

        <div class="sm-segmented" role="group" aria-label="Filter">
          <button
            type="button"
            class="sm-segmented-btn"
            :class="{ active: filterMode === 'all' }"
            @click="filterMode = 'all'"
          >
            Alle ({{ matrix?.students.length ?? 0 }})
          </button>
          <button
            type="button"
            class="sm-segmented-btn"
            :class="{ active: filterMode === 'missingOnly' }"
            @click="filterMode = 'missingOnly'"
          >
            Mit fehlenden/offenen HÜ ({{ studentsWithMissingCount }})
          </button>
        </div>
      </div>

      <div class="sm-flex-gap">
        <input
          v-model="search"
          type="search"
          class="sm-input"
          style="width: 200px"
          placeholder="Schüler suchen …"
        />
        <button type="button" class="sm-btn sm-btn-sm" @click="openQuickAdd">+ HÜ eintragen</button>
      </div>
    </div>

    <form
      v-if="showQuickAdd"
      class="sm-hw-quickadd"
      @submit.prevent="submitQuickAdd"
    >
      <div class="sm-field" style="flex: 2 1 200px; margin: 0">
        <label>Titel</label>
        <input ref="quickAddTitleInput" v-model="quickAdd.title" class="sm-input" maxlength="255" placeholder="z. B. HÜ S. 42/3" />
      </div>
      <div class="sm-field" style="flex: 1 1 140px; margin: 0">
        <label>Datum / Frist</label>
        <input v-model="quickAdd.dueDate" type="date" class="sm-input" />
      </div>
      <div class="sm-field" style="flex: 0 1 110px; margin: 0">
        <label>Max. Punkte</label>
        <input v-model="quickAdd.maxPoints" type="number" min="0" max="1000" step="any" class="sm-input" />
      </div>
      <div class="sm-flex-gap" style="align-self: flex-end">
        <button type="submit" class="sm-btn sm-btn-primary sm-btn-sm" :disabled="quickAdd.saving">
          {{ quickAdd.saving ? 'Lege an …' : 'Anlegen' }}
        </button>
        <button type="button" class="sm-btn sm-btn-sm" @click="showQuickAdd = false">Abbrechen</button>
      </div>
      <div class="sm-muted" style="flex-basis: 100%; font-size: 12px">
        Für Hausübungen, die ohne Abgabe in der App geführt werden (z. B. im Heft kontrolliert): Das Datum darf in der
        Vergangenheit liegen, Schüler werden nicht benachrichtigt. 0 Punkte = nur „geprüft“ abhaken.
        Angabe, Lösung usw. später über „Bearbeiten“ in der Kartenliste.
      </div>
      <div v-if="quickAdd.error" class="sm-alert sm-alert-error" style="flex-basis: 100%; margin: 0">{{ quickAdd.error }}</div>
    </form>

    <SaveStatus v-if="matrix && matrix.rounds.length > 0" :queue="queue" />

    <div v-if="loading" class="sm-muted">Lade Übersichtstabelle …</div>
    <div v-else-if="!matrix || matrix.rounds.length === 0" class="sm-muted">
      Noch keine Hausübungen vorhanden. Neue über „+ Neue Hausübung“ (mit Abgabe) oder „+ HÜ eintragen“ (ohne Abgabe).
    </div>
    <template v-else>
      <div class="sm-sheet-wrap">
        <table class="sm-sheet">
          <thead>
            <tr>
              <th class="sm-sheet-sticky-col">Schüler</th>
              <th style="text-align: center; width: 68px" title="fehlt = als nicht gemacht (x) eingetragen · offen = noch nicht beurteilt">Fehlt</th>
              <th style="text-align: center; width: 68px">Abg.</th>
              <th v-if="hasAnyPointsRound" style="text-align: center; width: 76px">Punkte</th>
              <th
                v-for="round in matrix.rounds"
                :key="round.id"
                style="min-width: 92px; max-width: 140px; cursor: pointer"
                :title="`${round.title} · Frist ${formatDateDe(round.dueDate)} – Klick öffnet Hausübung`"
                @click="emit('openRound', round.id)"
              >
                <div style="overflow: hidden; text-overflow: ellipsis; white-space: nowrap; max-width: 130px">
                  {{ round.title }}
                </div>
                <div class="sm-muted" style="font-size: 11px; font-weight: 400">
                  {{ shortDate(round.dueDate) }}
                  <span v-if="round.maxPoints > 0">· {{ round.maxPoints }}P</span>
                  <span v-else>· ✓</span>
                </div>
              </th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="visibleStudents.length === 0">
              <td :colspan="4 + matrix.rounds.length" class="sm-muted" style="text-align: center; padding: 18px">
                Keine passenden Schüler gefunden.
              </td>
            </tr>
            <tr v-for="(st, rowIndex) in visibleStudents" :key="st.studentUid">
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
              <td style="text-align: center">
                <span
                  v-if="st.missingCount > 0"
                  class="sm-badge"
                  :class="st.missingCount >= 3 ? 'sm-badge-missing' : 'sm-badge-late'"
                  :title="`${st.missingCount} × nicht gemacht (zählt wie 0 Punkte)`"
                >
                  {{ st.missingCount }}
                </span>
                <span v-else class="sm-muted">0</span>
                <div
                  v-if="st.overdueCount > 0"
                  class="sm-muted"
                  style="font-size: 11px"
                  :title="`${st.overdueCount} × noch nicht beurteilt (zählt nicht)`"
                >
                  +{{ st.overdueCount }} offen
                </div>
              </td>
              <td style="text-align: center" class="sm-muted">
                {{ st.submittedCount }}/{{ matrix.rounds.length }}
              </td>
              <td v-if="hasAnyPointsRound" style="text-align: center" class="sm-muted">
                <template v-if="st.pointsPossible > 0">{{ st.pointsEarned }}/{{ st.pointsPossible }}</template>
                <template v-else>–</template>
              </td>
              <td v-for="round in matrix.rounds" :key="round.id" style="text-align: center">
                <div class="sm-hw-cell-wrap">
                  <input
                    v-if="round.maxPoints > 0"
                    type="text"
                    autocomplete="off"
                    maxlength="7"
                    class="sm-hw-cell sm-hw-cell-input"
                    :class="cellClass(st.cells[String(round.id)])"
                    :value="pointsValue(st.cells[String(round.id)])"
                    :placeholder="statusHint(st.cells[String(round.id)])"
                    :title="cellTitle(round, st.cells[String(round.id)])"
                    :aria-label="`${st.displayName}, ${round.title}: Punkte oder x für nicht gemacht`"
                    :data-hw-cell="`${rowIndex}:${round.id}`"
                    @change="savePoints(st, round, $event)"
                    @keydown="onPointsKeydown($event, rowIndex, round.id)"
                  />
                  <button
                    v-else
                    type="button"
                    class="sm-hw-cell"
                    :class="cellClass(st.cells[String(round.id)])"
                    :title="`${cellTitle(round, st.cells[String(round.id)])}\nKlick: geprüft an/aus`"
                    :aria-pressed="st.cells[String(round.id)]?.status === 'checked'"
                    @click="toggleChecked(st, round)"
                  >
                    {{ st.cells[String(round.id)]?.status === 'checked' ? '✓' : statusHint(st.cells[String(round.id)]) || '–' }}
                  </button>
                  <button
                    v-if="st.cells[String(round.id)]?.uploadedAt"
                    type="button"
                    class="sm-hw-cell-open-btn"
                    title="Abgabe öffnen und korrigieren"
                    :aria-label="`Abgabe von ${st.displayName} öffnen`"
                    @click="emit('openRound', round.id, st.studentUid)"
                  >
                    📄
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
          <tfoot>
            <tr>
              <td class="sm-sheet-sticky-col">Klasse ({{ matrix.students.length }})</td>
              <td style="text-align: center">
                {{ matrix.students.reduce((sum, s) => sum + s.missingCount, 0) }}
                <div
                  v-if="matrix.students.some((s) => s.overdueCount > 0)"
                  class="sm-muted"
                  style="font-size: 11px; font-weight: 400"
                >
                  +{{ matrix.students.reduce((sum, s) => sum + s.overdueCount, 0) }} offen
                </div>
              </td>
              <td style="text-align: center">–</td>
              <td v-if="hasAnyPointsRound" style="text-align: center">–</td>
              <td v-for="round in matrix.rounds" :key="round.id" style="text-align: center" class="sm-muted">
                {{ round.submittedCount }} Abg.
                <span v-if="round.missingCount > 0" style="color: #912018"> · {{ round.missingCount }} fehlen</span>
                <span v-if="round.overdueCount > 0"> · {{ round.overdueCount }} offen</span>
                <div v-if="round.unreturnedCount > 0" style="margin-top: 4px">
                  <button
                    type="button"
                    class="sm-btn sm-btn-sm"
                    style="padding: 1px 6px; font-size: 11px"
                    :title="`${round.unreturnedCount} Bewertung(en) sehen die Schüler erst nach der Rückgabe`"
                    @click="returnRound(round)"
                  >
                    Zurückgeben ({{ round.unreturnedCount }})
                  </button>
                </div>
              </td>
            </tr>
          </tfoot>
        </table>
      </div>
      <div class="sm-muted" style="margin-top: 8px; font-size: 12px">
        Punkte direkt eintippen (auch ohne Abgabe; Enter/↓ springt weiter, leeres Feld entfernt den Eintrag) ·
        <strong>0</strong> = gemacht, aber 0 Punkte · <strong>x</strong> (oder - / n / f) = nicht gemacht, zählt wie 0 Punkte ·
        HÜ ohne Punkte per Klick abhaken · 📄 öffnet die Abgabe zur Korrektur ·
        Schüler sehen Einträge erst nach „Zurückgeben“. Legende:
        <strong style="color: #912018">x / fehlt</strong> nicht gemacht (zählt wie 0 Punkte) ·
        <strong style="color: #4b5563">offen</strong> Frist vorbei, noch nicht beurteilt (zählt nicht) ·
        <strong style="color: #14532d">✓ / volle Punkte</strong> ·
        <strong style="color: #8a4600">Versp. / Teilpunkte</strong> ·
        <strong style="color: #00507a">Abg.</strong> abgegeben (noch unbewertet)
      </div>
    </template>
  </div>
</template>
