<script setup lang="ts">
import { computed, inject, reactive, ref, watch } from 'vue';
import { api } from '../../api/client';
import { parseThreshold } from '../../utils/assessment-grade';
import { formatDateDe, formatNumber } from '../../utils/grades';
import { focusNeighbourPoints, pointsNavigationStep } from '../../utils/points-navigation';
import { createSaveQueue, hasBadInput } from '../../utils/save-queue';
import { STUDENT_INFO_KEY } from '../../utils/student-info-context';
import SaveStatus from './SaveStatus.vue';
import type { Course, CourseTimetableResponse, ObservationRow, TimetableEvent } from '../../types';

interface ScoreDraft {
  // type="number" liefert nach einer Eingabe Zahlen, leer ''.
  points: string | number;
  note: string;
}

const props = defineProps<{
  course: Course;
  timetable?: CourseTimetableResponse | null;
}>();

const detectedObservations = computed(() =>
  (props.timetable?.upcomingExams ?? []).filter((ev) => ev.examKind === 'ueberpruefung'),
);

function openCreateFromTimetable(ev: TimetableEvent) {
  openCreateModal();
  observationForm.title = ev.summary || 'Überprüfung';
  observationForm.date = ev.date;
}

const openStudentInfo = inject(STUDENT_INFO_KEY, null);
const loading = ref(false);
const error = ref<string | null>(null);
const successMsg = ref<string | null>(null);
const observations = ref<ObservationRow[]>([]);
const scoreDrafts = reactive<Record<string, ScoreDraft>>({});

const queue = createSaveQueue();
// Nur die neueste Überprüfung ist offen, ältere sind eingeklappt.
const openIds = ref<number[]>([]);

const showObservationModal = ref(false);
const editingObservationId = ref<number | null>(null);
const savingObservation = ref(false);
const observationForm = reactive({
  title: '',
  date: '',
  maxPoints: '10' as string | number,
  description: '',
  note: '',
});

watch(
  () => props.course.id,
  async () => {
    await load();
    const newest = observations.value.reduce<ObservationRow | null>(
      (best, o) => (!best || o.date > best.date || (o.date === best.date && o.id > best.id) ? o : best),
      null,
    );
    openIds.value = newest ? [newest.id] : [];
  },
  { immediate: true },
);

async function load() {
  await queue.idle();
  queue.reset();
  loading.value = true;
  error.value = null;
  try {
    const res = await api.getObservations(props.course.id);
    observations.value = res.observations;
    for (const observation of res.observations) {
      for (const student of observation.students) {
        const key = scoreKey(observation.id, student.studentUid);
        scoreDrafts[key] = {
          points: student.points !== null ? String(student.points) : '',
          note: student.note ?? '',
        };
      }
    }
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Überprüfungen konnten nicht geladen werden.';
  } finally {
    loading.value = false;
  }
}

function scoreKey(observationId: number, studentUid: string): string {
  return `${observationId}:${studentUid}`;
}

function openCreateModal() {
  error.value = null;
  editingObservationId.value = null;
  observationForm.title = '';
  observationForm.date = todayIso();
  observationForm.maxPoints = '10';
  observationForm.description = '';
  observationForm.note = '';
  showObservationModal.value = true;
}

function openEditModal(observation: ObservationRow) {
  error.value = null;
  editingObservationId.value = observation.id;
  observationForm.title = observation.title;
  observationForm.date = observation.date;
  observationForm.maxPoints = String(observation.maxPoints);
  observationForm.description = observation.description ?? '';
  observationForm.note = observation.note ?? '';
  showObservationModal.value = true;
}

