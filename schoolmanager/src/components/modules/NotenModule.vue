<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import { api } from '../../api/client';
import { parseThreshold } from '../../utils/assessment-grade';
import { formatDateDe, formatNumber, gradeLabel } from '../../utils/grades';
import type { Course, CourseStudentEvaluation, CourseWeights, EarlyWarningRow, EvaluationHomework, GradeEvaluation } from '../../types';

interface FinalGradeDraft {
  manualGrade: string;
  note: string;
  saving: boolean;
}

const props = defineProps<{
  course: Course;
}>();

const loading = ref(false);
const error = ref<string | null>(null);
const successMsg = ref<string | null>(null);
const evaluation = ref<GradeEvaluation | null>(null);
const gradeLabels = ref<Record<number, string>>({});

// type="number" liefert nach einer Eingabe Zahlen, leer ''.
const weightsDraft = reactive<Record<keyof CourseWeights, string | number>>({
  weightSchularbeiten: '40',
  weightTests: '20',
  weightParticipation: '25',
  weightObservations: '10',
  weightHomework: '5',
});
// Eingeklappt; der Zustand bleibt beim Neuladen nach dem Speichern erhalten.
const warningsOpen = ref(false);
const weightsOpen = ref(false);
const savingWeights = ref(false);
const weightsDirty = ref(false);

const finalGradeDrafts = reactive<Record<string, FinalGradeDraft>>({});

const warningModal = reactive({
  show: false,
  studentUid: '',
  studentName: '',
  reason: '',
  dueDate: '',
  semester: 1,
});
const issuingWarning = ref(false);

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
    const res = await api.getGradeEvaluation(props.course.id);
    evaluation.value = res.evaluation;
    gradeLabels.value = res.gradeLabels;
    syncWeightsDraft(res.evaluation);
    initFinalGradeDrafts(res.evaluation);
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Noten konnten nicht geladen werden.';
    evaluation.value = null;
  } finally {
    loading.value = false;
  }
}

function syncWeightsDraft(ev: GradeEvaluation) {
  weightsDraft.weightSchularbeiten = String(ev.weights.weightSchularbeiten);
  weightsDraft.weightTests = String(ev.weights.weightTests);
  weightsDraft.weightParticipation = String(ev.weights.weightParticipation);
  weightsDraft.weightObservations = String(ev.weights.weightObservations);
  weightsDraft.weightHomework = String(ev.weights.weightHomework);
  weightsDirty.value = false;
}

function initFinalGradeDrafts(ev: GradeEvaluation) {
  for (const student of ev.students) {
    finalGradeDrafts[student.studentUid] = {
      manualGrade: student.finalGrade?.manualGrade !== null && student.finalGrade?.manualGrade !== undefined
        ? String(student.finalGrade.manualGrade)
        : '',
      note: student.finalGrade?.note ?? '',
      saving: false,
    };
  }
}

async function saveWeights() {
  if (!evaluation.value) return;
  const weights = {
    weightSchularbeiten: parseThreshold(weightsDraft.weightSchularbeiten),
    weightTests: parseThreshold(weightsDraft.weightTests),
    weightParticipation: parseThreshold(weightsDraft.weightParticipation),
    weightObservations: parseThreshold(weightsDraft.weightObservations),
    weightHomework: parseThreshold(weightsDraft.weightHomework),
  };
  for (const [key, value] of Object.entries(weights)) {
    if (value === null || value < 0 || value > 100) {
      error.value = `Ungültige Gewichtung für „${key}“ (erlaubt: 0–100).`;
      return;
    }
  }

  savingWeights.value = true;
  error.value = null;
  try {
    await api.updateCourseWeights(props.course.id, weights as Record<string, number>);
    await load();
    successMsg.value = 'Gewichtungen gespeichert.';
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Gewichtungen konnten nicht gespeichert werden.';
  } finally {
    savingWeights.value = false;
  }
}

