<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import { api } from '../../api/client';
import UntisLinkCard from './UntisLinkCard.vue';
import { parseThreshold } from '../../utils/assessment-grade';
import { formatNumber } from '../../utils/grades';
import { createSaveQueue, hasBadInput } from '../../utils/save-queue';
import SaveStatus from './SaveStatus.vue';
import type {
  Course,
  CourseTimetableResponse,
  CourseWeights,
  CustomGradeType,
  GradeAuditEntry,
  GradeEvaluation,
  GradeMethod,
  GradeType,
  StudentVisiblePart,
  UntisLink,
} from '../../types';

const props = defineProps<{
  course: Course;
  aiEnabled?: boolean;
  timetable?: CourseTimetableResponse | null;
}>();

const emit = defineEmits<{
  courseUpdated: [course: Course];
  openGradeTypes: [];
  openAiRules: [];
  webUntisChanged: [enabled: boolean];
  untisLinked: [link: UntisLink, courseId: number];
}>();

/** Nur eine neue Eingabe: Der gespeicherte Link ist geheim und wird nicht angezeigt. */
const webUntisIcsUrl = ref('');
const webUntisConfigured = ref(false);
const savingWebUntis = ref(false);
const webUntisStatus = ref<string | null>(null);

async function loadWebUntisIcs() {
  try {
    const res = await api.getTeacherWebUntisIcs();
    webUntisConfigured.value = res.configured;
  } catch {
    // ignore
  }
}
void loadWebUntisIcs();

let webUntisPending: Promise<void> = Promise.resolve();
function saveWebUntisIcs(clear = false) {
  webUntisPending = doSaveWebUntisIcs(clear);
}

async function doSaveWebUntisIcs(clear: boolean) {
  savingWebUntis.value = true;
  error.value = null;
  webUntisStatus.value = null;
  try {
    const res = await api.updateTeacherWebUntisIcs(clear ? '' : webUntisIcsUrl.value.trim());
    webUntisConfigured.value = res.configured;
    webUntisIcsUrl.value = '';
    webUntisStatus.value = res.configured
      ? `WebUntis-Kalender gespeichert (${res.eventCount} Termine, davon ${res.examCount} erkannte Schularbeiten/Tests/Überprüfungen).`
      : 'WebUntis-Kalender entfernt.';
    emit('webUntisChanged', res.configured);
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'WebUntis-ICS konnte nicht geladen werden.';
  } finally {
    savingWebUntis.value = false;
  }
}

const GRADE_TYPE_LABELS: Record<GradeType, string> = {
  hausuebungen: 'Hausübungen',
  mitarbeit: 'Mitarbeit',
  tests: 'Tests',
  schularbeiten: 'Schularbeiten',
  muendliche_pruefungen: 'Mündliche Prüfungen',
  ueberpruefungen: 'Überprüfungen',
};

const activeGradeTypeLabels = computed(() => {
  const sys = props.course.gradeTypes.map((t) => GRADE_TYPE_LABELS[t] ?? t);
  const custom = props.course.customGradeTypes.map((ct) => ct.label);
  return [...sys, ...custom];
});

const DEFAULT_VISIBLE_PARTS: StudentVisiblePart[] = ['arbeiten', 'hausuebungen', 'endnote'];
const STUDENT_VISIBILITY_OPTIONS: Array<{ id: StudentVisiblePart; label: string; hint: string }> = [
  { id: 'arbeiten', label: 'Schularbeiten, Tests & Mündl. Prüfungen', hint: 'Eigene Punkte und Noten (ohne interne Notizen)' },
  { id: 'hausuebungen', label: 'Zurückgegebene Hausübungen', hint: 'Punkte & Feedback nach der Rückgabe' },
  { id: 'ueberpruefungen', label: 'Überprüfungen', hint: 'Erreichte Punkte bei Mitarbeitsüberprüfungen' },
  { id: 'mitarbeit', label: 'Mitarbeit', hint: 'Eigene Bilanz (+ / ~ / −) & Mitarbeit-Score' },
  { id: 'teilnoten', label: 'Teilnoten / Bereichsschnitte', hint: 'Schnitte je Bereich (z. B. Test Ø, HÜ-Note)' },
  { id: 'notenvorschlag', label: 'Aktueller Notenvorschlag', hint: 'Gerundete Gesamteinschätzung (1–5)' },
  { id: 'endnote', label: 'Semester-Endnote', hint: 'Manuell eingetragene Halbjahres- bzw. Jahresnote' },
];
const visiblePartsDraft = ref<StudentVisiblePart[]>([...(props.course.studentVisibleParts ?? DEFAULT_VISIBLE_PARTS)]);
const savingVisibility = ref(false);
watch(
  () => props.course.studentVisibleParts,
  (parts) => {
    visiblePartsDraft.value = [...(parts ?? DEFAULT_VISIBLE_PARTS)];
  },
);