async function saveObservation() {
  if (!observationForm.title.trim()) {
    error.value = 'Bitte einen Titel angeben.';
    return;
  }
  const maxPoints = parseThreshold(observationForm.maxPoints);
  if (maxPoints === null || maxPoints <= 0 || maxPoints > 1000) {
    error.value = 'Maximalpunkte müssen zwischen 0,1 und 1000 liegen.';
    return;
  }
  if (!/^\d{4}-\d{2}-\d{2}$/.test(observationForm.date)) {
    error.value = 'Bitte ein gültiges Datum angeben.';
    return;
  }

  savingObservation.value = true;
  error.value = null;
  try {
    const payload = {
      title: observationForm.title.trim(),
      date: observationForm.date,
      maxPoints,
      description: observationForm.description.trim(),
      note: observationForm.note.trim(),
    };
    if (editingObservationId.value) {
      await api.updateObservation(editingObservationId.value, payload);
      successMsg.value = `Überprüfung „${payload.title}“ aktualisiert.`;
    } else {
      const { observation } = await api.createObservation(props.course.id, payload);
      openIds.value = [observation.id];
      successMsg.value = `Überprüfung „${payload.title}“ angelegt.`;
    }
    showObservationModal.value = false;
    await load();
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Überprüfung konnte nicht gespeichert werden.';
  } finally {
    savingObservation.value = false;
  }
}

async function deleteObservation(observation: ObservationRow) {
  if (!confirm(`Überprüfung „${observation.title}“ inkl. aller Punkte wirklich löschen?`)) {
    return;
  }
  error.value = null;
  try {
    await api.deleteObservation(observation.id);
    await load();
    successMsg.value = `Überprüfung „${observation.title}“ gelöscht.`;
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Löschen fehlgeschlagen.';
  }
}

type ObservationStudent = ObservationRow['students'][number];

function toggleObservation(id: number) {
  openIds.value = openIds.value.includes(id) ? openIds.value.filter((o) => o !== id) : [...openIds.value, id];
}

function scoredCount(observation: ObservationRow): number {
  return observation.students.filter((s) => s.points !== null).length;
}

function scoreChanged(observation: ObservationRow, student: ObservationStudent): boolean {
  const draft = scoreDrafts[scoreKey(observation.id, student.studentUid)];
  return !!draft && (parseThreshold(draft.points) !== student.points || draft.note.trim() !== (student.note ?? ''));
}

function scoreError(observation: ObservationRow, student: ObservationStudent): string | null {
  const points = parseThreshold(scoreDrafts[scoreKey(observation.id, student.studentUid)]?.points);
  if (points === null) return student.points !== null ? `${student.displayName}: Bitte Punkte eingeben.` : null;
  if (points >= 0 && points <= observation.maxPoints) return null;
  return `${student.displayName}: Punkte müssen zwischen 0 und ${formatNumber(observation.maxPoints, 2)} liegen.`;
}

/** Kommentare ohne Punkte kann der Server nicht speichern; sie gehen mit den Punkten mit. */
function noteWaitsForPoints(observation: ObservationRow, student: ObservationStudent): boolean {
  const draft = scoreDrafts[scoreKey(observation.id, student.studentUid)];
  return !!draft && student.points === null && parseThreshold(draft.points) === null && draft.note.trim() !== '';
}

/** Speichert geänderte Werte eines Schülers; false bei ungültiger Eingabe. */
function saveScore(observation: ObservationRow, student: ObservationStudent, event?: Event): boolean {
  const key = scoreKey(observation.id, student.studentUid);
  const invalid = hasBadInput(event) ? `${student.displayName}: Punkte sind keine gültige Zahl.` : scoreError(observation, student);
  if (invalid) {
    queue.fail(key, invalid);
    return false;
  }
  if (!scoreChanged(observation, student) || parseThreshold(scoreDrafts[key].points) === null) {
    queue.clear(key);
    return true;
  }
  void queue.enqueue(key, () => sendScore(observation, student));
  return true;
}

async function sendScore(observation: ObservationRow, student: ObservationStudent) {
  if (!scoreChanged(observation, student)) return;
  const draft = scoreDrafts[scoreKey(observation.id, student.studentUid)];
  const invalid = scoreError(observation, student);
  if (invalid) throw new Error(invalid);
  const points = parseThreshold(draft.points);
  if (points === null) return;

  const sent = { points: draft.points, note: draft.note };
  try {
    const { score } = await api.scoreObservation(observation.id, {
      studentUid: student.studentUid,
      points,
      note: sent.note.trim(),
    });
    student.points = score.points;
    student.note = score.note;
    // Seither geänderte Felder nicht überschreiben.
    if (draft.points === sent.points) draft.points = score.points;
    if (draft.note === sent.note) draft.note = score.note ?? '';
  } catch (e) {
    throw new Error(`${student.displayName}: ${e instanceof Error ? e.message : 'Punkte konnten nicht gespeichert werden.'}`);
  }
}

