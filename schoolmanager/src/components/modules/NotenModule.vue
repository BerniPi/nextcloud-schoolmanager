<script setup lang="ts">
import { computed, inject, reactive, ref, watch } from 'vue';
import { api } from '../../api/client';
import { formatDateDe, formatNumber, gradeLabel } from '../../utils/grades';
import { createSaveQueue } from '../../utils/save-queue';
import { STUDENT_INFO_KEY } from '../../utils/student-info-context';
import SaveStatus from './SaveStatus.vue';
import CourseImportModal from '../modals/CourseImportModal.vue';
import type { Course, CourseStudentEvaluation, EvaluationHomework, GradeEvaluation, GradeSnapshot, GradeSnapshotEntryRow, GradeType, ImportExecuteResult } from '../../types';

interface FinalGradeDraft {
  manualGrade: string;
  note: string;
}

const props = defineProps<{
  course: Course;
}>();

const openStudentInfo = inject(STUDENT_INFO_KEY, null);
const loading = ref(false);
const error = ref<string | null>(null);
const successMsg = ref<string | null>(null);
const evaluation = ref<GradeEvaluation | null>(null);
const gradeLabels = ref<Record<number, string>>({});
const queue = createSaveQueue();

/** Nur die für den Kurs angehakten Notenarten anzeigen. */
function hasType(type: GradeType): boolean {
  return props.course.gradeTypes.includes(type);
}

const finalGradeDrafts = reactive<Record<string, FinalGradeDraft>>({});

// Zwischennoten / Schulnachricht (Snapshots mit Stichtag)
const snapshots = ref<GradeSnapshot[]>([]);
const activeSnapshotId = ref<number | null>(null);
const snapshotModalOpen = ref(false);
const importModalOpen = ref(false);
const creatingSnapshot = ref(false);
const snapshotForm = reactive({
  title: 'Schulnachricht',
  cutoffDate: localIsoDate(new Date()),
  visibleToStudents: false,
});
const snapshotEntryDrafts = reactive<Record<string, { grade: string; note: string }>>({});

const activeSnapshot = computed<GradeSnapshot | null>(
  () => snapshots.value.find((s) => s.id === activeSnapshotId.value) ?? snapshots.value[0] ?? null,
);

function syncSnapshotDrafts(snapshot: GradeSnapshot | null) {
  for (const key of Object.keys(snapshotEntryDrafts)) {
    delete snapshotEntryDrafts[key];
  }
  if (!snapshot) return;
  for (const entry of snapshot.entries) {
    snapshotEntryDrafts[entry.studentUid] = {
      grade: entry.grade !== null ? String(entry.grade) : '',
      note: entry.note ?? '',
    };
  }
}

watch(activeSnapshot, (snap) => {
  syncSnapshotDrafts(snap);
});

watch(
  // Auch neu zugewiesene oder entfernte eigene Notenarten laden die Auswertung neu.
  // Als Text vergleichen, damit ein neu geladenes, gleiches Kursobjekt nicht neu lädt.
  () => `${props.course.id}|${props.course.gradeTypes.join()}|${props.course.customGradeTypes.map((ct) => ct.typeKey).join()}`,
  () => {
    void load();
  },
  { immediate: true },
);

async function load() {
  await queue.idle();
  queue.reset();
  loading.value = true;
  error.value = null;
  try {
    const [res, snapRes] = await Promise.all([
      api.getGradeEvaluation(props.course.id),
      api.getGradeSnapshots(props.course.id),
    ]);
    evaluation.value = res.evaluation;
    gradeLabels.value = res.gradeLabels;
    initFinalGradeDrafts(res.evaluation);
    snapshots.value = snapRes.snapshots;
    if (snapshots.value.length > 0 && !snapshots.value.some((s) => s.id === activeSnapshotId.value)) {
      activeSnapshotId.value = snapshots.value[0].id;
    } else if (snapshots.value.length === 0) {
      activeSnapshotId.value = null;
    }
    syncSnapshotDrafts(activeSnapshot.value);
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Noten konnten nicht geladen werden.';
    evaluation.value = null;
  } finally {
    loading.value = false;
  }
}

const methodLabel = computed(() =>
  evaluation.value?.gradeOptions.gradeMethod === 'median' ? 'gewichteter Median' : 'gewichtetes Mittel',
);