const loading = ref(false);
const error = ref<string | null>(null);
const successMsg = ref<string | null>(null);
const evaluation = ref<GradeEvaluation | null>(null);
const queue = createSaveQueue();
const untisLinkCardRef = ref<InstanceType<typeof UntisLinkCard> | null>(null);

/** Wartet auf laufende Speicherungen und liefert die Meldungen zu nicht gespeicherten Eingaben. */
async function finishSaving(): Promise<string[]> {
  await Promise.all([queue.idle(), webUntisPending]);
  const unsaved = [...queue.state.errors.values()].map((e) => e.message);
  if (webUntisIcsUrl.value.trim() !== '') unsaved.push('WebUntis-Kalender (ICS-Link)');
  return [...unsaved, ...((await untisLinkCardRef.value?.finishSaving()) ?? [])];
}

defineExpose({ finishSaving });

const auditEntries = ref<GradeAuditEntry[]>([]);
const loadingAudit = ref(false);
const auditLoaded = ref(false);

async function saveStudentVisibility() {
  savingVisibility.value = true;
  error.value = null;
  try {
    const res = await api.updateCourseStudentVisibility(props.course.id, visiblePartsDraft.value);
    emit('courseUpdated', res.course);
    successMsg.value = 'Sichtbarkeit für Schüler gespeichert.';
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Sichtbarkeit konnte nicht gespeichert werden.';
  } finally {
    savingVisibility.value = false;
  }
}

async function toggleAudit(event: Event) {
  const open = (event.target as HTMLDetailsElement).open;
  if (!open || auditLoaded.value) return;
  loadingAudit.value = true;
  try {
    const res = await api.getCourseGradeAudit(props.course.id);
    auditEntries.value = res.entries;
    auditLoaded.value = true;
  } catch {
    auditEntries.value = [];
  } finally {
    loadingAudit.value = false;
  }
}

function formatAuditSnap(snap: Record<string, unknown> | null): string {
  if (!snap) return '–';
  const parts: string[] = [];
  if (snap.isAbsent) parts.push('Abwesend');
  if (snap.points !== null && snap.points !== undefined) parts.push(`${snap.points} Pkt.`);
  if (snap.grade !== null && snap.grade !== undefined) parts.push(`Note ${snap.grade}`);
  if (snap.manualGrade !== null && snap.manualGrade !== undefined) parts.push(`Endnote ${snap.manualGrade}`);
  if (snap.semester !== null && snap.semester !== undefined) parts.push(`${snap.semester}. Sem.`);
  if (snap.note) parts.push(`„${snap.note}“`);
  return parts.length > 0 ? parts.join(' · ') : '–';
}

type SystemWeightKey = Exclude<keyof CourseWeights, 'customWeights'>;

interface WeightField {
  key: SystemWeightKey;
  type: GradeType;
  label: string;
}
const WEIGHT_FIELDS: WeightField[] = [
  { key: 'weightSchularbeiten', type: 'schularbeiten', label: 'Schularbeiten' },
  { key: 'weightTests', type: 'tests', label: 'Tests' },
  { key: 'weightMuendlichePruefungen', type: 'muendliche_pruefungen', label: 'Mündliche Prüfungen' },
  { key: 'weightParticipation', type: 'mitarbeit', label: 'Mitarbeit' },
  { key: 'weightObservations', type: 'ueberpruefungen', label: 'Überprüfungen' },
  { key: 'weightHomework', type: 'hausuebungen', label: 'Hausübungen' },
];
const weightFields = computed(() => WEIGHT_FIELDS.filter((f) => props.course.gradeTypes.includes(f.type)));

const weightsDraft = reactive<Record<SystemWeightKey, string | number>>({
  weightSchularbeiten: '40',
  weightTests: '20',
  weightMuendlichePruefungen: '10',
  weightParticipation: '25',
  weightObservations: '10',
  weightHomework: '5',
});
const customWeightsDraft = reactive<Record<string, string | number>>({});