async function saveFinalGrade(student: CourseStudentEvaluation) {
  const draft = finalGradeDrafts[student.studentUid];
  if (!draft || !evaluation.value) return;

  let manualGrade: number | null = null;
  const raw = draft.manualGrade.trim();
  if (raw !== '') {
    const parsed = Number(raw);
    if (!Number.isInteger(parsed) || parsed < 1 || parsed > 5) {
      error.value = 'Endnote muss eine ganze Zahl zwischen 1 und 5 sein.';
      return;
    }
    manualGrade = parsed;
  }

  draft.saving = true;
  error.value = null;
  try {
    const res = await api.saveFinalGrade(props.course.id, {
      studentUid: student.studentUid,
      semester: evaluation.value.suggestedSemester,
      manualGrade,
      suggestedGrade: student.breakdown.suggestedGrade,
      note: draft.note.trim() || null,
    });
    evaluation.value = res.evaluation;
    initFinalGradeDrafts(res.evaluation);
    successMsg.value = `Endnote für ${student.displayName} gespeichert.`;
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Endnote konnte nicht gespeichert werden.';
  } finally {
    draft.saving = false;
  }
}

function openWarningModal(student: CourseStudentEvaluation) {
  error.value = null;
  warningModal.show = true;
  warningModal.studentUid = student.studentUid;
  warningModal.studentName = student.displayName;
  warningModal.reason = student.earlyWarningSuggestion.reasons.join('; ');
  warningModal.dueDate = defaultDueDate();
  warningModal.semester = evaluation.value?.suggestedSemester ?? 1;
}

function defaultDueDate(): string {
  const base = new Date();
  base.setDate(base.getDate() + 14);
  const y = base.getFullYear();
  const m = String(base.getMonth() + 1).padStart(2, '0');
  const d = String(base.getDate()).padStart(2, '0');
  return `${y}-${m}-${d}`;
}

async function submitWarning() {
  if (!warningModal.reason.trim()) {
    error.value = 'Bitte eine Begründung angeben.';
    return;
  }
  if (!/^\d{4}-\d{2}-\d{2}$/.test(warningModal.dueDate)) {
    error.value = 'Bitte ein gültiges Rücklauf-Fristdatum angeben.';
    return;
  }

  issuingWarning.value = true;
  error.value = null;
  try {
    const res = await api.issueEarlyWarning(props.course.id, {
      studentUid: warningModal.studentUid,
      reason: warningModal.reason.trim(),
      dueDate: warningModal.dueDate,
      semester: warningModal.semester,
    });
    evaluation.value = res.evaluation;
    warningModal.show = false;
    successMsg.value = `Frühwarnung für ${warningModal.studentName} ausgestellt (Frist: ${formatDateDe(warningModal.dueDate)}).`;
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Frühwarnung konnte nicht ausgestellt werden.';
  } finally {
    issuingWarning.value = false;
  }
}

async function signWarning(warning: EarlyWarningRow) {
  error.value = null;
  try {
    await api.signEarlyWarning(warning.id);
    await load();
    successMsg.value = `Frühwarnung für ${warning.studentName} als unterschrieben zurückverfolgt.`;
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Rücklauf konnte nicht bestätigt werden.';
  }
}

async function resolveWarning(warning: EarlyWarningRow) {
  error.value = null;
  try {
    await api.resolveEarlyWarning(warning.id);
    await load();
    successMsg.value = `Frühwarnung für ${warning.studentName} als erledigt markiert.`;
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Frühwarnung konnte nicht erledigt werden.';
  }
}

async function deleteWarning(warning: EarlyWarningRow) {
  if (!confirm(`Frühwarnung für ${warning.studentName} wirklich löschen?`)) return;
  error.value = null;
  try {
    await api.deleteEarlyWarning(warning.id);
    await load();
    successMsg.value = 'Frühwarnung gelöscht.';
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Löschen fehlgeschlagen.';
  }
}

function homeworkSummary(homework: EvaluationHomework[]): string {
  const points = homework.reduce((sum, hw) => sum + hw.points, 0);
  const max = homework.reduce((sum, hw) => sum + hw.maxPoints, 0);
  return `${homework.length} HÜ · ${points}/${max} P.`;
}

