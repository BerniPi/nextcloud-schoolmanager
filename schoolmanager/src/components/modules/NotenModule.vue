<script setup lang="ts">
import { computed, inject, reactive, ref, watch } from 'vue';
import { api } from '../../api/client';
import { parseThreshold } from '../../utils/assessment-grade';
import { formatDateDe, formatNumber, gradeLabel } from '../../utils/grades';
import { createSaveQueue, hasBadInput } from '../../utils/save-queue';
import { STUDENT_INFO_KEY } from '../../utils/student-info-context';
import SaveStatus from './SaveStatus.vue';
import CourseImportModal from '../modals/CourseImportModal.vue';
import type { Course, CourseStudentEvaluation, CourseWeights, CustomGradeType, EarlyWarningRow, EvaluationHomework, GradeAuditEntry, GradeEvaluation, GradeMethod, GradeSnapshot, GradeSnapshotEntryRow, GradeType, ImportExecuteResult, StudentVisiblePart } from '../../types';

interface FinalGradeDraft {
  manualGrade: string;
  note: string;
}

const props = defineProps<{
  course: Course;
}>();

const emit = defineEmits<{
  courseUpdated: [course: Course];
}>();

const openStudentInfo = inject(STUDENT_INFO_KEY, null);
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

const loading = ref(false);
const error = ref<string | null>(null);
const successMsg = ref<string | null>(null);
const evaluation = ref<GradeEvaluation | null>(null);
const gradeLabels = ref<Record<number, string>>({});
const auditEntries = ref<GradeAuditEntry[]>([]);
const loadingAudit = ref(false);
const auditLoaded = ref(false);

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

// type="number" liefert nach einer Eingabe Zahlen, leer ''.
const weightsDraft = reactive<Record<SystemWeightKey, string | number>>({
  weightSchularbeiten: '40',
  weightTests: '20',
  weightMuendlichePruefungen: '10',
  weightParticipation: '25',
  weightObservations: '10',
  weightHomework: '5',
});
/** Gewichtung je eigener Notenart (typeKey => Eingabe). */
const customWeightsDraft = reactive<Record<string, string | number>>({});

/** Berechnung des Notenvorschlags (je Kurs). */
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
// Eingeklappt; der Zustand bleibt beim Neuladen nach dem Speichern erhalten.
const warningsOpen = ref(false);
const weightsOpen = ref(false);
const queue = createSaveQueue();

/** System-Gewichtungen (ohne die dynamischen eigenen Notenarten). */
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
const weightFields = computed(() => WEIGHT_FIELDS.filter((f) => hasType(f.type)));

/** Nur die für den Kurs angehakten Notenarten anzeigen. */
function hasType(type: GradeType): boolean {
  return props.course.gradeTypes.includes(type);
}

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
    syncWeightsDraft(res.evaluation);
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

/** Speichert eine Kurs-Einstellung und erneuert nur die Auswertung (Eingaben und Fokus bleiben). */
function saveCourseSetting(key: string, unchanged: () => boolean, payload: Parameters<typeof api.updateCourseWeights>[1]) {
  const courseId = props.course.id;
  return queue.enqueue(key, async () => {
    if (props.course.id === courseId && unchanged()) return;
    await api.updateCourseWeights(courseId, payload);
    const res = await api.getGradeEvaluation(courseId);
    if (props.course.id === courseId) evaluation.value = res.evaluation;
  });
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
    // Nur die Auswertung erneuern: Eingaben und Fokus bleiben erhalten.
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
    // Nur die Auswertung erneuern: Eingaben und Fokus bleiben erhalten.
    const res = await api.getGradeEvaluation(courseId);
    if (props.course.id === courseId) evaluation.value = res.evaluation;
  });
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

function openWarningModal(student: CourseStudentEvaluation) {
  error.value = null;
  warningModal.show = true;
  warningModal.studentUid = student.studentUid;
  warningModal.studentName = student.displayName;
  warningModal.reason = student.earlyWarningSuggestion.reasons.join('; ');
  warningModal.dueDate = defaultDueDate();
  warningModal.semester = evaluation.value?.suggestedSemester ?? 1;
}

/** Datum in Ortszeit (toISOString() liefert UTC – zwischen 0 und 1 Uhr wäre das der Vortag). */
function localIsoDate(date: Date): string {
  const y = date.getFullYear();
  const m = String(date.getMonth() + 1).padStart(2, '0');
  const d = String(date.getDate()).padStart(2, '0');
  return `${y}-${m}-${d}`;
}

function defaultDueDate(): string {
  const base = new Date();
  base.setDate(base.getDate() + 14);
  return localIsoDate(base);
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
    ...weightFields.value.map((field) => parseThreshold(weightsDraft[field.key])),
    ...props.course.customGradeTypes.map((ct) => parseThreshold(customWeightsDraft[ct.typeKey] ?? '')),
  ];
  return values.every((v) => v !== null) ? values.reduce<number>((sum, v) => sum + (v ?? 0), 0) : null;
});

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
          <h3 style="margin: 0 0 4px; font-size: 17px">Noten &amp; Frühwarnung</h3>
          <p class="sm-muted" style="margin: 0; font-size: 13px">
            Semester {{ evaluation?.suggestedSemester ?? '…' }} (automatisch aus dem Schuljahr bestimmt) ·
            Erste Semesterhälfte endet am {{ formatDateDe(evaluation?.firstSemesterEnd) }}.
            Notenvorschlag: {{ methodLabel }} (unten unter „Gewichtung &amp; Berechnung“ umstellbar); es zählen nur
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
                <th>Frühwarnung</th>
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
                  <span v-else-if="!student.earlyWarningSuggestion.parentNotice" class="sm-muted">–</span>
                  <div v-if="student.earlyWarningSuggestion.parentNotice" style="margin-top: 4px">
                    <span
                      class="sm-badge sm-badge-late"
                      :title="student.earlyWarningSuggestion.parentNotice"
                    >
                      Eltern informieren ({{ student.earlyWarningSuggestion.forgottenHomeworkCount }} HÜ)
                    </span>
                  </div>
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
          Keine aktiven Frühwarnungen in diesem Unterricht. Vorschläge erscheinen bei den Schülern, deren Leistung die
          Frühwarn-Kriterien erfüllt (Schularbeit Note 5, ≥ 2 Tests Note 5, stark negative Mitarbeit,
          Notendurchschnitt ≥ 4,5). Bei ≥ 3 nicht gemachten HÜs erscheint direkt in der Tabelle ein Eltern-Info-Hinweis.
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

      <!-- Sichtbarkeit für Schüler (je Unterricht) -->
      <details class="sm-card">
        <summary style="cursor: pointer">
          <h3 style="display: inline; margin: 0; font-size: 16px">Sichtbarkeit für Schüler (Tab „Noten“)</h3>
        </summary>
        <div style="height: 10px"></div>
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
      </details>

      <!-- Gewichtung -->
      <details class="sm-card" :open="weightsOpen" @toggle="weightsOpen = ($event.target as HTMLDetailsElement).open">
        <summary style="cursor: pointer">
          <h3 style="display: inline; margin: 0; font-size: 16px">Gewichtung &amp; Berechnung</h3>
        </summary>
        <div style="height: 10px"></div>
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

    <div class="sm-card">
      <details @toggle="toggleAudit">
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