const gradeMethodDraft = ref<GradeMethod>('mean');
type OptionKey = 'fiveBest' | 'fiveFloorPercent' | 'sixBelowPercent';
interface OptionField {
  key: OptionKey;
  label: string;
  min: number;
  max: number;
  step: number;
  hint: string;
}
const OPTION_FIELDS: OptionField[] = [
  {
    key: 'sixBelowPercent',
    label: 'Fünfer als 6 unter (%)',
    min: 0,
    max: 100,
    step: 1,
    hint: 'Nur gewichtetes Mittel: Ein Fünfer mit weniger Punkten als dieser Anteil zählt als 6. 0 = aus.',
  },
  {
    key: 'fiveBest',
    label: 'Bester Fünfer',
    min: 4.5,
    max: 5,
    step: 0.1,
    hint: 'Nur Median: Kommanote eines Fünfers knapp unter der Grenze zur 4 (4,5–5,0).',
  },
  {
    key: 'fiveFloorPercent',
    label: 'Fix 5,0 unter (%)',
    min: 0,
    max: 100,
    step: 1,
    hint: 'Nur Median: Unter diesem Anteil der Punkte gilt fix 5,0; darüber steigt die Kommanote bis zum besten Fünfer.',
  },
];
const optionsDraft = reactive<Record<OptionKey, string | number>>({
  fiveBest: '4.5',
  fiveFloorPercent: '0',
  sixBelowPercent: '0',
});

watch(
  () => props.course.id,
  () => {
    auditLoaded.value = false;
    auditEntries.value = [];
  },
);

watch(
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
    const res = await api.getGradeEvaluation(props.course.id);
    evaluation.value = res.evaluation;
    syncWeightsDraft(res.evaluation);
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Einstellungen konnten nicht geladen werden.';
    evaluation.value = null;
  } finally {
    loading.value = false;
  }
}

function syncWeightsDraft(ev: GradeEvaluation) {
  weightsDraft.weightSchularbeiten = String(ev.weights.weightSchularbeiten);
  weightsDraft.weightTests = String(ev.weights.weightTests);
  weightsDraft.weightMuendlichePruefungen = String(ev.weights.weightMuendlichePruefungen);
  weightsDraft.weightParticipation = String(ev.weights.weightParticipation);
  weightsDraft.weightObservations = String(ev.weights.weightObservations);
  weightsDraft.weightHomework = String(ev.weights.weightHomework);
  for (const customType of props.course.customGradeTypes) {
    customWeightsDraft[customType.typeKey] = String(ev.weights.customWeights[customType.typeKey] ?? customType.weight);
  }
  gradeMethodDraft.value = ev.gradeOptions.gradeMethod;
  for (const field of OPTION_FIELDS) optionsDraft[field.key] = String(ev.gradeOptions[field.key]);
}

function saveGradeMethod() {
  if (!evaluation.value) return;
  const value = gradeMethodDraft.value;
  if (value === evaluation.value.gradeOptions.gradeMethod) return;
  void saveCourseSetting('gradeMethod', () => evaluation.value?.gradeOptions.gradeMethod === value, { gradeMethod: value });
}

function saveOption(field: OptionField, event: Event) {
  if (!evaluation.value) return;
  const value = hasBadInput(event) ? null : parseThreshold(optionsDraft[field.key]);
  if (value === null || value < field.min || value > field.max) {
    queue.fail(field.key, `${field.label}: Bitte einen Wert von ${formatNumber(field.min, 1)} bis ${formatNumber(field.max, 0)} angeben.`);
    return;
  }
  if (value === evaluation.value.gradeOptions[field.key]) {
    queue.clear(field.key);
    return;
  }
  void saveCourseSetting(field.key, () => evaluation.value?.gradeOptions[field.key] === value, { [field.key]: value });
}

function saveCourseSetting(key: string, unchanged: () => boolean, payload: Parameters<typeof api.updateCourseWeights>[1]) {
  const courseId = props.course.id;
  return queue.enqueue(key, async () => {
    if (props.course.id === courseId && unchanged()) return;
    await api.updateCourseWeights(courseId, payload);
    const res = await api.getGradeEvaluation(courseId);
    if (props.course.id === courseId) evaluation.value = res.evaluation;
  });
}