function savedFinalGrade(student: CourseStudentEvaluation): FinalGradeDraft {
  const grade = student.finalGrade?.manualGrade;
  return {
    manualGrade: grade !== null && grade !== undefined ? String(grade) : '',
    note: student.finalGrade?.note ?? '',
  };
}

function initFinalGradeDrafts(ev: GradeEvaluation) {
  for (const student of ev.students) {
    finalGradeDrafts[student.studentUid] = savedFinalGrade(student);
  }
}

function finalGradeChanged(student: CourseStudentEvaluation): boolean {
  const draft = finalGradeDrafts[student.studentUid];
  const saved = savedFinalGrade(student);
  return !!draft && (draft.manualGrade !== saved.manualGrade || draft.note.trim() !== saved.note);
}

function saveFinalGrade(student: CourseStudentEvaluation) {
  const key = student.studentUid;
  if (!finalGradeChanged(student)) {
    queue.clear(key);
    return;
  }
  const courseId = props.course.id;
  const semester = evaluation.value?.suggestedSemester ?? 1;
  void queue.enqueue(key, async () => {
    // load() wartet auf die Warteschlange, die Auswertung gehört also noch zu diesem Kurs.
    const current = evaluation.value?.students.find((s) => s.studentUid === key);
    if (!current || !finalGradeChanged(current)) return;
    const draft = finalGradeDrafts[key];
    const sent = { ...draft };
    try {
      const res = await api.saveFinalGrade(courseId, {
        studentUid: key,
        semester,
        manualGrade: sent.manualGrade === '' ? null : Number(sent.manualGrade),
        suggestedGrade: current.breakdown.suggestedGrade,
        note: sent.note.trim() || null,
      });
      evaluation.value = res.evaluation;
      if (draft.note === sent.note) draft.note = sent.note.trim();
    } catch (e) {
      throw new Error(`${current.displayName}: ${e instanceof Error ? e.message : 'Endnote konnte nicht gespeichert werden.'}`);
    }
  });
}

/** Datum in Ortszeit (toISOString() liefert UTC – zwischen 0 und 1 Uhr wäre das der Vortag). */
function localIsoDate(date: Date): string {
  const y = date.getFullYear();
  const m = String(date.getMonth() + 1).padStart(2, '0');
  const d = String(date.getDate()).padStart(2, '0');
  return `${y}-${m}-${d}`;
}

function homeworkSummary(homework: EvaluationHomework[]): string {
  const points = homework.reduce((sum, hw) => sum + hw.points, 0);
  const max = homework.reduce((sum, hw) => sum + hw.maxPoints, 0);
  return `${homework.length} HÜ · ${points}/${max} P.`;
}

function openSnapshotModal() {
  snapshotForm.title = 'Schulnachricht';
  snapshotForm.cutoffDate = localIsoDate(new Date());
  snapshotForm.visibleToStudents = false;
  snapshotModalOpen.value = true;
}

async function onImported(res: ImportExecuteResult) {
  importModalOpen.value = false;
  await load();
  successMsg.value = `Import abgeschlossen: ${res.importedEntries} Einträge importiert (${res.createdItems} neu angelegt, ${res.updatedItems} aktualisiert).`;
}

async function createSnapshot() {
  const title = snapshotForm.title.trim() || 'Schulnachricht';
  if (!snapshotForm.cutoffDate) {
    error.value = 'Bitte ein Stichtags-Datum wählen.';
    return;
  }
  creatingSnapshot.value = true;
  error.value = null;
  try {
    const res = await api.createGradeSnapshot(props.course.id, {
      title,
      cutoffDate: snapshotForm.cutoffDate,
      visibleToStudents: snapshotForm.visibleToStudents,
    });
    snapshots.value = [res.snapshot, ...snapshots.value];
    activeSnapshotId.value = res.snapshot.id;
    syncSnapshotDrafts(res.snapshot);
    snapshotModalOpen.value = false;
    successMsg.value = `Zwischennote „${res.snapshot.title}“ angelegt.`;
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Zwischennote konnte nicht angelegt werden.';
  } finally {
    creatingSnapshot.value = false;
  }
}

async function toggleSnapshotVisibility(snap: GradeSnapshot) {
  const nextVisible = !snap.visibleToStudents;
  error.value = null;
  try {
    await api.updateGradeSnapshot(snap.id, { visibleToStudents: nextVisible });
    snap.visibleToStudents = nextVisible;
    successMsg.value = nextVisible
      ? `„${snap.title}“ ist nun für Schüler sichtbar.`
      : `„${snap.title}“ ist für Schüler ausgeblendet.`;
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Sichtbarkeit konnte nicht geändert werden.';
  }
}

