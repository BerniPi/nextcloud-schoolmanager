<script setup lang="ts">
import { reactive, ref, watch } from 'vue';
import { api } from '../../api/client';
import { parseThreshold } from '../../utils/assessment-grade';
import { formatDateDe, formatNumber } from '../../utils/grades';
import { focusNeighbourPoints, pointsNavigationStep } from '../../utils/points-navigation';
import type { Course, ObservationRow } from '../../types';

interface ScoreDraft {
  // type="number" liefert nach einer Eingabe Zahlen, leer ''.
  points: string | number;
  note: string;
  saving: boolean;
}

const props = defineProps<{
  course: Course;
}>();

const loading = ref(false);
const error = ref<string | null>(null);
const successMsg = ref<string | null>(null);
const observations = ref<ObservationRow[]>([]);
const scoreDrafts = reactive<Record<string, ScoreDraft>>({});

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
  () => {
    void load();
  },
  { immediate: true },
);

async function load() {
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
          saving: false,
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
      await api.createObservation(props.course.id, payload);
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

function changedStudents(observation: ObservationRow): ObservationRow['students'] {
  return observation.students.filter((student) => {
    const draft = scoreDrafts[scoreKey(observation.id, student.studentUid)];
    return draft && (parseThreshold(draft.points) !== student.points || draft.note.trim() !== (student.note ?? ''));
  });
}

const savingAllId = ref<number | null>(null);

async function saveAllScores(observation: ObservationRow) {
  if (savingAllId.value !== null) return;
  savingAllId.value = observation.id;
  const errors: string[] = [];
  let saved = 0;
  for (const student of changedStudents(observation)) {
    if (await saveScore(observation, student.studentUid)) saved++;
    else if (error.value) errors.push(error.value);
  }
  savingAllId.value = null;
  successMsg.value = saved > 0 ? `Punkte für ${saved} Schüler gespeichert.` : null;
  error.value = errors.length > 0 ? `Nicht gespeichert – ${errors.join(' ')}` : null;
}

/** Returns false if the score could not be saved (see `error`). */
async function saveScore(observation: ObservationRow, studentUid: string): Promise<boolean> {
  const draft = scoreDrafts[scoreKey(observation.id, studentUid)];
  if (!draft) return true;
  const name = observation.students.find((s) => s.studentUid === studentUid)?.displayName ?? studentUid;

  const points = parseThreshold(draft.points);
  if (points === null) {
    error.value = `${name}: Bitte Punkte eingeben (0 bis Maximum).`;
    return false;
  }
  if (points < 0 || points > observation.maxPoints) {
    error.value = `${name}: Punkte müssen zwischen 0 und ${formatNumber(observation.maxPoints, 2)} liegen.`;
    return false;
  }

  error.value = null;
  try {
    await api.scoreObservation(observation.id, {
      studentUid,
      points,
      note: draft.note.trim(),
    });
    const student = observation.students.find((s) => s.studentUid === studentUid);
    if (student) {
      student.points = points;
      student.note = draft.note.trim() || null;
    }
    successMsg.value = `Punkte gespeichert (${formatNumber(points, 2)}/${formatNumber(observation.maxPoints, 2)}).`;
    return true;
  } catch (e) {
    error.value = `${name}: ${e instanceof Error ? e.message : 'Punkte konnten nicht gespeichert werden.'}`;
    return false;
  }
}

function onPointsKeydown(event: KeyboardEvent, observation: ObservationRow, student: ObservationRow['students'][number]) {
  const step = pointsNavigationStep(event);
  if (step === null) return;
  event.preventDefault();
  const points = parseThreshold(scoreDrafts[scoreKey(observation.id, student.studentUid)]?.points);
  if (points !== null && points !== student.points) {
    void saveScore(observation, student.studentUid);
    // Ungültige Punkte: im Feld bleiben.
    if (points < 0 || points > observation.maxPoints) return;
  }
  focusNeighbourPoints(event.currentTarget as HTMLInputElement, step);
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

    <div v-if="loading" class="sm-card sm-muted">Lade Überprüfungen …</div>
    <div v-else-if="observations.length === 0" class="sm-card sm-muted">
      Noch keine Überprüfungen in {{ course.groupDisplayName }} · {{ course.subject }}.
    </div>

    <div v-for="observation in observations" :key="observation.id" class="sm-card">
      <div class="sm-row-between" style="margin-bottom: 10px">
        <div>
          <h3 style="margin: 0 0 4px; font-size: 16px">{{ observation.title }}</h3>
          <div class="sm-muted" style="font-size: 13px">
            {{ formatDateDe(observation.date) }} · Maximalpunkte: {{ formatNumber(observation.maxPoints, 2) }}
          </div>
          <div v-if="observation.description" class="sm-muted" style="margin-top: 4px; font-size: 13px; white-space: pre-wrap">
            {{ observation.description }}
          </div>
          <div v-if="observation.note" class="sm-muted" style="margin-top: 4px; font-size: 12px">
            Interne Notiz: {{ observation.note }}
          </div>
        </div>
        <div class="sm-flex-gap">
          <button
            type="button"
            class="sm-btn sm-btn-primary sm-btn-sm"
            :disabled="savingAllId !== null || changedStudents(observation).length === 0"
            @click="saveAllScores(observation)"
          >
            {{ savingAllId === observation.id ? 'Speichern …' : changedStudents(observation).length > 0 ? `Alle speichern (${changedStudents(observation).length})` : 'Alle speichern' }}
          </button>
          <button class="sm-btn sm-btn-sm" @click="openEditModal(observation)">Bearbeiten</button>
          <button class="sm-btn sm-btn-danger sm-btn-sm" @click="deleteObservation(observation)">Löschen</button>
        </div>
      </div>

      <div class="sm-table-wrap">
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
                Keine Schüler in diesem Kurs.
              </td>
            </tr>
            <tr v-for="student in observation.students" :key="student.studentUid">
              <td style="font-weight: 600">{{ student.displayName }}</td>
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
                  @keydown.enter.prevent="saveScore(observation, student.studentUid)"
                />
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
