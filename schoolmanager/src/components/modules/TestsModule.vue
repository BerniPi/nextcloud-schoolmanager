<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import { api } from '../../api/client';
import {
  isPointScale,
  parseThreshold,
  percentToPoints,
  pointsToPercent,
  scalesEqual,
  validatePointThresholds,
  validateScaleThresholds,
} from '../../utils/assessment-grade';
import { assessmentBadgeClass, assessmentTypeLabel, formatDateDe, formatNumber } from '../../utils/grades';
import type {
  AssessmentFile,
  AssessmentRosterRow,
  AssessmentSummary,
  AssessmentType,
  Course,
  CourseTimetableResponse,
  GradeScaleThreshold,
  GradingScaleTemplate,
  TimetableEvent,
} from '../../types';
import AssessmentFileLinks from './AssessmentFileLinks.vue';
import AssessmentRoster from './AssessmentRoster.vue';

const props = defineProps<{
  course: Course;
  timetable?: CourseTimetableResponse | null;
}>();

const loading = ref(false);
const error = ref<string | null>(null);
const successMsg = ref<string | null>(null);

const assessments = ref<AssessmentSummary[]>([]);
const templates = ref<GradingScaleTemplate[]>([]);

const activeAssessment = ref<AssessmentSummary | null>(null);
const rosterRef = ref<InstanceType<typeof AssessmentRoster> | null>(null);

const showAssessmentModal = ref(false);
const editingAssessmentId = ref<number | null>(null);
const editingGradedCount = ref(0);
const savingAssessment = ref(false);

// Dateien im Dialog: bereits hinterlegte (sofort löschbar) + neu gewählte (werden beim Speichern hochgeladen).
const existingFiles = ref<AssessmentFile[]>([]);
const pendingFiles = ref<Array<{ file: File; label: string }>>([]);
const fileLabel = ref('Angabe');
const FILE_LABEL_SUGGESTIONS = ['Angabe', 'Angabe A', 'Angabe B', 'Lösung', 'Lösung A', 'Lösung B', 'Notenschlüssel'];

function resetFileState(files: AssessmentFile[] = []) {
  existingFiles.value = [...files];
  pendingFiles.value = [];
  fileLabel.value = 'Angabe';
}

function onFilesPicked(event: Event) {
  const input = event.target as HTMLInputElement;
  for (const file of Array.from(input.files ?? [])) {
    pendingFiles.value.push({ file, label: fileLabel.value.trim() });
  }
  input.value = '';
}

async function removeExistingFile(file: AssessmentFile) {
  if (!confirm(`Datei „${file.fileName}“ löschen? Sie wird auch aus deinem Nextcloud-Ordner entfernt (Papierkorb).`)) return;
  try {
    const res = await api.deleteAssessmentFile(file.id);
    existingFiles.value = res.files;
    void load();
  } catch (e) {
    scaleError.value = e instanceof Error ? e.message : 'Datei konnte nicht gelöscht werden.';
  }
}

/** Lädt die im Dialog gewählten Dateien hoch; liefert Fehlermeldungen (die Arbeit selbst ist schon gespeichert). */
async function uploadPendingFiles(assessmentId: number): Promise<string[]> {
  const errors: string[] = [];
  for (const item of pendingFiles.value) {
    try {
      await api.uploadAssessmentFiles(assessmentId, [item.file], item.label);
    } catch (e) {
      errors.push(`${item.file.name}: ${e instanceof Error ? e.message : 'Upload fehlgeschlagen.'}`);
    }
  }
  pendingFiles.value = [];
  return errors;
}
const scaleError = ref<string | null>(null);
const assessmentForm = reactive({
  title: '',
  type: 'schularbeit' as AssessmentType | string,
  date: '',
  maxPoints: '20',
  note: '',
  isCounted: true,
  repeatOfId: null as number | null,
});
type ScaleMode = 'template' | 'percent' | 'points';
const SCALE_MODES: Array<{ id: ScaleMode; label: string }> = [
  { id: 'template', label: 'Vorlage' },
  { id: 'percent', label: 'Prozentgrenzen' },
  { id: 'points', label: 'Punktegrenzen' },
];
const scaleMode = ref<ScaleMode>('template');
const selectedTemplateId = ref('austrian-standard');
// Index 0-3 = Note 1-4; type="number" liefert nach Eingabe Zahlen, leer ''.
const percentThresholds = ref<Array<number | string>>([88, 75, 60, 50]);
const pointThresholds = ref<Array<number | string>>(['', '', '', '']);
const templateName = ref('');
const templateMsg = ref<string | null>(null);
const savingTemplate = ref(false);

watch(
  () => props.course.id,
  () => {
    activeAssessment.value = null;
    void load();
  },
  { immediate: true },
);

async function load() {
  loading.value = true;
  error.value = null;
  try {
    const res = await api.getAssessments(props.course.id);
    assessments.value = res.assessments;
    templates.value = res.gradingScaleTemplates;
    if (activeAssessment.value) {
      const updated = res.assessments.find((a) => a.id === activeAssessment.value?.id);
      if (updated) activeAssessment.value = updated;
    }
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Tests und Schularbeiten konnten nicht geladen werden.';
  } finally {
    loading.value = false;
  }
}

// ---------------------------------------------------------------------------
// Roster-Navigation (die Detailansicht lebt in AssessmentRoster.vue; sie lädt
// ihre Schülerliste selbst beim Mounten, daher genügt hier das Setzen)
// ---------------------------------------------------------------------------