async function recalculateSnapshot(snap: GradeSnapshot) {
  error.value = null;
  try {
    const res = await api.recalculateGradeSnapshot(snap.id);
    const idx = snapshots.value.findIndex((s) => s.id === snap.id);
    if (idx !== -1) {
      snapshots.value[idx] = res.snapshot;
    }
    syncSnapshotDrafts(res.snapshot);
    successMsg.value = `Vorschläge bis ${formatDateDe(snap.cutoffDate)} aktualisiert.`;
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Neuberechnung fehlgeschlagen.';
  }
}

async function deleteSnapshot(snap: GradeSnapshot) {
  if (!window.confirm(`Zwischennote „${snap.title}“ (${formatDateDe(snap.cutoffDate)}) wirklich löschen?`)) {
    return;
  }
  error.value = null;
  try {
    await api.deleteGradeSnapshot(snap.id);
    snapshots.value = snapshots.value.filter((s) => s.id !== snap.id);
    activeSnapshotId.value = snapshots.value[0]?.id ?? null;
    syncSnapshotDrafts(activeSnapshot.value);
    successMsg.value = `Zwischennote „${snap.title}“ gelöscht.`;
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Zwischennote konnte nicht gelöscht werden.';
  }
}

function saveSnapshotEntry(snap: GradeSnapshot, entry: GradeSnapshotEntryRow) {
  const draft = snapshotEntryDrafts[entry.studentUid];
  if (!draft) return;
  const grade = draft.grade === '' ? null : Number(draft.grade);
  const note = draft.note.trim() || null;
  if (grade === entry.grade && note === (entry.note ?? null)) {
    return;
  }
  queue.enqueue(entry.displayName, async () => {
    const res = await api.saveSnapshotEntry(snap.id, {
      studentUid: entry.studentUid,
      grade,
      note,
    });
    entry.grade = res.entry.grade;
    entry.note = res.entry.note;
    entry.updatedAt = res.entry.updatedAt;
  });
}
</script>