function warningStatusBadge(warning: EarlyWarningRow): { label: string; class: string } {
  if (warning.status === 'resolved') return { label: 'Erledigt', class: 'sm-badge-graded' };
  if (warning.isSigned) return { label: 'Unterschrieben', class: 'sm-badge-submitted' };
  if (warning.isOverdue) return { label: `Überfällig (${warning.daysOverdue} T.)`, class: 'sm-badge-overdue' };
  return { label: 'Offen', class: 'sm-badge-open' };
}

const activeWarnings = computed(
  () => evaluation.value?.earlyWarnings.filter((w) => w.status !== 'resolved') ?? [],
);

const weightsSum = computed(() => {
  const values = [
    parseThreshold(weightsDraft.weightSchularbeiten),
    parseThreshold(weightsDraft.weightTests),
    parseThreshold(weightsDraft.weightParticipation),
    parseThreshold(weightsDraft.weightObservations),
    parseThreshold(weightsDraft.weightHomework),
  ];
  return values.every((v) => v !== null) ? values.reduce((sum, v) => sum + (v ?? 0), 0) : null;
});
</script>

<template>
  <div>
    <div v-if="error" class="sm-alert sm-alert-error">{{ error }}</div>
    <div v-if="successMsg" class="sm-alert sm-alert-success">{{ successMsg }}</div>

    <div class="sm-card">
      <div class="sm-row-between">
        <div>
          <h3 style="margin: 0 0 4px; font-size: 17px">Noten &amp; Frühwarnung</h3>
          <p class="sm-muted" style="margin: 0; font-size: 13px">
            Semester {{ evaluation?.suggestedSemester ?? '…' }} (automatisch aus dem Schuljahr bestimmt) ·
            Erste Semesterhälfte endet am {{ formatDateDe(evaluation?.firstSemesterEnd) }}.
            Der Notenvorschlag gewichtet nur die Bereiche, für die Daten vorliegen.
          </p>
        </div>
        <a class="sm-btn sm-btn-sm" :href="api.gradeExportUrl(course.id)">
          CSV-Export (WebUntis-Format)
        </a>
      </div>
    </div>

    <div v-if="loading" class="sm-card sm-muted">Lade Noten …</div>

    <template v-else-if="evaluation">
      <!-- Notentabelle -->
      <div class="sm-card">
        <h3 style="margin: 0 0 8px; font-size: 16px">Notenvorschlag &amp; Endnoten (Semester {{ evaluation.suggestedSemester }})</h3>
        <div v-if="evaluation.students.length === 0" class="sm-muted" style="font-size: 13px">
          Keine Schüler in diesem Kurs.
        </div>
        <div v-else class="sm-table-wrap">
          <table class="sm-table">
            <thead>
              <tr>
                <th>Schüler</th>
                <th title="Durchschnitt der bewerteten, zählenden Schularbeiten">SA Ø</th>
                <th title="Durchschnitt der bewerteten Tests/Wiederholungen">Test Ø</th>
                <th title="Mitarbeit-Score 1–5 (3,0 = neutral)">Mitarbeit</th>
                <th title="Beobachtungen über Notenschlüssel">Beobacht.</th>
                <th title="Hausübungen über Notenschlüssel (bewertete Runden)">HÜ</th>
                <th title="Gewichteter rechnerischer Schnitt">Berechnet</th>
                <th title="Gerundeter Notenvorschlag (1–5)">Vorschlag</th>
                <th>Frühwarnung</th>
                <th style="width: 90px">Endnote</th>
                <th style="min-width: 180px">Bemerkung</th>
                <th></th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="student in evaluation.students" :key="student.studentUid">
                <td style="font-weight: 600">{{ student.displayName }}</td>
                <td>{{ formatNumber(student.breakdown.schularbeitenAverage, 2) }}</td>
                <td>{{ formatNumber(student.breakdown.testsAverage, 2) }}</td>
                <td>{{ formatNumber(student.breakdown.participationScore, 2) }}</td>
                <td>{{ student.breakdown.observationsScore ?? '–' }}</td>
                <td>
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
                  <span v-if="student.hasActiveEarlyWarning" class="sm-badge sm-badge-overdue">Aktiv</span>
                  <button
                    v-else-if="student.earlyWarningSuggestion.shouldWarn"
                    type="button"
                    class="sm-btn sm-btn-sm"
                    :title="student.earlyWarningSuggestion.reasons.join('; ')"
                    @click="openWarningModal(student)"
                  >
                    Vorschlag: ausstellen
                  </button>
                  <span v-else class="sm-muted">–</span>
                </td>
                <td>
                  <select
                    v-model="finalGradeDrafts[student.studentUid].manualGrade"
                    class="sm-select"
                    :aria-label="`Endnote für ${student.displayName}`"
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
                  />
                </td>
                <td>
                  <button
                    type="button"
                    class="sm-btn sm-btn-sm"
                    :disabled="finalGradeDrafts[student.studentUid]?.saving"
                    @click="saveFinalGrade(student)"
                  >
                    {{ finalGradeDrafts[student.studentUid]?.saving ? '…' : 'Speichern' }}
                  </button>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>

      <!-- Frühwarnungen -->
      <details class="sm-card" :open="warningsOpen" @toggle="warningsOpen = ($event.target as HTMLDetailsElement).open">
        <summary style="cursor: pointer">
          <h3 style="display: inline; margin: 0; font-size: 16px">Frühwarnungen (§ 19 Abs. 4 SchUG)</h3>
          <span class="sm-badge" :class="activeWarnings.length > 0 ? 'sm-badge-overdue' : 'sm-badge-open'" style="margin-left: 8px">
            {{ activeWarnings.length }} aktiv
          </span>
        </summary>
        <div style="height: 10px"></div>
        <div v-if="activeWarnings.length === 0" class="sm-muted" style="font-size: 13px">
          Keine aktiven Frühwarnungen in diesem Kurs. Vorschläge erscheinen bei den Schülern, deren Leistung die
          Frühwarn-Kriterien erfüllt (Schularbeit Note 5, ≥ 2 Tests Note 5, stark negative Mitarbeit, ≥ 3 nicht
          abgegebene HÜ, Notendurchschnitt ≥ 4,5).
        </div>
        <div v-else class="sm-table-wrap">
          <table class="sm-table">
            <thead>
              <tr>
                <th>Schüler</th>
                <th>Semester</th>
                <th>Begründung</th>
                <th>Ausgestellt</th>
                <th>Frist</th>
                <th>Status</th>
                <th></th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="warning in evaluation.earlyWarnings" :key="warning.id">
                <td style="font-weight: 600">{{ warning.studentName }}</td>
                <td>{{ warning.semester }}</td>
                <td style="max-width: 320px; font-size: 13px">{{ warning.reason }}</td>
                <td>{{ formatDateDe(warning.issuedDate) }}</td>
                <td>{{ formatDateDe(warning.dueDate) }}</td>
                <td>
                  <span class="sm-badge" :class="warningStatusBadge(warning).class">
                    {{ warningStatusBadge(warning).label }}
                  </span>
                </td>
                <td>
                  <div class="sm-flex-gap" style="flex-wrap: nowrap">
                    <button
                      v-if="!warning.isSigned && warning.status !== 'resolved'"
                      type="button"
                      class="sm-btn sm-btn-sm"
                      @click="signWarning(warning)"
                    >
                      Unterschrieben
                    </button>
                    <button
                      v-if="warning.status !== 'resolved'"
                      type="button"
                      class="sm-btn sm-btn-sm"
                      @click="resolveWarning(warning)"
                    >
                      Erledigt
                    </button>
                    <button
                      type="button"
                      class="sm-btn sm-btn-danger sm-btn-sm"
                      @click="deleteWarning(warning)"
                    >
                      Löschen
                    </button>
                  </div>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </details>

      <!-- Gewichtung -->
      <details class="sm-card" :open="weightsOpen" @toggle="weightsOpen = ($event.target as HTMLDetailsElement).open">
        <summary style="cursor: pointer">
          <h3 style="display: inline; margin: 0; font-size: 16px">Gewichtung der Bereiche</h3>
        </summary>
        <div style="height: 10px"></div>
        <div class="sm-flex-gap" style="flex-wrap: wrap; margin-bottom: 10px">
          <div class="sm-field" style="width: 150px">
            <label>Schularbeiten (%)</label>
            <input v-model="weightsDraft.weightSchularbeiten" type="number" min="0" max="100" step="1" class="sm-input" @input="weightsDirty = true" />
          </div>
          <div class="sm-field" style="width: 150px">
            <label>Tests (%)</label>
            <input v-model="weightsDraft.weightTests" type="number" min="0" max="100" step="1" class="sm-input" @input="weightsDirty = true" />
          </div>
          <div class="sm-field" style="width: 150px">
            <label>Mitarbeit (%)</label>
            <input v-model="weightsDraft.weightParticipation" type="number" min="0" max="100" step="1" class="sm-input" @input="weightsDirty = true" />
          </div>
          <div class="sm-field" style="width: 150px">
            <label>Beobachtungen (%)</label>
            <input v-model="weightsDraft.weightObservations" type="number" min="0" max="100" step="1" class="sm-input" @input="weightsDirty = true" />
          </div>
          <div class="sm-field" style="width: 150px">
            <label>Hausübungen (%)</label>
            <input v-model="weightsDraft.weightHomework" type="number" min="0" max="100" step="1" class="sm-input" @input="weightsDirty = true" />
          </div>
        </div>
        <div class="sm-row-between">
          <p class="sm-muted" style="margin: 0; font-size: 12px">
            Summe: {{ weightsSum !== null ? `${formatNumber(weightsSum, 0)} %` : '–' }} – die Gewichtung wird auf die
            Bereiche normalisiert, für die tatsächlich Daten vorliegen. Eine 0 schaltet einen Bereich aus.
          </p>
          <button type="button" class="sm-btn sm-btn-primary sm-btn-sm" :disabled="savingWeights || !weightsDirty" @click="saveWeights">
            {{ savingWeights ? 'Speichern …' : 'Gewichtung speichern' }}
          </button>
        </div>
      </details>
    </template>

    <!-- Frühwarnung ausstellen Modal -->
    <div v-if="warningModal.show" class="sm-modal-backdrop" @click.self="warningModal.show = false">
      <div class="sm-modal" style="max-width: 560px">
        <h2>Frühwarnung ausstellen</h2>
        <div v-if="error" class="sm-alert sm-alert-error">{{ error }}</div>
        <p class="sm-muted" style="margin: 0 0 12px; font-size: 13px">
          Schüler: <strong>{{ warningModal.studentName }}</strong> · Semester {{ warningModal.semester }}
        </p>
        <form @submit.prevent="submitWarning">
          <div class="sm-field">
            <label>Begründung (§ 19 Abs. 4 SchUG)</label>
            <textarea
              v-model="warningModal.reason"
              class="sm-textarea"
              rows="3"
              placeholder="z. B. zwei Schularbeiten mit Note 5, drei nicht abgegebene Hausübungen …"
              required
            ></textarea>
          </div>
          <div class="sm-flex-gap">
            <div class="sm-field" style="flex: 1">
              <label>Rücklauf-Frist</label>
              <input v-model="warningModal.dueDate" type="date" class="sm-input" required />
            </div>
            <div class="sm-field" style="width: 140px">
              <label>Semester</label>
              <select v-model.number="warningModal.semester" class="sm-select">
                <option :value="1">1. Halbjahr</option>
                <option :value="2">2. Halbjahr</option>
              </select>
            </div>
          </div>
          <div class="sm-flex-gap" style="justify-content: flex-end; margin-top: 16px">
            <button type="button" class="sm-btn" @click="warningModal.show = false">Abbrechen</button>
            <button type="submit" class="sm-btn sm-btn-primary" :disabled="issuingWarning">
              {{ issuingWarning ? 'Wird ausgestellt …' : 'Frühwarnung ausstellen' }}
            </button>
          </div>
        </form>
      </div>
    </div>
  </div>
</template>