function openRoster(assessment: AssessmentSummary) {
  activeAssessment.value = assessment;
}

function openRosterById(assessmentId: number) {
  const target = assessments.value.find((a) => a.id === assessmentId);
  if (target) activeAssessment.value = target;
}

function closeRoster() {
  activeAssessment.value = null;
}

// ---------------------------------------------------------------------------
// Anlegen / Bearbeiten
// ---------------------------------------------------------------------------

function applyScaleToForm(scale: GradeScaleThreshold[]) {
  const match = templates.value.find((t) => scalesEqual(t.scale, scale));
  if (match) {
    scaleMode.value = 'template';
    selectedTemplateId.value = match.id;
  } else if (isPointScale(scale)) {
    scaleMode.value = 'points';
    setPointThresholdsFromScale(scale);
  } else {
    scaleMode.value = 'percent';
    setCustomThresholdsFromScale(scale);
  }
}

function openCreateFromTimetable(ev: TimetableEvent) {
  openCreateModal();
  assessmentForm.title = ev.summary || 'Arbeit';
  assessmentForm.date = ev.date;
  if (ev.examKind === 'schularbeit' && hasSchularbeiten.value) {
    assessmentForm.type = 'schularbeit';
  } else if (ev.examKind === 'muendlich' && hasMuendlichePruefungen.value) {
    assessmentForm.type = 'muendlich';
  } else if (hasTests.value) {
    assessmentForm.type = 'test';
  }
}

const detectedAssessments = computed(() =>
  (props.timetable?.upcomingExams ?? []).filter(
    (ev) => ev.examKind === 'schularbeit' || ev.examKind === 'test' || ev.examKind === 'muendlich',
  ),
);

function openCreateModal() {
  editingAssessmentId.value = null;
  compensation.value = null;
  resetFileState();
  assessmentForm.title = '';
  // Erste verfügbare Art nach Priorität Schularbeit > Test > Mündliche Prüfung > eigene Art.
  if (hasSchularbeiten.value) assessmentForm.type = 'schularbeit';
  else if (hasTests.value) assessmentForm.type = 'test';
  else if (hasMuendlichePruefungen.value) assessmentForm.type = 'muendlich';
  else if (props.course.customGradeTypes.length > 0) assessmentForm.type = props.course.customGradeTypes[0].typeKey;
  else assessmentForm.type = 'schularbeit';
  assessmentForm.date = todayIso();
  error.value = null;
  assessmentForm.maxPoints = '20';
  assessmentForm.note = '';
  assessmentForm.isCounted = true;
  assessmentForm.repeatOfId = null;
  scaleMode.value = 'template';
  selectedTemplateId.value = defaultTemplateId();
  setCustomThresholdsFromScale(null);
  pointThresholds.value = ['', '', '', ''];
  scaleError.value = null;
  templateName.value = '';
  templateMsg.value = null;
  showAssessmentModal.value = true;
}

function openRepeatModal(original: AssessmentSummary) {
  editingAssessmentId.value = null;
  compensation.value = null;
  resetFileState();
  assessmentForm.title = `Wiederholung: ${original.title}`;
  assessmentForm.type = 'wiederholung';
  assessmentForm.date = todayIso();
  error.value = null;
  assessmentForm.maxPoints = String(original.maxPoints);
  assessmentForm.note = '';
  assessmentForm.isCounted = true;
  assessmentForm.repeatOfId = original.id;
  scaleError.value = null;
  templateName.value = '';
  templateMsg.value = null;
  editingGradedCount.value = 0;
  applyScaleToForm(original.gradingScale);
  showAssessmentModal.value = true;
}

// Kompensationsprüfung für einen abwesenden Schüler: Wo sie zählt (Test, mündliche Prüfung oder
// eigene Notenart), entscheidet die Lehrkraft über „Zählt als“.
const compensation = ref<{
  originalId: number;
  originalTitle: string;
  studentUid: string;
  displayName: string;
  note: string;
} | null>(null);

function openCompensationModal(original: AssessmentSummary, row: AssessmentRosterRow) {
  editingAssessmentId.value = null;
  resetFileState();
  compensation.value = {
    originalId: original.id,
    originalTitle: original.title,
    studentUid: row.studentUid,
    displayName: row.displayName,
    note: row.note ?? '',
  };
  assessmentForm.title = `Kompensation: ${original.title} (${row.displayName})`;
  // Vorschlag: mündliche Prüfung, sonst die Art der Originalarbeit – jeweils nur, wenn im Unterricht aktiv.
  if (hasMuendlichePruefungen.value) assessmentForm.type = 'muendlich';
  else if (activeTypes.value.includes(original.type) && original.type !== 'wiederholung') assessmentForm.type = original.type;
  else assessmentForm.type = activeTypes.value.find((t) => t !== 'wiederholung') ?? original.type;
  assessmentForm.date = todayIso();
  error.value = null;
  assessmentForm.maxPoints = '10';
  assessmentForm.note = '';
  assessmentForm.isCounted = true;
  assessmentForm.repeatOfId = null;
  scaleMode.value = 'template';
  selectedTemplateId.value = defaultTemplateId();
  setCustomThresholdsFromScale(null);
  pointThresholds.value = ['', '', '', ''];
  scaleError.value = null;
  templateName.value = '';
  templateMsg.value = null;
  editingGradedCount.value = 0;
  showAssessmentModal.value = true;
}