<template>
  <div>
    <div v-if="error" class="sm-alert sm-alert-error">{{ error }}</div>
    <div v-if="successMsg" class="sm-alert sm-alert-success">{{ successMsg }}</div>

    <div class="sm-card">
      <div class="sm-row-between">
        <div>
          <h3 style="margin: 0 0 4px; font-size: 17px">Noten</h3>
          <p class="sm-muted" style="margin: 0; font-size: 13px">
            Semester {{ evaluation?.suggestedSemester ?? '…' }} (automatisch aus dem Schuljahr bestimmt) ·
            Erste Semesterhälfte endet am {{ formatDateDe(evaluation?.firstSemesterEnd) }}.
            Notenvorschlag: {{ methodLabel }} (im Tab „Einstellungen“ umstellbar); es zählen nur
            Bereiche, für die Daten vorliegen.
          </p>
        </div>
        <div class="sm-flex-gap" style="flex-wrap: wrap">
          <a class="sm-btn sm-btn-primary sm-btn-sm" :href="api.courseExcelExportUrl(course.id)">
            Excel-Export (.xlsx)
          </a>
          <button type="button" class="sm-btn sm-btn-sm" @click="importModalOpen = true">
            Import (Text / Excel)
          </button>
        </div>
      </div>
    </div>

    <div v-if="loading" class="sm-card sm-muted">Lade Noten …</div>

    <template v-else-if="evaluation">
      <SaveStatus :queue="queue" />

      <!-- Notentabelle -->
      <div class="sm-card">
        <h3 style="margin: 0 0 8px; font-size: 16px">Jahresnote &amp; aktueller Gesamtstand (Semester {{ evaluation.suggestedSemester }})</h3>
        <div v-if="evaluation.students.length === 0" class="sm-muted" style="font-size: 13px">
          Keine Schüler in diesem Unterricht.
        </div>
        <div v-else class="sm-table-wrap">
          <table class="sm-table">
            <thead>
              <tr>
                <th>Schüler</th>
                <th v-if="hasType('schularbeiten')" title="Durchschnitt der bewerteten, zählenden Schularbeiten">SA Ø</th>
                <th v-if="hasType('tests')" title="Durchschnitt der bewerteten Tests/Wiederholungen">Test Ø</th>
                <th
                  v-if="hasType('muendliche_pruefungen')"
                  title="Durchschnitt der bewerteten, zählenden mündlichen Prüfungen"
                >
                  Mündl. Ø
                </th>
                <th
                  v-for="customType in props.course.customGradeTypes"
                  :key="customType.typeKey"
                  :title="`Durchschnitt der bewerteten, zählenden ${customType.label}`"
                >
                  {{ customType.label }}
                </th>
                <th v-if="hasType('mitarbeit')" title="Mitarbeit-Score 1–5 (3,0 = neutral)">Mitarbeit</th>
                <th v-if="hasType('ueberpruefungen')" title="Überprüfungen über Notenschlüssel">Überpr.</th>
                <th v-if="hasType('hausuebungen')" title="Hausübungen über Notenschlüssel (bewertete Runden)">HÜ</th>
                <th :title="`Grundlage des Vorschlags: ${methodLabel}; darunter zum Vergleich die andere Methode`">Berechnet</th>
                <th title="Gerundeter Notenvorschlag (1–5)">Vorschlag</th>
                <th style="width: 90px">Endnote</th>
                <th style="min-width: 180px">Bemerkung</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="student in evaluation.students" :key="student.studentUid">
                <td style="font-weight: 600">
                  <button
                    v-if="openStudentInfo"
                    type="button"
                    class="sm-student-link"
                    @click="openStudentInfo(student.studentUid, student.displayName)"
                  >
                    {{ student.displayName }}
                  </button>
                  <template v-else>{{ student.displayName }}</template>
                </td>
                <td v-if="hasType('schularbeiten')">{{ formatNumber(student.breakdown.schularbeitenAverage, 2) }}</td>
                <td v-if="hasType('tests')">{{ formatNumber(student.breakdown.testsAverage, 2) }}</td>
                <td v-if="hasType('muendliche_pruefungen')">{{ formatNumber(student.breakdown.muendlichePruefungenAverage, 2) }}</td>
                <td v-for="customType in props.course.customGradeTypes" :key="customType.typeKey">
                  {{ formatNumber(student.breakdown.customAverages[customType.typeKey] ?? null, 2) }}
                </td>
                <td v-if="hasType('mitarbeit')">{{ formatNumber(student.breakdown.participationScore, 2) }}</td>
                <td v-if="hasType('ueberpruefungen')">{{ student.breakdown.observationsScore ?? '–' }}</td>
                <td v-if="hasType('hausuebungen')">
                  {{ student.breakdown.homeworkScore ?? '–' }}
                  <details v-if="student.homework.length > 0" style="font-size: 12px">
                    <summary class="sm-muted" style="cursor: pointer; white-space: nowrap">
                      {{ homeworkSummary(student.homework) }}
                    </summary>
                    <div v-for="hw in student.homework" :key="hw.roundId" style="white-space: nowrap">
                      {{ formatDateDe(hw.dueDate) }} {{ hw.title }}: <strong>{{ hw.points }}/{{ hw.maxPoints }}</strong>
                      <span v-if="!hw.isReturned" class="sm-muted"> (noch nicht zurückgegeben)</span>
                    </div>
                  </details>
                </td>
                <td>
                  <strong>{{ formatNumber(student.breakdown.calculatedAverage, 2) }}</strong>
                  <div class="sm-muted" style="font-size: 11px; white-space: nowrap">
                    <template v-if="student.breakdown.gradeMethod === 'median'">
                      Mittel {{ formatNumber(student.breakdown.meanAverage, 2) }}
                    </template>
                    <template v-else>Median {{ formatNumber(student.breakdown.medianAverage, 2) }}</template>
                  </div>
                  <div
                    v-if="student.breakdown.sixCount > 0"
                    class="sm-muted"
                    style="font-size: 11px; white-space: nowrap"
                    title="Fünfer unter der eingestellten Grenze zählen im Mittel als 6"
                  >
                    {{ student.breakdown.sixCount }}× als 6 gezählt
                  </div>
                  <div class="sm-muted" style="font-size: 11px">
                    {{ formatNumber(student.breakdown.activeWeight, 0) }} % Gewicht aktiv
                  </div>
                </td>
                <td>
                  <span
                    v-if="student.breakdown.suggestedGrade !== null"
                    class="sm-badge"
                    :class="student.breakdown.suggestedGrade >= 4 ? 'sm-badge-missing' : student.breakdown.suggestedGrade >= 3 ? 'sm-badge-late' : 'sm-badge-graded'"
                    :title="gradeLabel(student.breakdown.suggestedGrade)"
                  >
                    {{ student.breakdown.suggestedGrade }}
                  </span>
                  <span v-else class="sm-muted">–</span>
                </td>
                <td>
                  <select
                    v-model="finalGradeDrafts[student.studentUid].manualGrade"
                    class="sm-select"
                    :aria-label="`Endnote für ${student.displayName}`"
                    @change="saveFinalGrade(student)"
                  >
                    <option value="">–</option>
                    <option v-for="g in [1, 2, 3, 4, 5]" :key="g" :value="String(g)">
                      {{ g }} · {{ gradeLabel(g) }}
                    </option>
                  </select>
                </td>
                <td>
                  <input
                    v-model="finalGradeDrafts[student.studentUid].note"
                    type="text"
                    class="sm-input"
                    placeholder="Bemerkung …"
                    maxlength="2000"
                    :aria-label="`Bemerkung für ${student.displayName}`"
                    @keydown.enter.prevent="saveFinalGrade(student)"
                    @blur="saveFinalGrade(student)"
                  />
                </td>
              </tr>
            </tbody>
          </table>
        </div>
        <div v-if="evaluation.students.length > 0" class="sm-row-between" style="margin-top: 10px; gap: 8px; flex-wrap: wrap">
          <span class="sm-muted" style="font-size: 12px">
            Notenvorschlag und Endnote je Schüler als CSV zur Übernahme in WebUntis.
          </span>
          <a class="sm-btn sm-btn-sm" :href="api.gradeExportUrl(course.id)">
            CSV-Export (WebUntis)
          </a>
        </div>
      </div>

      <!-- Zwischennoten / Schulnachricht (mit Stichtag) -->
      <div class="sm-card">
        <div class="sm-row-between" style="margin-bottom: 8px">
          <div>
            <h3 style="margin: 0 0 2px; font-size: 16px">Zwischennoten / Schulnachricht (mit Stichtag)</h3>
            <p class="sm-muted" style="margin: 0; font-size: 12px">
              Friert den Notenstand bis zu einem Stichtag ein (z. B. Semesternote / Schulnachricht), unabhängig von späteren Leistungen.
            </p>
          </div>
          <button type="button" class="sm-btn sm-btn-primary sm-btn-sm" @click="openSnapshotModal">
            + Neue Zwischennote
          </button>
        </div>

        <p v-if="snapshots.length === 0" class="sm-muted" style="margin: 0; font-size: 13px">
          Noch keine Zwischennoten angelegt.
        </p>

        <template v-else>
          <div class="sm-flex-gap" style="flex-wrap: wrap; margin-bottom: 12px">
            <button
              v-for="snap in snapshots"
              :key="snap.id"
              type="button"
              :class="['sm-btn', 'sm-btn-sm', activeSnapshot?.id === snap.id ? 'sm-btn-primary' : '']"
              @click="activeSnapshotId = snap.id"
            >
              {{ snap.title }} ({{ formatDateDe(snap.cutoffDate) }})
              <span v-if="snap.visibleToStudents" style="margin-left: 4px">· sichtbar</span>
            </button>
          </div>

          <div v-if="activeSnapshot">
            <div class="sm-row-between" style="flex-wrap: wrap; gap: 8px; margin-bottom: 10px">
              <label style="display: flex; align-items: center; gap: 6px; margin: 0; font-weight: normal; cursor: pointer; font-size: 13px">
                <input
                  type="checkbox"
                  :checked="activeSnapshot.visibleToStudents"
                  @change="toggleSnapshotVisibility(activeSnapshot)"
                />
                Für Schüler im Tab „Noten“ sichtbar
              </label>
              <div class="sm-flex-gap" style="flex-wrap: wrap">
                <button
                  type="button"
                  class="sm-btn sm-btn-sm"
                  @click="recalculateSnapshot(activeSnapshot)"
                >
                  Vorschlag bis Stichtag neu berechnen
                </button>
                <a class="sm-btn sm-btn-sm" :href="api.snapshotExportUrl(activeSnapshot.id)">
                  CSV-Export
                </a>
                <button
                  type="button"
                  class="sm-btn sm-btn-danger sm-btn-sm"
                  @click="deleteSnapshot(activeSnapshot)"
                >
                  Löschen
                </button>
              </div>
            </div>

            <div class="sm-table-wrap">
              <table class="sm-table">
                <thead>
                  <tr>
                    <th>Schüler</th>
                    <th>Vorschlag bis {{ formatDateDe(activeSnapshot.cutoffDate) }}</th>
                    <th>Zwischennote</th>
                    <th>Bemerkung (intern)</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="entry in activeSnapshot.entries" :key="entry.studentUid">
                    <td>
                      <button
                        v-if="openStudentInfo"
                        type="button"
                        class="sm-student-link"
                        @click="openStudentInfo(entry.studentUid, entry.displayName)"
                      >
                        <strong>{{ entry.displayName }}</strong>
                      </button>
                      <strong v-else>{{ entry.displayName }}</strong>
                    </td>
                    <td>
                      <template v-if="entry.suggestedGrade !== null">
                        <strong>{{ entry.suggestedGrade }}</strong>
                        <span class="sm-muted" style="font-size: 12px"> ({{ entry.suggestedDecimal ?? entry.suggestedGrade }})</span>
                      </template>
                      <span v-else class="sm-muted">–</span>
                    </td>
                    <td>
                      <select
                        v-if="snapshotEntryDrafts[entry.studentUid]"
                        v-model="snapshotEntryDrafts[entry.studentUid].grade"
                        class="sm-select"
                        style="min-width: 85px"
                        @change="saveSnapshotEntry(activeSnapshot, entry)"
                      >
                        <option value="">–</option>
                        <option v-for="n in [1, 2, 3, 4, 5]" :key="n" :value="String(n)">
                          {{ n }} ({{ gradeLabels[n] ?? '' }})
                        </option>
                      </select>
                    </td>
                    <td>
                      <input
                        v-if="snapshotEntryDrafts[entry.studentUid]"
                        v-model="snapshotEntryDrafts[entry.studentUid].note"
                        type="text"
                        class="sm-input"
                        placeholder="Interne Notiz"
                        @keydown.enter.prevent="($event.target as HTMLInputElement).blur()"
                        @blur="saveSnapshotEntry(activeSnapshot, entry)"
                      />
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
          </div>
        </template>
      </div>
    </template>

    <CourseImportModal
      v-if="importModalOpen"
      :course="course"
      @close="importModalOpen = false"
      @imported="onImported"
    />

    <!-- Modal: Neue Zwischennote anlegen -->
    <div v-if="snapshotModalOpen" class="sm-modal-backdrop" @click.self="snapshotModalOpen = false">
      <div class="sm-modal" style="max-width: 440px">
        <div class="sm-modal-header">
          <h3 style="margin: 0">Neue Zwischennote / Schulnachricht</h3>
          <button type="button" class="sm-btn sm-btn-sm" @click="snapshotModalOpen = false">✕</button>
        </div>
        <form @submit.prevent="createSnapshot">
          <div class="sm-field" style="margin-bottom: 10px">
            <label>Bezeichnung</label>
            <input
              v-model="snapshotForm.title"
              type="text"
              class="sm-input"
              placeholder="z. B. Schulnachricht"
              required
            />
          </div>
          <div class="sm-field" style="margin-bottom: 10px">
            <label>Stichtag (Leistungen bis einschließlich dieses Datums)</label>
            <input
              v-model="snapshotForm.cutoffDate"
              type="date"
              class="sm-input"
              required
            />
          </div>
          <label style="display: flex; align-items: center; gap: 8px; margin-bottom: 14px; font-weight: normal; cursor: pointer">
            <input v-model="snapshotForm.visibleToStudents" type="checkbox" />
            Sofort für Schüler im Tab „Noten“ sichtbar machen
          </label>
          <div class="sm-flex-gap" style="justify-content: flex-end">
            <button type="button" class="sm-btn" @click="snapshotModalOpen = false">Abbrechen</button>
            <button type="submit" class="sm-btn sm-btn-primary" :disabled="creatingSnapshot">
              {{ creatingSnapshot ? 'Speichere …' : 'Zwischennote anlegen' }}
            </button>
          </div>
        </form>
      </div>
    </div>
  </div>
</template>