function saveWeight(field: WeightField, event: Event) {
  if (!evaluation.value) return;
  const value = hasBadInput(event) ? null : parseThreshold(weightsDraft[field.key]);
  if (value === null || value < 0 || value > 100) {
    queue.fail(field.key, `Gewichtung ${field.label}: Bitte einen Wert von 0 bis 100 angeben.`);
    return;
  }
  if (value === evaluation.value.weights[field.key]) {
    queue.clear(field.key);
    return;
  }
  const courseId = props.course.id;
  void queue.enqueue(field.key, async () => {
    if (props.course.id === courseId && evaluation.value?.weights[field.key] === value) return;
    await api.updateCourseWeights(courseId, { [field.key]: value });
    const res = await api.getGradeEvaluation(courseId);
    if (props.course.id === courseId) evaluation.value = res.evaluation;
  });
}

function saveCustomWeight(customType: CustomGradeType, event: Event) {
  if (!evaluation.value) return;
  const value = hasBadInput(event) ? null : parseThreshold(customWeightsDraft[customType.typeKey]);
  if (value === null || value < 0 || value > 100) {
    queue.fail(customType.typeKey, `Gewichtung ${customType.label}: Bitte einen Wert von 0 bis 100 angeben.`);
    return;
  }
  const current = evaluation.value.weights.customWeights[customType.typeKey] ?? customType.weight;
  if (value === current) {
    queue.clear(customType.typeKey);
    return;
  }
  const courseId = props.course.id;
  void queue.enqueue(customType.typeKey, async () => {
    if (props.course.id === courseId) {
      const latest = evaluation.value?.weights.customWeights[customType.typeKey] ?? customType.weight;
      if (latest === value) return;
    }
    await api.updateCourseWeights(courseId, { customWeights: { [customType.typeKey]: value } });
    const res = await api.getGradeEvaluation(courseId);
    if (props.course.id === courseId) evaluation.value = res.evaluation;
  });
}

const weightsSum = computed(() => {
  const values = [
    ...weightFields.value.map((field) => parseThreshold(weightsDraft[field.key])),
    ...props.course.customGradeTypes.map((ct) => parseThreshold(customWeightsDraft[ct.typeKey] ?? '')),
  ];
  return values.every((v) => v !== null) ? values.reduce<number>((sum, v) => sum + (v ?? 0), 0) : null;
});
</script>