function openEditModal(assessment: AssessmentSummary) {
  editingAssessmentId.value = assessment.id;
  compensation.value = null;
  resetFileState(assessment.files ?? []);
  assessmentForm.title = assessment.title;
  assessmentForm.type = assessment.type;
  assessmentForm.date = assessment.date;
  error.value = null;
  assessmentForm.maxPoints = String(assessment.maxPoints);
  assessmentForm.note = assessment.note ?? '';
  assessmentForm.isCounted = assessment.isCounted;
  assessmentForm.repeatOfId = assessment.repeatOfId ?? null;
  scaleError.value = null;
  templateName.value = '';
  templateMsg.value = null;
  editingGradedCount.value = assessment.gradedCount;
  applyScaleToForm(assessment.gradingScale);
  showAssessmentModal.value = true;
}

function setCustomThresholdsFromScale(scale: GradeScaleThreshold[] | null) {
  const byGrade = new Map<number, number>();
  for (const entry of scale ?? []) byGrade.set(entry.grade, entry.minPercent);
  const values = [byGrade.get(1) ?? 88, byGrade.get(2) ?? 75, byGrade.get(3) ?? 60, byGrade.get(4) ?? 50];
  values.forEach((value, i) => {
    percentThresholds.value[i] = Math.round(value * 10) / 10;
  });
}

function setPointThresholdsFromScale(scale: GradeScaleThreshold[]) {
  const maxPoints = Number(assessmentForm.maxPoints);
  for (const entry of scale) {
    if (entry.grade < 1 || entry.grade > 4) continue;
    pointThresholds.value[entry.grade - 1] =
      entry.minPoints ?? (maxPoints > 0 ? percentToPoints(entry.minPercent, maxPoints) : '');
  }
}

/** Beim Wechsel der Eingabeart die bisherigen Grenzen umgerechnet übernehmen. */
function switchScaleMode(mode: ScaleMode) {
  const previous = scaleMode.value;
  if (mode === previous) return;
  scaleError.value = null;
  const maxPoints = Number(assessmentForm.maxPoints);

  if (previous === 'template' && activeTemplate.value) {
    if (mode === 'percent') setCustomThresholdsFromScale(activeTemplate.value.scale);
    if (mode === 'points') setPointThresholdsFromScale(activeTemplate.value.scale);
  } else if (maxPoints > 0) {
    for (let i = 0; i < 4; i++) {
      if (mode === 'points') {
        const percent = parseThreshold(percentThresholds.value[i]);
        if (percent !== null) pointThresholds.value[i] = percentToPoints(percent, maxPoints);
      } else if (mode === 'percent') {
        const points = parseThreshold(pointThresholds.value[i]);
        if (points !== null) percentThresholds.value[i] = pointsToPercent(points, maxPoints);
      }
    }
  }
  scaleMode.value = mode;
}

/** Liest die eingegebenen Grenzen; setzt scaleError und liefert null bei Fehlern. */
function readCustomScale(): GradeScaleThreshold[] | null {
  if (scaleMode.value === 'points') {
    const maxPoints = Number(assessmentForm.maxPoints);
    if (!Number.isFinite(maxPoints) || maxPoints <= 0) {
      scaleError.value = 'Bitte zuerst gültige Maximalpunkte angeben.';
      return null;
    }
    const points = pointThresholds.value.map(parseThreshold);
    scaleError.value = validatePointThresholds(points, maxPoints);
    if (scaleError.value) return null;
    return points.map((value, i) => ({
      grade: i + 1,
      minPercent: ((value ?? 0) / maxPoints) * 100,
      minPoints: value ?? 0,
    }));
  }

  const thresholds = percentThresholds.value.map((raw, i) => ({ grade: i + 1, minPercent: parseThreshold(raw) }));
  scaleError.value = validateScaleThresholds(thresholds);
  return scaleError.value ? null : (thresholds as GradeScaleThreshold[]);
}

async function saveTemplate() {
  templateMsg.value = null;
  const name = templateName.value.trim();
  if (!name) {
    scaleError.value = 'Bitte einen Namen für die Vorlage angeben.';
    return;
  }
  const gradingScale = readCustomScale();
  if (!gradingScale) return;
  const sameName = templates.value.find((t) => t.isOwn && t.name.toLowerCase() === name.toLowerCase());
  if (sameName && !confirm(`Die Vorlage „${sameName.name}“ gibt es schon. Überschreiben?`)) return;

  savingTemplate.value = true;
  try {
    const res = await api.saveGradingScale({
      name,
      gradingScale,
      maxPoints: scaleMode.value === 'points' ? Number(assessmentForm.maxPoints) : null,
    });
    setOwnTemplates(res.gradingScaleTemplates);
    selectedTemplateId.value = res.template.id;
    scaleMode.value = 'template';
    templateName.value = '';
    templateMsg.value = `Vorlage „${res.template.name}“ gespeichert.`;
  } catch (e) {
    scaleError.value = e instanceof Error ? e.message : 'Vorlage konnte nicht gespeichert werden.';
  } finally {
    savingTemplate.value = false;
  }
}

/** Antwort enthält eigene + mitgelieferte Vorlagen; die der Leitung (Teamteaching) bleiben erhalten. */
function setOwnTemplates(list: GradingScaleTemplate[]) {
  templates.value = [...list, ...ownerTemplates.value.filter((t) => !list.some((l) => l.id === t.id))];
}