function onPointsKeydown(event: KeyboardEvent, observation: ObservationRow, student: ObservationStudent) {
  const step = pointsNavigationStep(event);
  if (step === null) return;
  event.preventDefault();
  // Bei ungültigen Punkten im Feld bleiben.
  if (saveScore(observation, student, event)) focusNeighbourPoints(event.currentTarget as HTMLInputElement, step);
}

function todayIso(): string {
  const now = new Date();
  const y = now.getFullYear();
  const m = String(now.getMonth() + 1).padStart(2, '0');
  const d = String(now.getDate()).padStart(2, '0');
  return `${y}-${m}-${d}`;
}
</script>

<template>
  <div>
    <div v-if="error" class="sm-alert sm-alert-error">{{ error }}</div>
    <div v-if="successMsg" class="sm-alert sm-alert-success">{{ successMsg }}</div>

    <div class="sm-card">
      <div class="sm-row-between">
        <div>
          <h3 style="margin: 0 0 4px; font-size: 17px">Überprüfungen</h3>
          <p class="sm-muted" style="margin: 0; font-size: 13px">
            Punktuelle Mitarbeitsbeobachtungen (Tafelübung, Stationenarbeit, mündliche Wiederholung …).
            Die Punkte fließen über den Notenschlüssel in den Notenvorschlag ein (Gewichtung im Tab
            „Noten &amp; Frühwarnung“).
          </p>
        </div>
        <button type="button" class="sm-btn sm-btn-primary sm-btn-sm" @click="openCreateModal">
          + Neue Überprüfung
        </button>
      </div>
    </div>

    <div v-if="detectedObservations.length > 0" class="sm-card">
      <h4 style="margin: 0 0 8px; font-size: 14px">Aus WebUntis erkannte Überprüfungen</h4>
      <div style="display: flex; flex-direction: column; gap: 6px">
        <div
          v-for="(ev, idx) in detectedObservations"
          :key="idx"
          class="sm-row-between"
          style="gap: 8px; flex-wrap: wrap; font-size: 13px"
        >
          <div>
            <strong>{{ formatDateDe(ev.date) }}</strong>
            <span v-if="ev.startTime" class="sm-muted"> · {{ ev.startTime }}</span>
            <span> — {{ ev.summary }}</span>
          </div>
          <button type="button" class="sm-btn sm-btn-sm" @click="openCreateFromTimetable(ev)">
            Als Überprüfung übernehmen
          </button>
        </div>
      </div>
    </div>

    <div v-if="loading" class="sm-card sm-muted">Lade Überprüfungen …</div>
    <div v-else-if="observations.length === 0" class="sm-card sm-muted">
      Noch keine Überprüfungen in {{ course.groupDisplayName }} · {{ course.subject }}.
    </div>

    <SaveStatus v-if="!loading && observations.length > 0" :queue="queue" />

    <div v-for="observation in observations" :key="observation.id" class="sm-card">
      <div class="sm-row-between" style="margin-bottom: 10px">
        <div>
          <h3 style="margin: 0 0 4px; font-size: 16px">
            <button
              type="button"
              class="sm-link-btn"
              style="text-decoration: none; color: var(--sm-text); font: inherit"
              :aria-expanded="openIds.includes(observation.id)"
              @click="toggleObservation(observation.id)"
            >
              {{ openIds.includes(observation.id) ? '▾' : '▸' }} {{ observation.title }}
            </button>
          </h3>
          <div class="sm-muted" style="font-size: 13px">
            {{ formatDateDe(observation.date) }} · Maximalpunkte: {{ formatNumber(observation.maxPoints, 2) }}
            · Bewertet: {{ scoredCount(observation) }}/{{ observation.students.length }}
          </div>
          <div v-if="observation.description && openIds.includes(observation.id)" class="sm-muted" style="margin-top: 4px; font-size: 13px; white-space: pre-wrap">
            {{ observation.description }}
          </div>
          <div v-if="observation.note && openIds.includes(observation.id)" class="sm-muted" style="margin-top: 4px; font-size: 12px">
            Interne Notiz: {{ observation.note }}
          </div>
        </div>
        <div class="sm-flex-gap">
          <button class="sm-btn sm-btn-sm" @click="openEditModal(observation)">Bearbeiten</button>
          <button class="sm-btn sm-btn-danger sm-btn-sm" @click="deleteObservation(observation)">Löschen</button>
        </div>
      </div>

      <div v-if="openIds.includes(observation.id)" class="sm-table-wrap">
        <table class="sm-table">
          <thead>
            <tr>
              <th>Schüler</th>
              <th style="width: 120px">Punkte</th>
              <th style="min-width: 200px">Kommentar</th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="observation.students.length === 0">
              <td colspan="3" class="sm-muted" style="text-align: center; padding: 14px">
                Keine Schüler in diesem Unterricht.
              </td>
            </tr>
            <tr v-for="student in observation.students" :key="student.studentUid">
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
              <td>
                <div class="sm-flex-gap" style="flex-wrap: nowrap">
                  <input
                    v-model="scoreDrafts[scoreKey(observation.id, student.studentUid)].points"
                    type="number"
                    min="0"
                    :max="observation.maxPoints"
                    step="any"
                    class="sm-input"
                    style="width: 84px"
                    :aria-label="`Punkte für ${student.displayName}`"
                    data-points
                    @keydown="onPointsKeydown($event, observation, student)"
                    @blur="saveScore(observation, student, $event)"
                  />
                  <span class="sm-muted">/ {{ formatNumber(observation.maxPoints, 2) }}</span>
                </div>
              </td>
              <td>
                <input
                  v-model="scoreDrafts[scoreKey(observation.id, student.studentUid)].note"
                  type="text"
                  class="sm-input"
                  placeholder="Kommentar …"
                  maxlength="2000"
                  @keydown.enter.prevent="saveScore(observation, student)"
                  @blur="saveScore(observation, student)"
                />
                <div v-if="noteWaitsForPoints(observation, student)" class="sm-muted" style="font-size: 12px">
                  Wird zusammen mit den Punkten gespeichert.
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Create / Edit Observation Modal -->
    <div v-if="showObservationModal" class="sm-modal-backdrop" @click.self="showObservationModal = false">
      <div class="sm-modal" style="max-width: 560px">
        <h2>{{ editingObservationId ? 'Überprüfung bearbeiten' : 'Neue Überprüfung anlegen' }}</h2>
        <div v-if="error" class="sm-alert sm-alert-error">{{ error }}</div>
        <form @submit.prevent="saveObservation">
          <div class="sm-field">
            <label>Titel</label>
            <input
              v-model="observationForm.title"
              type="text"
              class="sm-input"
              placeholder="z. B. Tafelübung Bruchrechnung, Stationenarbeit S. 32"
              required
            />
          </div>
          <div class="sm-flex-gap">
            <div class="sm-field" style="flex: 1">
              <label>Datum</label>
              <input v-model="observationForm.date" type="date" class="sm-input" required />
            </div>
            <div class="sm-field" style="width: 140px">
              <label>Maximalpunkte</label>
              <input v-model="observationForm.maxPoints" type="number" min="0.1" max="1000" step="any" class="sm-input" required />
            </div>
          </div>
          <div class="sm-field">
            <label>Beschreibung (für Lehrkräfte &amp; Schüler sichtbar)</label>
            <textarea
              v-model="observationForm.description"
              class="sm-textarea"
              rows="2"
              placeholder="z. B. Lösen der Aufgaben an der Tafel, gemeinsame Kontrolle …"
            ></textarea>
          </div>
          <div class="sm-field">
            <label>Interne Notiz (nur für Lehrkräfte sichtbar)</label>
            <textarea v-model="observationForm.note" class="sm-textarea" rows="2" placeholder="z. B. Beobachtungshinweise …"></textarea>
          </div>
          <div class="sm-flex-gap" style="justify-content: flex-end; margin-top: 16px">
            <button type="button" class="sm-btn" @click="showObservationModal = false">Abbrechen</button>
            <button type="submit" class="sm-btn sm-btn-primary" :disabled="savingObservation">
              {{ savingObservation ? 'Speichern …' : editingObservationId ? 'Änderungen speichern' : 'Überprüfung anlegen' }}
            </button>
          </div>
        </form>
      </div>
    </div>
  </div>
</template>