<template>
  <div>
    <div v-if="error" class="sm-alert sm-alert-error">{{ error }}</div>
    <div v-if="successMsg" class="sm-alert sm-alert-success">{{ successMsg }}</div>

    <SaveStatus :queue="queue" />

    <!-- Notenarten & KI-Regeln -->
    <div class="sm-card">
      <h3 style="margin: 0 0 10px; font-size: 16px">Notenarten &amp; KI-Regeln</h3>
      <div class="sm-row-between" style="flex-wrap: wrap; gap: 10px">
        <div>
          <strong style="font-size: 14px">Aktive Notenarten</strong>
          <div class="sm-muted" style="font-size: 13px; margin-top: 2px">
            {{ activeGradeTypeLabels.length > 0 ? activeGradeTypeLabels.join(' · ') : 'Keine ausgewählt' }}
          </div>
        </div>
        <button type="button" class="sm-btn sm-btn-sm" @click="emit('openGradeTypes')">
          Notenarten bearbeiten
        </button>
      </div>

      <div
        v-if="aiEnabled"
        class="sm-row-between"
        style="flex-wrap: wrap; gap: 10px; margin-top: 12px; padding-top: 12px; border-top: 1px solid var(--sm-border)"
      >
        <div>
          <strong style="font-size: 14px">KI-Korrekturregeln</strong>
          <div class="sm-muted" style="font-size: 13px; margin-top: 2px">
            {{ course.aiPrompt ? 'Unterrichtsspezifische KI-Regeln hinterlegt.' : 'Standard-Regeln der Lehrkraft aktiv.' }}
          </div>
        </div>
        <button type="button" class="sm-btn sm-btn-sm" @click="emit('openAiRules')">
          KI-Regeln bearbeiten
        </button>
      </div>
    </div>

    <!-- WebUntis-Stundenplan (ICS-Abo je Lehrkraft) -->
    <div class="sm-card">
      <h3 style="margin: 0 0 6px; font-size: 16px">WebUntis-Stundenplan (ICS-Abo)</h3>
      <p class="sm-muted" style="margin: 0 0 10px; font-size: 13px">
        Persönlicher Kalender-Abo-Link aus WebUntis (gilt für alle deine Unterrichte). Liefert die nächsten Stunden für
        HÜ-Fristen sowie erkannte Schularbeiten, Tests und Überprüfungen.
      </p>
      <div class="sm-flex-gap" style="flex-wrap: wrap">
        <input
          v-model="webUntisIcsUrl"
          type="url"
          class="sm-input"
          style="flex: 1; min-width: 240px"
          autocomplete="off"
          :placeholder="webUntisConfigured ? 'Link gespeichert. Zum Ersetzen neuen Link einfügen' : 'https://…webuntis.com/WebUntis/ical/…'"
        />
        <button
          type="button"
          class="sm-btn sm-btn-primary sm-btn-sm"
          :disabled="savingWebUntis || webUntisIcsUrl.trim() === ''"
          @click="saveWebUntisIcs(false)"
        >
          {{ savingWebUntis ? 'Prüfe …' : 'Speichern & prüfen' }}
        </button>
        <button
          v-if="webUntisConfigured"
          type="button"
          class="sm-btn sm-btn-danger sm-btn-sm"
          :disabled="savingWebUntis"
          @click="saveWebUntisIcs(true)"
        >
          Entfernen
        </button>
      </div>
      <div v-if="webUntisStatus" class="sm-alert sm-alert-success" style="margin-top: 10px; margin-bottom: 0; font-size: 13px">
        {{ webUntisStatus }}
      </div>
    </div>

    <UntisLinkCard :course="course" :timetable="timetable" ref="untisLinkCardRef" @linked="(link, courseId) => emit('untisLinked', link, courseId)" />

    <!-- Sichtbarkeit für Schüler -->
    <div class="sm-card">
      <h3 style="margin: 0 0 6px; font-size: 16px">Sichtbarkeit für Schüler (Tab „Noten“)</h3>
      <p class="sm-muted" style="margin: 0 0 10px; font-size: 13px">
        Lege für diesen Unterricht fest, welche Teilbereiche Schüler in ihrer eigenen Notenübersicht sehen dürfen. Interne Notizen und Frühwarnungen bleiben immer unsichtbar.
      </p>
      <div style="display: flex; flex-direction: column; gap: 6px; margin-bottom: 12px">
        <label
          v-for="opt in STUDENT_VISIBILITY_OPTIONS"
          :key="opt.id"
          style="display: flex; align-items: flex-start; gap: 8px; margin: 0; font-weight: normal; cursor: pointer"
        >
          <input v-model="visiblePartsDraft" type="checkbox" :value="opt.id" style="margin-top: 3px" />
          <span>
            <strong>{{ opt.label }}</strong>
            <span class="sm-muted" style="display: block; font-size: 12px">{{ opt.hint }}</span>
          </span>
        </label>
      </div>
      <button type="button" class="sm-btn sm-btn-primary sm-btn-sm" :disabled="savingVisibility" @click="saveStudentVisibility">
        {{ savingVisibility ? 'Speichern …' : 'Sichtbarkeit speichern' }}
      </button>
    </div>

    <!-- Gewichtung & Berechnung -->
    <div class="sm-card">
      <h3 style="margin: 0 0 10px; font-size: 16px">Gewichtung &amp; Berechnung</h3>
      <div v-if="loading" class="sm-muted">Lade Gewichtungen …</div>
      <template v-else-if="evaluation">
        <div class="sm-field">
          <label>Notenvorschlag berechnen als</label>
          <div class="sm-flex-gap" style="flex-wrap: wrap; gap: 6px 18px">
            <label style="display: inline-flex; align-items: center; gap: 6px; margin: 0; font-weight: normal; cursor: pointer">
              <input v-model="gradeMethodDraft" type="radio" value="mean" @change="saveGradeMethod" />
              Gewichtetes Mittel
            </label>
            <label style="display: inline-flex; align-items: center; gap: 6px; margin: 0; font-weight: normal; cursor: pointer">
              <input v-model="gradeMethodDraft" type="radio" value="median" @change="saveGradeMethod" />
              Gewichteter Median
            </label>
          </div>
          <p class="sm-muted" style="font-size: 12px; margin: 6px 0 0">
            Median: Jede Arbeit geht mit einer Kommanote aus ihren Punkten ein (z. B. knapper Zweier 2,49, voller Einser
            1,00) und trägt einen gleichen Anteil am Gewicht ihres Bereichs; Mitarbeit, Überprüfungen und HÜ zählen je als
            ein Wert. Die Kommanoten dienen nur der Reihung, Schüler sehen sie nicht.
          </p>
        </div>
        <div class="sm-flex-gap" style="flex-wrap: wrap; margin-bottom: 10px">
          <div v-for="field in OPTION_FIELDS" :key="field.key" class="sm-field" style="width: 170px" :title="field.hint">
            <label>{{ field.label }}</label>
            <input
              v-model="optionsDraft[field.key]"
              type="number"
              :min="field.min"
              :max="field.max"
              :step="field.step"
              class="sm-input"
              :aria-label="field.hint"
              @keydown.enter.prevent="saveOption(field, $event)"
              @blur="saveOption(field, $event)"
            />
            <p class="sm-muted" style="font-size: 11px; margin: 4px 0 0">{{ field.hint }}</p>
          </div>
        </div>
        <label style="margin-bottom: 4px">Gewichtung der Bereiche</label>
        <div class="sm-flex-gap" style="flex-wrap: wrap; margin-bottom: 10px">
          <div v-for="field in weightFields" :key="field.key" class="sm-field" style="width: 150px">
            <label>{{ field.label }} (%)</label>
            <input
              v-model="weightsDraft[field.key]"
              type="number"
              min="0"
              max="100"
              step="1"
              class="sm-input"
              :aria-label="`Gewichtung ${field.label} in Prozent`"
              @keydown.enter.prevent="saveWeight(field, $event)"
              @blur="saveWeight(field, $event)"
            />
          </div>
          <div v-for="customType in props.course.customGradeTypes" :key="customType.typeKey" class="sm-field" style="width: 150px">
            <label>{{ customType.label }} (%)</label>
            <input
              v-model="customWeightsDraft[customType.typeKey]"
              type="number"
              min="0"
              max="100"
              step="1"
              class="sm-input"
              :aria-label="`Gewichtung ${customType.label} in Prozent`"
              @keydown.enter.prevent="saveCustomWeight(customType, $event)"
              @blur="saveCustomWeight(customType, $event)"
            />
          </div>
        </div>
        <div class="sm-row-between">
          <p class="sm-muted" style="margin: 0; font-size: 12px">
            Summe: {{ weightsSum !== null ? `${formatNumber(weightsSum, 0)} %` : '–' }} – die Gewichtung wird auf die
            Bereiche normalisiert, für die tatsächlich Daten vorliegen. Eine 0 schaltet einen Bereich aus.
          </p>
        </div>
      </template>
    </div>

    <!-- Änderungsverlauf -->
    <div class="sm-card">
      <details :key="course.id" @toggle="toggleAudit">
        <summary style="cursor: pointer; font-weight: 600">
          Änderungsverlauf der Noten anzeigen (Arbeiten &amp; Endnoten)
        </summary>
        <div v-if="loadingAudit" class="sm-muted" style="margin-top: 8px; font-size: 13px">Lade Verlauf …</div>
        <div v-else-if="auditEntries.length === 0" class="sm-muted" style="margin-top: 8px; font-size: 13px">
          Noch keine Notenänderungen in diesem Unterricht protokolliert.
        </div>
        <div v-else class="sm-table-wrap" style="margin-top: 8px">
          <table class="sm-table">
            <thead>
              <tr>
                <th>Zeitpunkt</th>
                <th>Bereich</th>
                <th>Schüler</th>
                <th>Lehrkraft</th>
                <th>Vorher</th>
                <th>Nachher</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="entry in auditEntries" :key="entry.id">
                <td class="sm-muted" style="white-space: nowrap">{{ new Date(entry.createdAt).toLocaleString('de-AT') }}</td>
                <td>{{ entry.entityTitle }}</td>
                <td>{{ entry.studentName }}</td>
                <td class="sm-muted">{{ entry.actorName }}</td>
                <td class="sm-muted">{{ formatAuditSnap(entry.oldValue) }}</td>
                <td>{{ formatAuditSnap(entry.newValue) }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </details>
    </div>
  </div>
</template>