async function deleteTemplate() {
  const template = activeTemplate.value;
  if (!template?.isOwn || !confirm(`Vorlage „${template.name}“ löschen? Bestehende Arbeiten bleiben unverändert.`)) {
    return;
  }
  templateMsg.value = null;
  savingTemplate.value = true;
  try {
    const res = await api.deleteGradingScale(template.id);
    // Grenzen der gelöschten Vorlage als eigene Eingabe behalten.
    const points = isPointScale(template.scale);
    switchScaleMode(points ? 'points' : 'percent');
    setOwnTemplates(res.gradingScaleTemplates);
    selectedTemplateId.value = defaultTemplateId();
    templateMsg.value = `Vorlage „${template.name}“ gelöscht.`;
  } catch (e) {
    scaleError.value = e instanceof Error ? e.message : 'Vorlage konnte nicht gelöscht werden.';
  } finally {
    savingTemplate.value = false;
  }
}

function defaultTemplateId(): string {
  return templates.value.find((t) => t.isDefault)?.id ?? 'austrian-standard';
}

async function saveAssessment() {
  if (!assessmentForm.title.trim()) {
    scaleError.value = 'Bitte einen Titel angeben.';
    return;
  }
  const maxPoints = Number(assessmentForm.maxPoints);
  if (!Number.isFinite(maxPoints) || maxPoints <= 0 || maxPoints > 1000) {
    scaleError.value = 'Maximalpunkte müssen zwischen 0,1 und 1000 liegen.';
    return;
  }
  if (!/^\d{4}-\d{2}-\d{2}$/.test(assessmentForm.date)) {
    scaleError.value = 'Bitte ein gültiges Datum angeben.';
    return;
  }

  let gradingScale: GradeScaleThreshold[] | undefined;
  let gradingScaleTemplate: string | undefined;
  if (scaleMode.value === 'template') {
    gradingScaleTemplate = selectedTemplateId.value;
  } else {
    const customScale = readCustomScale();
    if (!customScale) return;
    gradingScale = customScale;
  }

  savingAssessment.value = true;
  error.value = null;
  scaleError.value = null;
  try {
    const payload = {
      title: assessmentForm.title.trim(),
      type: assessmentForm.type,
      date: assessmentForm.date,
      maxPoints,
      gradingScaleTemplate,
      gradingScale,
      note: assessmentForm.note.trim(),
      isCounted: assessmentForm.isCounted,
      repeatOfId: assessmentForm.repeatOfId,
    };
    if (editingAssessmentId.value) {
      await api.updateAssessment(editingAssessmentId.value, payload);
      successMsg.value = `Arbeit „${payload.title}“ aktualisiert.`;
      const uploadErrors = await uploadPendingFiles(editingAssessmentId.value);
      if (uploadErrors.length > 0) error.value = `Nicht hochgeladen: ${uploadErrors.join(' · ')}`;
    } else {
      const { assessment: created } = await api.createAssessment(props.course.id, payload);
      successMsg.value = `Arbeit „${payload.title}“ angelegt.`;
      const uploadErrors = await uploadPendingFiles(created.id);
      if (uploadErrors.length > 0) error.value = `Nicht hochgeladen: ${uploadErrors.join(' · ')}`;
      const comp = compensation.value;
      if (comp) {
        // Bei der Originalarbeit bleibt der Schüler abwesend, der Fall gilt aber als erledigt.
        try {
          await api.gradeAssessment(comp.originalId, {
            studentUid: comp.studentUid,
            points: null,
            isAbsent: true,
            isMadeUp: true,
            note: comp.note,
          });
        } catch {
          successMsg.value += ` Bei „${comp.originalTitle}“ bitte „Nacharbeit / Ersatz“ für ${comp.displayName} selbst anhaken.`;
        }
        compensation.value = null;
        showAssessmentModal.value = false;
        await load();
        // Gleich die neue Arbeit öffnen, damit die Note eingetragen werden kann.
        openRosterById(created.id);
        return;
      }
    }
    showAssessmentModal.value = false;
    await load();
    if (activeAssessment.value && editingAssessmentId.value === activeAssessment.value.id) {
      rosterRef.value?.reload();
    }
  } catch (e) {
    // Der Dialog bleibt offen, daher dort anzeigen (nicht verdeckt dahinter).
    scaleError.value = e instanceof Error ? e.message : 'Arbeit konnte nicht gespeichert werden.';
  } finally {
    savingAssessment.value = false;
  }
}

async function deleteAssessment(assessment: AssessmentSummary) {
  if (!confirm(`Arbeit „${assessment.title}“ inkl. aller Bewertungen und Rücklauf-Einträge wirklich löschen?`)) {
    return;
  }
  error.value = null;
  try {
    await api.deleteAssessment(assessment.id);
    if (activeAssessment.value?.id === assessment.id) {
      closeRoster();
    }
    await load();
    successMsg.value = `Arbeit „${assessment.title}“ gelöscht.`;
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Löschen fehlgeschlagen.';
  }
}

function todayIso(): string {
  const now = new Date();
  const y = now.getFullYear();
  const m = String(now.getMonth() + 1).padStart(2, '0');
  const d = String(now.getDate()).padStart(2, '0');
  return `${y}-${m}-${d}`;
}

const hasTests = computed(() => props.course.gradeTypes.includes('tests'));
const hasSchularbeiten = computed(() => props.course.gradeTypes.includes('schularbeiten'));
const hasMuendlichePruefungen = computed(() => props.course.gradeTypes.includes('muendliche_pruefungen'));
/** Arten, die der Reiter „Arbeiten“ in diesem Unterricht enthält (inkl. eigener Notenarten). */
const moduleTypesLabel = computed(() => {
  const parts: string[] = [];
  if (hasSchularbeiten.value) parts.push('Schularbeiten');
  if (hasTests.value) parts.push('Tests');
  if (hasMuendlichePruefungen.value) parts.push('Mündliche Prüfungen');
  for (const customType of props.course.customGradeTypes) parts.push(customType.label);
  return parts.join(' · ');
});
/** Nur angehakte Notenarten + zugewiesene eigene Notenarten; die Art einer bestehenden Arbeit bleibt wählbar. */
/** Im Unterricht aktive (zählende) Arten. */
const activeTypes = computed(() => {
  const types: Array<AssessmentType | string> = [];
  if (hasSchularbeiten.value) types.push('schularbeit');
  if (hasTests.value) types.push('test');
  if (hasSchularbeiten.value || hasTests.value) types.push('wiederholung');
  if (hasMuendlichePruefungen.value) types.push('muendlich');
  for (const customType of props.course.customGradeTypes) types.push(customType.typeKey);
  return types;
});
const selectedTypeInactive = computed(() => !activeTypes.value.includes(assessmentForm.type));
const typeOptions = computed(() => {
  const types: Array<AssessmentType | string> = [];
  if (hasSchularbeiten.value) types.push('schularbeit');
  if (hasTests.value) types.push('test');
  if (hasSchularbeiten.value || hasTests.value) types.push('wiederholung');
  if (hasMuendlichePruefungen.value) types.push('muendlich');
  for (const customType of props.course.customGradeTypes) types.push(customType.typeKey);
  return types.includes(assessmentForm.type) ? types : [...types, assessmentForm.type];
});
// Wiederholt werden nur Schularbeiten und Tests – nie eine Wiederholung und nie ein zweites Mal.
const repeatOriginalOptions = computed(() =>
  assessments.value.filter(
    (a) =>
      a.id !== editingAssessmentId.value &&
      a.repeatOfId === null &&
      (a.type === 'schularbeit' || a.type === 'test') &&
      (a.repeatAssessmentId === null || a.repeatAssessmentId === editingAssessmentId.value),
  ),
);
// Eine Arbeit, die bereits wiederholt wurde, kann nicht selbst als Wiederholung verknüpft werden.
const editingHasRepeat = computed(() =>
  editingAssessmentId.value !== null &&
  assessments.value.some((a) => a.id === editingAssessmentId.value && a.repeatAssessmentId !== null),
);
const customTypeLabelByKey = computed(() => {
  const map: Record<string, string> = {};
  for (const customType of props.course.customGradeTypes) map[customType.typeKey] = customType.label;
  return map;
});

const activeTemplate = computed(
  () => templates.value.find((t) => t.id === selectedTemplateId.value) ?? null,
);
const ownTemplates = computed(() => templates.value.filter((t) => t.isOwn));
// isOwn: false = Vorlage der Leitung, ohne isOwn = mitgeliefert
const ownerTemplates = computed(() => templates.value.filter((t) => t.isOwn === false));
const builtinTemplates = computed(() => templates.value.filter((t) => t.isOwn === undefined));

const activeTemplateSummary = computed(() => {
  const template = activeTemplate.value;
  if (!template) return '';
  const points = isPointScale(template.scale);
  return [...template.scale]
    .filter((entry) => entry.grade <= 4)
    .sort((a, b) => a.grade - b.grade)
    .map((entry) =>
      points
        ? `Note ${entry.grade} ab ${formatNumber(entry.minPoints ?? 0, 2)} Pkt.`
        : `Note ${entry.grade} ab ${formatNumber(entry.minPercent, 1)} %`,
    )
    .join(' · ');
});

/** Punkte-Vorlagen gelten unverändert, auch wenn die Arbeit andere Maximalpunkte hat. */
const templateMaxPointsHint = computed(() => {
  const templateMax = activeTemplate.value?.maxPoints;
  if (!templateMax || Number(assessmentForm.maxPoints) === templateMax) return '';
  return `Diese Vorlage wurde für ${formatNumber(templateMax, 2)} Maximalpunkte angelegt. Die Punktegrenzen gelten unverändert.`;
});
</script>

<template>
  <div>
    <div v-if="error" class="sm-alert sm-alert-error">{{ error }}</div>
    <div v-if="successMsg" class="sm-alert sm-alert-success">{{ successMsg }}</div>


    <!-- Roster view -->
    <AssessmentRoster
      v-if="activeAssessment"
      ref="rosterRef"
      :assessment="activeAssessment"
      @close="closeRoster"
      @edit="openEditModal"
      @delete="deleteAssessment"
      @create-repeat="openRepeatModal"
      @create-compensation="openCompensationModal"
      @open-assessment="openRosterById"
      @refresh="load"
    />

    <!-- Assessment list -->
    <template v-else>
      <div v-if="detectedAssessments.length > 0" class="sm-card">
        <h4 style="margin: 0 0 8px; font-size: 14px">Aus WebUntis erkannte Termine</h4>
        <div style="display: flex; flex-direction: column; gap: 6px">
          <div
            v-for="(ev, idx) in detectedAssessments"
            :key="idx"
            class="sm-row-between"
            style="gap: 8px; flex-wrap: wrap; font-size: 13px"
          >
            <div>
              <strong>{{ formatDateDe(ev.date) }}</strong>
              <span v-if="ev.startTime" class="sm-muted"> · {{ ev.startTime }}</span>
              <span> — {{ ev.summary }}</span>
              <span v-if="ev.location" class="sm-muted"> ({{ ev.location }})</span>
            </div>
            <button type="button" class="sm-btn sm-btn-sm" @click="openCreateFromTimetable(ev)">
              Übernehmen
            </button>
          </div>
        </div>
      </div>

      <div class="sm-card">
        <div class="sm-row-between">
          <div>
            <h3 style="margin: 0 0 4px; font-size: 17px">Arbeiten</h3>
            <p v-if="moduleTypesLabel" class="sm-muted" style="margin: 0 0 2px; font-size: 13px">{{ moduleTypesLabel }}</p>
            <p class="sm-muted" style="margin: 0; font-size: 13px">
              Punkte eintragen → Note wird automatisch per Notenschlüssel berechnet. Rücklauf: unterschriebene
              Arbeiten bis zur Frist zurückverfolgen.
            </p>
          </div>
          <div class="sm-flex-gap">
            <button type="button" class="sm-btn sm-btn-primary sm-btn-sm" @click="openCreateModal">
              + Neue Arbeit
            </button>
          </div>
        </div>
      </div>

      <div v-if="loading" class="sm-card sm-muted">Lade Arbeiten …</div>
      <div v-else-if="assessments.length === 0" class="sm-card sm-muted">
        Noch keine Arbeiten in {{ course.groupDisplayName }} · {{ course.subject }}.
      </div>

      <div v-for="assessment in assessments" :key="assessment.id" class="sm-card">
        <div class="sm-row-between">
          <div>
            <h3 style="margin: 0 0 4px; font-size: 16px">
              {{ assessment.title }}
              <span class="sm-badge" :class="assessmentBadgeClass(assessment.type)" style="margin-left: 6px">
                {{ assessment.typeLabel ?? assessmentTypeLabel(assessment.type) }}
              </span>
              <span v-if="!assessment.isCounted" class="sm-badge sm-badge-late" style="margin-left: 6px">
                Nicht gewichtet
              </span>
              <span v-if="assessment.absentCount > 0" class="sm-badge sm-badge-late" style="margin-left: 6px">
                {{ assessment.type === 'schularbeit' ? `${assessment.absentCount} Nachschreiben offen` : `${assessment.absentCount} abwesend` }}
              </span>
            </h3>
            <div class="sm-muted" style="font-size: 13px">
              {{ formatDateDe(assessment.date) }} · Max. {{ formatNumber(assessment.maxPoints, 2) }} Pkt.
              · Bewertet: <strong>{{ assessment.gradedCount }}/{{ assessment.totalStudents }}</strong>
              <span v-if="assessment.averagePoints !== null"> · Ø Punkte: <strong>{{ formatNumber(assessment.averagePoints, 1) }}</strong></span>
              <span v-if="assessment.averageGrade !== null"> · Ø Note: <strong>{{ formatNumber(assessment.averageGrade, 2) }}</strong></span>
              · Rücklauf: <strong>{{ assessment.signedCount }}/{{ assessment.totalStudents }}</strong>
              <span v-if="assessment.overdueCount > 0" style="color: #8a4600"> · {{ assessment.overdueCount }} überfällig</span>
            </div>
            <div v-if="assessment.note" class="sm-muted" style="margin-top: 4px; font-size: 12px">
              {{ assessment.note }}
            </div>
            <AssessmentFileLinks :files="assessment.files ?? []" />
            <div v-if="assessment.repeatOfTitle" class="sm-muted" style="margin-top: 4px; font-size: 12px">
              Wiederholung von <strong>„{{ assessment.repeatOfTitle }}“</strong> – es zählt jeweils die bessere Note.
            </div>
            <div v-else-if="assessment.repeatAssessmentId" class="sm-muted" style="margin-top: 4px; font-size: 12px">
              Wiederholt durch
              <button
                type="button"
                class="sm-btn sm-btn-sm"
                style="padding: 1px 8px; margin: 0 4px"
                @click="openRosterById(assessment.repeatAssessmentId)"
              >
                {{ assessment.repeatAssessmentTitle }}
              </button>
              (bessere Note zählt).
            </div>
            <div
              v-if="assessment.needsRepeat && !assessment.repeatAssessmentId"
              class="sm-alert sm-alert-error"
              style="margin-top: 8px; margin-bottom: 0; padding: 6px 10px; font-size: 13px; display: flex; align-items: center; justify-content: space-between; gap: 8px; flex-wrap: wrap"
            >
              <span>
                <strong>Wiederholung erforderlich:</strong>
                {{ assessment.negativeCount }} von {{ assessment.gradedGradeCount }} negativ
                ({{ Math.round((assessment.negativeCount / assessment.gradedGradeCount) * 100) }} % – mehr als die Hälfte Note 5).
              </span>
              <button type="button" class="sm-btn sm-btn-sm" @click="openRepeatModal(assessment)">
                Wiederholung anlegen
              </button>
            </div>
          </div>
          <div class="sm-flex-gap">
            <button class="sm-btn sm-btn-primary sm-btn-sm" @click="openRoster(assessment)">
              Bewerten &amp; Rücklauf
            </button>
            <button class="sm-btn sm-btn-sm" @click="openEditModal(assessment)">Bearbeiten</button>
            <button class="sm-btn sm-btn-danger sm-btn-sm" @click="deleteAssessment(assessment)">Löschen</button>
          </div>
        </div>
      </div>
    </template>

    <!-- Create / Edit Assessment Modal -->
    <div v-if="showAssessmentModal" class="sm-modal-backdrop" @click.self="showAssessmentModal = false">
      <div class="sm-modal" style="max-width: 620px">
        <h2>{{ editingAssessmentId ? 'Arbeit bearbeiten' : 'Neue Arbeit anlegen' }}</h2>
        <div v-if="error" class="sm-alert sm-alert-error">{{ error }}</div>
        <form @submit.prevent="saveAssessment">
          <div v-if="scaleError" class="sm-alert sm-alert-error" style="margin-bottom: 12px; padding: 8px 10px; font-size: 13px">
            {{ scaleError }}
          </div>

          <div class="sm-field">
            <label>Titel</label>
            <input
              v-model="assessmentForm.title"
              type="text"
              class="sm-input"
              placeholder="z. B. Schularbeit Kapitel 5 – Lineare Funktionen"
              required
            />
          </div>

          <div v-if="compensation" class="sm-alert" style="margin-bottom: 12px; padding: 8px 10px; font-size: 13px">
            Kompensation für <strong>{{ compensation.displayName }}</strong> (abwesend bei „{{ compensation.originalTitle }}“).
            Unter „Zählt als“ wählen, wo die Note zählt – als Test, als mündliche Prüfung oder als eigene Notenart.
            Bei der Originalarbeit bleibt der Schüler abwesend, der Fall wird dort als erledigt markiert.
          </div>

          <div class="sm-flex-gap">
            <div class="sm-field" style="flex: 1">
              <label>{{ compensation ? 'Zählt als' : 'Art der Arbeit' }}</label>
              <select v-model="assessmentForm.type" class="sm-select">
                <option v-for="type in typeOptions" :key="type" :value="type">
                  {{ customTypeLabelByKey[type] ?? assessmentTypeLabel(type) }}
                </option>
              </select>
              <div v-if="selectedTypeInactive" style="color: #8a4600; font-size: 12px; margin-top: 4px">
                Diese Art ist im Unterricht nicht aktiv – die Note zählt derzeit nicht.
              </div>
            </div>
            <div class="sm-field" style="flex: 1">
              <label>Datum</label>
              <input v-model="assessmentForm.date" type="date" class="sm-input" required />
            </div>
            <div class="sm-field" style="width: 130px">
              <label>Maximalpunkte</label>
              <input v-model="assessmentForm.maxPoints" type="number" min="0.1" max="1000" step="any" class="sm-input" required />
            </div>
          </div>

          <div
            v-if="!editingHasRepeat && (assessmentForm.type === 'wiederholung' || assessmentForm.repeatOfId !== null)"
            class="sm-field"
          >
            <label>Wiederholung von (es zählt jeweils die bessere Note)</label>
            <select v-model="assessmentForm.repeatOfId" class="sm-select">
              <option :value="null">– Keine Verknüpfung –</option>
              <option v-for="orig in repeatOriginalOptions" :key="orig.id" :value="orig.id">
                {{ orig.title }} ({{ formatDateDe(orig.date) }})
              </option>
            </select>
          </div>

          <div class="sm-field">
            <label>Notenschlüssel</label>
            <div class="sm-flex-gap" style="margin-bottom: 8px; flex-wrap: wrap">
              <button
                v-for="mode in SCALE_MODES"
                :key="mode.id"
                type="button"
                class="sm-tab"
                :class="{ active: scaleMode === mode.id }"
                @click="switchScaleMode(mode.id)"
              >
                {{ mode.label }}
              </button>
            </div>
            <div v-if="templateMsg" class="sm-alert sm-alert-success" style="margin-bottom: 8px; padding: 8px 10px; font-size: 13px">
              {{ templateMsg }}
            </div>

            <template v-if="scaleMode === 'template'">
              <div class="sm-flex-gap">
                <select v-model="selectedTemplateId" class="sm-select" style="flex: 1; min-width: 0" aria-label="Vorlage für den Notenschlüssel">
                  <optgroup v-if="ownTemplates.length > 0" label="Eigene Vorlagen">
                    <option v-for="t in ownTemplates" :key="t.id" :value="t.id">{{ t.name }}</option>
                  </optgroup>
                  <optgroup v-if="ownerTemplates.length > 0" label="Vorlagen der Leitung">
                    <option v-for="t in ownerTemplates" :key="t.id" :value="t.id">{{ t.name }}</option>
                  </optgroup>
                  <optgroup label="Mitgelieferte Vorlagen">
                    <option v-for="t in builtinTemplates" :key="t.id" :value="t.id">
                      {{ t.name }}{{ t.isDefault ? ' (Standard)' : '' }}
                    </option>
                  </optgroup>
                </select>
                <button
                  v-if="activeTemplate?.isOwn"
                  type="button"
                  class="sm-btn sm-btn-danger sm-btn-sm"
                  :disabled="savingTemplate"
                  @click="deleteTemplate"
                >
                  Vorlage löschen
                </button>
              </div>
              <p v-if="activeTemplate" class="sm-muted" style="margin: 6px 0 0; font-size: 12px">
                {{ activeTemplateSummary }}
                <template v-if="activeTemplate.description"><br />{{ activeTemplate.description }}</template>
              </p>
              <p v-if="templateMaxPointsHint" style="margin: 6px 0 0; font-size: 12px; color: #8a4600">
                {{ templateMaxPointsHint }}
              </p>
            </template>

            <template v-else>
              <div v-if="scaleMode === 'percent'" class="sm-flex-gap" style="flex-wrap: wrap">
                <div v-for="(_, i) in percentThresholds" :key="i" class="sm-field" style="width: 120px">
                  <label :for="`sm-scale-percent-${i + 1}`">Note {{ i + 1 }} ab (%)</label>
                  <input :id="`sm-scale-percent-${i + 1}`" v-model="percentThresholds[i]" type="number" min="0.1" max="100" step="0.1" class="sm-input" />
                </div>
              </div>
              <div v-else class="sm-flex-gap" style="flex-wrap: wrap">
                <div v-for="(_, i) in pointThresholds" :key="i" class="sm-field" style="width: 120px">
                  <label :for="`sm-scale-points-${i + 1}`">Note {{ i + 1 }} ab (Pkt.)</label>
                  <input :id="`sm-scale-points-${i + 1}`" v-model="pointThresholds[i]" type="number" min="0.01" step="any" class="sm-input" />
                </div>
              </div>
              <p class="sm-muted" style="margin: 0 0 8px; font-size: 12px">
                Die Grenzen müssen streng absteigend sein. Unterhalb der Note-4-Grenze gilt automatisch Note 5.
              </p>
              <div class="sm-flex-gap">
                <input
                  v-model="templateName"
                  type="text"
                  class="sm-input"
                  style="flex: 1; min-width: 0"
                  maxlength="100"
                  placeholder="Name der Vorlage, z. B. Schularbeit 48 Punkte"
                  aria-label="Name der Vorlage"
                  @keydown.enter.prevent="saveTemplate"
                />
                <button type="button" class="sm-btn sm-btn-sm" :disabled="savingTemplate" @click="saveTemplate">
                  Als Vorlage speichern
                </button>
              </div>
            </template>
            <p v-if="editingAssessmentId && editingGradedCount > 0" style="margin: 8px 0 0; font-size: 12px; color: #8a4600">
              Wenn du Notenschlüssel oder Maximalpunkte änderst, werden bereits eingetragene
              Bewertungen ({{ editingGradedCount }}) neu berechnet. Schüler mit geänderter Note werden benachrichtigt.
            </p>
          </div>

          <div class="sm-field">
            <label style="display: flex; align-items: center; gap: 8px; cursor: pointer">
              <input v-model="assessmentForm.isCounted" type="checkbox" />
              <span>Zählt für die Notenvorschlag-Berechnung (Gewichtung im Tab „Noten &amp; Frühwarnung“)</span>
            </label>
          </div>

          <div class="sm-field">
            <label>Notiz (nur für Lehrkräfte sichtbar)</label>
            <textarea v-model="assessmentForm.note" class="sm-textarea" rows="2" placeholder="z. B. Themen, Wiederholung, Hinweise …"></textarea>
          </div>

          <div class="sm-field">
            <label>Dateien – Angabe, Lösung … (nur für Lehrkräfte sichtbar)</label>
            <AssessmentFileLinks :files="existingFiles" removable @remove="removeExistingFile" />
            <ul v-if="pendingFiles.length > 0" class="sm-muted" style="margin: 6px 0; padding-left: 18px; font-size: 13px">
              <li v-for="(item, idx) in pendingFiles" :key="idx">
                <strong v-if="item.label">{{ item.label }}:</strong> {{ item.file.name }}
                <button
                  type="button"
                  class="sm-file-chip-remove"
                  :aria-label="`${item.file.name} nicht hochladen`"
                  @click="pendingFiles.splice(idx, 1)"
                >
                  ×
                </button>
              </li>
            </ul>
            <div class="sm-flex-gap" style="flex-wrap: wrap; align-items: center">
              <input
                v-model="fileLabel"
                class="sm-input"
                style="width: 150px"
                list="sm-assessment-file-labels"
                maxlength="64"
                placeholder="Bezeichnung"
                aria-label="Bezeichnung der Datei"
              />
              <datalist id="sm-assessment-file-labels">
                <option v-for="suggestion in FILE_LABEL_SUGGESTIONS" :key="suggestion" :value="suggestion" />
              </datalist>
              <input
                type="file"
                multiple
                accept=".pdf,.docx,.odt,.txt,.png,.jpg,.jpeg,.webp,.gif"
                aria-label="Dateien auswählen"
                @change="onFilesPicked"
              />
            </div>
            <div class="sm-muted" style="font-size: 12px; margin-top: 4px">
              Erst Bezeichnung wählen (z. B. „Angabe A“), dann Datei(en) auswählen. Hochgeladen wird beim Speichern –
              abgelegt in deinem Nextcloud-Ordner unter SchoolManager/…/Arbeiten/. Schüler sehen die Dateien nie.
            </div>
          </div>

          <div class="sm-flex-gap" style="justify-content: flex-end; margin-top: 16px">
            <button type="button" class="sm-btn" @click="showAssessmentModal = false">Abbrechen</button>
            <button type="submit" class="sm-btn sm-btn-primary" :disabled="savingAssessment">
              {{ savingAssessment ? 'Speichern …' : editingAssessmentId ? 'Änderungen speichern' : 'Arbeit anlegen' }}
            </button>
          </div>
        </form>
      </div>
    </div>
  </div>
</template>
