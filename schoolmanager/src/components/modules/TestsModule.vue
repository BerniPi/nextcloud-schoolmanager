<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import { api } from '../../api/client';
import { gradeFromPoints, validateScaleThresholds } from '../../utils/assessment-grade';
import { assessmentTypeLabel, formatDateDe, formatNumber, gradeLabel } from '../../utils/grades';
import type {
  AssessmentRosterRow,
  AssessmentSummary,
  AssessmentType,
  Course,
  GradeScaleThreshold,
  GradingScaleTemplate,
} from '../../types';

interface GradeDraft {
  points: number | null;
  isAbsent: boolean;
  isMadeUp: boolean;
  note: string;
  saving: boolean;
}

const props = defineProps<{
  course: Course;
}>();

const loading = ref(false);
const loadingRoster = ref(false);
const error = ref<string | null>(null);
const successMsg = ref<string | null>(null);

const assessments = ref<AssessmentSummary[]>([]);
const templates = ref<GradingScaleTemplate[]>([]);
const gradeLabels = ref<Record<number, string>>({});

const activeAssessment = ref<AssessmentSummary | null>(null);
const roster = ref<AssessmentRosterRow[]>([]);
const gradingDrafts = reactive<Record<string, GradeDraft>>({});
const dueDrafts = reactive<Record<string, string>>({});
const bulkDueDate = ref('');

const showAssessmentModal = ref(false);
const editingAssessmentId = ref<number | null>(null);
const savingAssessment = ref(false);
const scaleError = ref<string | null>(null);
const assessmentForm = reactive({
  title: '',
  type: 'schularbeit' as AssessmentType,
  date: '',
  maxPoints: '20',
  note: '',
  isCounted: true,
});
const scaleMode = ref<'template' | 'custom'>('template');
const selectedTemplateId = ref('austrian-standard');
const customThresholds = reactive({ g1: '88', g2: '75', g3: '60', g4: '50' });

watch(
  () => props.course.id,
  () => {
    activeAssessment.value = null;
    roster.value = [];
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
    gradeLabels.value = res.gradeLabels;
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
// Roster (Bewerten + Rücklauf)
// ---------------------------------------------------------------------------

async function openRoster(assessmentId: number) {
  loadingRoster.value = true;
  error.value = null;
  try {
    const res = await api.getAssessmentRoster(assessmentId);
    activeAssessment.value = res.assessment;
    roster.value = res.roster;
    gradeLabels.value = res.gradeLabels;
    for (const row of res.roster) {
      gradingDrafts[row.studentUid] = {
        points: row.points,
        isAbsent: row.isAbsent,
        isMadeUp: row.isMadeUp,
        note: row.note ?? '',
        saving: false,
      };
      dueDrafts[row.studentUid] = row.dueDate ?? '';
    }
    bulkDueDate.value = defaultBulkDueDate(res.assessment);
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Schülerliste konnte nicht geladen werden.';
  } finally {
    loadingRoster.value = false;
  }
}

function closeRoster() {
  activeAssessment.value = null;
  roster.value = [];
}

function defaultBulkDueDate(assessment: AssessmentSummary): string {
  const base = new Date(`${assessment.date}T12:00:00`);
  if (Number.isNaN(base.getTime())) return '';
  base.setDate(base.getDate() + 7);
  const y = base.getFullYear();
  const m = String(base.getMonth() + 1).padStart(2, '0');
  const d = String(base.getDate()).padStart(2, '0');
  return `${y}-${m}-${d}`;
}

function previewGrade(row: AssessmentRosterRow): number | null {
  const draft = gradingDrafts[row.studentUid];
  if (!draft || draft.isAbsent || draft.points === null) return null;
  return gradeFromPoints(draft.points, activeAssessment.value?.maxPoints ?? 0, activeAssessment.value?.gradingScale);
}

function rowChanged(row: AssessmentRosterRow): boolean {
  const draft = gradingDrafts[row.studentUid];
  if (!draft) return false;
  return (
    draft.points !== row.points ||
    draft.isAbsent !== row.isAbsent ||
    draft.isMadeUp !== row.isMadeUp ||
    (draft.note ?? '') !== (row.note ?? '')
  );
}

async function saveGrade(row: AssessmentRosterRow) {
  const draft = gradingDrafts[row.studentUid];
  if (!draft || !activeAssessment.value) return;

  draft.saving = true;
  error.value = null;
  try {
    const res = await api.gradeAssessment(activeAssessment.value.id, {
      studentUid: row.studentUid,
      points: draft.isAbsent ? null : draft.points,
      isAbsent: draft.isAbsent,
      isMadeUp: draft.isMadeUp,
      note: draft.note,
    });
    roster.value = res.roster;
    for (const updated of res.roster) {
      gradingDrafts[updated.studentUid] = {
        points: updated.points,
        isAbsent: updated.isAbsent,
        isMadeUp: updated.isMadeUp,
        note: updated.note ?? '',
        saving: false,
      };
    }
    await load();
    successMsg.value = `Bewertung für ${row.displayName} gespeichert.`;
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Bewertung konnte nicht gespeichert werden.';
  } finally {
    draft.saving = false;
  }
}

async function saveDue(row: AssessmentRosterRow) {
  if (!activeAssessment.value) return;
  const dueDate = (dueDrafts[row.studentUid] ?? '').trim();
  if (!/^\d{4}-\d{2}-\d{2}$/.test(dueDate)) {
    error.value = 'Bitte ein gültiges Rücklauf-Fristdatum angeben.';
    return;
  }
  error.value = null;
  try {
    const res = await api.returnAssessmentPaper(activeAssessment.value.id, {
      studentUid: row.studentUid,
      dueDate,
    });
    roster.value = res.roster;
    successMsg.value = `Rücklauf-Frist für ${row.displayName} gesetzt (${formatDateDe(dueDate)}).`;
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Rücklauf-Frist konnte nicht gesetzt werden.';
  }
}

async function signReturn(row: AssessmentRosterRow) {
  if (!activeAssessment.value) return;
  error.value = null;
  try {
    const res = await api.signAssessmentReturn(activeAssessment.value.id, { studentUid: row.studentUid });
    roster.value = res.roster;
    successMsg.value = `${row.displayName}: Arbeit als unterschrieben zurückverfolgt.`;
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Rücklauf konnte nicht bestätigt werden.';
  }
}

async function returnAllPapers() {
  if (!activeAssessment.value) return;
  error.value = null;
  try {
    const res = await api.returnAllAssessmentPapers(activeAssessment.value.id, bulkDueDate.value || undefined);
    roster.value = res.roster;
    if (res.createdCount > 0) {
      successMsg.value = `Rücklauf für ${res.createdCount} Schüler angelegt (Frist: ${formatDateDe(bulkDueDate.value) || 'Standard'}).`;
    } else {
      successMsg.value = 'Für alle Schüler existieren bereits Rücklauf-Einträge.';
    }
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Rücklauf konnte nicht angelegt werden.';
  }
}

// ---------------------------------------------------------------------------
// Anlegen / Bearbeiten
// ---------------------------------------------------------------------------

function openCreateModal() {
  editingAssessmentId.value = null;
  assessmentForm.title = '';
  assessmentForm.type = 'schularbeit';
  assessmentForm.date = todayIso();
  assessmentForm.maxPoints = '20';
  assessmentForm.note = '';
  assessmentForm.isCounted = true;
  scaleMode.value = 'template';
  selectedTemplateId.value = templates.value.find((t) => t.isDefault)?.id ?? 'austrian-standard';
  setCustomThresholdsFromScale(null);
  scaleError.value = null;
  showAssessmentModal.value = true;
}

function openEditModal(assessment: AssessmentSummary) {
  editingAssessmentId.value = assessment.id;
  assessmentForm.title = assessment.title;
  assessmentForm.type = assessment.type;
  assessmentForm.date = assessment.date;
  assessmentForm.maxPoints = String(assessment.maxPoints);
  assessmentForm.note = assessment.note ?? '';
  assessmentForm.isCounted = assessment.isCounted;
  scaleError.value = null;

  const match = templates.value.find((t) => scalesEqual(t.scale, assessment.gradingScale));
  if (match) {
    scaleMode.value = 'template';
    selectedTemplateId.value = match.id;
  } else {
    scaleMode.value = 'custom';
    setCustomThresholdsFromScale(assessment.gradingScale);
  }
  showAssessmentModal.value = true;
}

function scalesEqual(a: GradeScaleThreshold[], b: GradeScaleThreshold[]): boolean {
  if (a.length !== b.length) return false;
  const sortedA = [...a].sort((x, y) => x.grade - y.grade);
  const sortedB = [...b].sort((x, y) => x.grade - y.grade);
  return sortedA.every((entry, i) => entry.grade === sortedB[i].grade && entry.minPercent === sortedB[i].minPercent);
}

function setCustomThresholdsFromScale(scale: GradeScaleThreshold[] | null) {
  const byGrade = new Map<number, number>();
  if (scale) {
    for (const entry of scale) {
      if (entry.grade >= 1 && entry.grade <= 4) byGrade.set(entry.grade, entry.minPercent);
    }
  }
  customThresholds.g1 = String(byGrade.get(1) ?? 88);
  customThresholds.g2 = String(byGrade.get(2) ?? 75);
  customThresholds.g3 = String(byGrade.get(3) ?? 60);
  customThresholds.g4 = String(byGrade.get(4) ?? 50);
}

function applyTemplateScale() {
  const template = templates.value.find((t) => t.id === selectedTemplateId.value);
  if (template && scaleMode.value === 'template') {
    setCustomThresholdsFromScale(template.scale);
  }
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
    const thresholds = [
      { grade: 1, minPercent: parsePercent(customThresholds.g1) },
      { grade: 2, minPercent: parsePercent(customThresholds.g2) },
      { grade: 3, minPercent: parsePercent(customThresholds.g3) },
      { grade: 4, minPercent: parsePercent(customThresholds.g4) },
    ];
    const validationError = validateScaleThresholds(thresholds);
    if (validationError) {
      scaleError.value = validationError;
      return;
    }
    gradingScale = thresholds as GradeScaleThreshold[];
  }

  savingAssessment.value = true;
  error.value = null;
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
    };
    if (editingAssessmentId.value) {
      await api.updateAssessment(editingAssessmentId.value, payload);
      successMsg.value = `Arbeit „${payload.title}“ aktualisiert.`;
    } else {
      await api.createAssessment(props.course.id, payload);
      successMsg.value = `Arbeit „${payload.title}“ angelegt.`;
    }
    showAssessmentModal.value = false;
    await load();
    if (activeAssessment.value && editingAssessmentId.value === activeAssessment.value.id) {
      await openRoster(activeAssessment.value.id);
    }
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Arbeit konnte nicht gespeichert werden.';
  } finally {
    savingAssessment.value = false;
  }
}

function parsePercent(raw: string): number | null {
  const normalized = raw.replace(',', '.').trim();
  if (normalized === '') return null;
  const value = Number(normalized);
  return Number.isFinite(value) ? value : null;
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

function typeBadgeClass(type: AssessmentType): string {
  if (type === 'schularbeit') return 'sm-badge-graded';
  if (type === 'test') return 'sm-badge-submitted';
  return 'sm-badge-open';
}

function todayIso(): string {
  const now = new Date();
  const y = now.getFullYear();
  const m = String(now.getMonth() + 1).padStart(2, '0');
  const d = String(now.getDate()).padStart(2, '0');
  return `${y}-${m}-${d}`;
}

const activeTemplate = computed(
  () => templates.value.find((t) => t.id === selectedTemplateId.value) ?? null,
);
</script>

<template>
  <div>
    <div v-if="error" class="sm-alert sm-alert-error">{{ error }}</div>
    <div v-if="successMsg" class="sm-alert sm-alert-success">{{ successMsg }}</div>

    <!-- Roster view -->
    <template v-if="activeAssessment">
      <div class="sm-card">
        <div class="sm-row-between" style="margin-bottom: 10px">
          <div>
            <button class="sm-btn sm-btn-sm" style="margin-bottom: 8px" @click="closeRoster">
              ← Zurück zur Übersicht
            </button>
            <h3 style="margin: 0; font-size: 18px">
              {{ activeAssessment.title }}
              <span class="sm-badge" :class="typeBadgeClass(activeAssessment.type)" style="margin-left: 6px">
                {{ assessmentTypeLabel(activeAssessment.type) }}
              </span>
            </h3>
            <div class="sm-muted">
              {{ formatDateDe(activeAssessment.date) }} · Maximalpunkte: {{ formatNumber(activeAssessment.maxPoints, 2) }}
              <span v-if="!activeAssessment.isCounted" class="sm-badge sm-badge-late" style="margin-left: 6px">
                Zählt nicht für die Note
              </span>
            </div>
            <div v-if="activeAssessment.note" class="sm-muted" style="margin-top: 4px; font-size: 13px">
              {{ activeAssessment.note }}
            </div>
          </div>
          <div class="sm-flex-gap" style="flex-wrap: wrap">
            <button class="sm-btn sm-btn-sm" @click="openEditModal(activeAssessment)">Bearbeiten</button>
            <button class="sm-btn sm-btn-danger sm-btn-sm" @click="deleteAssessment(activeAssessment)">Löschen</button>
          </div>
        </div>

        <details style="margin-bottom: 12px">
          <summary class="sm-muted" style="cursor: pointer; font-size: 13px">
            Notenschlüssel anzeigen (Note 1 ≥ {{ formatNumber(activeAssessment.gradingScale[0]?.minPercent ?? 88) }} %, …)
          </summary>
          <div class="sm-table-wrap" style="margin-top: 8px">
            <table class="sm-table">
              <thead>
                <tr>
                  <th>Note</th>
                  <th>Bezeichnung</th>
                  <th>Ab</th>
                  <th>Punkte ab</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="interval in activeAssessment.gradeIntervals" :key="interval.grade">
                  <td><strong>{{ interval.grade }}</strong></td>
                  <td>{{ interval.label }}</td>
                  <td>{{ formatNumber(interval.minPercent, 1) }} %</td>
                  <td>{{ formatNumber(interval.minPoints, 1) }}</td>
                </tr>
              </tbody>
            </table>
          </div>
        </details>

        <div class="sm-row-between" style="margin-bottom: 10px; flex-wrap: wrap; gap: 8px">
          <div class="sm-muted" style="font-size: 13px">
            Rücklauf: {{ activeAssessment.signedCount }}/{{ activeAssessment.totalStudents }} unterschrieben
            <span v-if="activeAssessment.overdueCount > 0" style="color: #8a4600">
              · {{ activeAssessment.overdueCount }} überfällig
            </span>
          </div>
          <div class="sm-flex-gap" style="flex-wrap: nowrap">
            <input v-model="bulkDueDate" type="date" class="sm-input" style="width: 150px" aria-label="Rücklauf-Frist für alle" />
            <button type="button" class="sm-btn sm-btn-sm" @click="returnAllPapers">
              Alle mit Frist zurückstellen
            </button>
          </div>
        </div>

        <div v-if="loadingRoster" class="sm-muted">Lade Schülerliste …</div>
        <div v-else-if="roster.length === 0" class="sm-muted">Keine Schüler in diesem Kurs.</div>

        <div v-else class="sm-table-wrap">
          <table class="sm-table">
            <thead>
              <tr>
                <th>Schüler</th>
                <th style="width: 110px">Punkte</th>
                <th style="width: 110px">Note</th>
                <th style="width: 90px">Abwesend</th>
                <th style="width: 90px">Nacharbeit</th>
                <th style="min-width: 160px">Kommentar</th>
                <th style="width: 150px">Rücklauf-Frist</th>
                <th style="width: 110px">Rücklauf</th>
                <th></th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="row in roster" :key="row.studentUid">
                <td style="font-weight: 600">{{ row.displayName }}</td>
                <td>
                  <input
                    v-model.number="gradingDrafts[row.studentUid].points"
                    type="number"
                    min="0"
                    :max="activeAssessment.maxPoints"
                    step="any"
                    class="sm-input"
                    style="width: 84px"
                    :disabled="gradingDrafts[row.studentUid]?.isAbsent"
                    :aria-label="`Punkte für ${row.displayName}`"
                  />
                </td>
                <td>
                  <span
                    v-if="gradingDrafts[row.studentUid]?.isAbsent"
                    class="sm-badge sm-badge-missing"
                  >
                    Entschuldigt
                  </span>
                  <span
                    v-else-if="previewGrade(row) !== null"
                    class="sm-badge"
                    :class="previewGrade(row)! >= 4 ? 'sm-badge-missing' : previewGrade(row)! >= 3 ? 'sm-badge-late' : 'sm-badge-graded'"
                  >
                    {{ previewGrade(row) }} · {{ gradeLabel(previewGrade(row)) }}
                  </span>
                  <span v-else class="sm-muted">–</span>
                </td>
                <td>
                  <input
                    v-model="gradingDrafts[row.studentUid].isAbsent"
                    type="checkbox"
                    :aria-label="`Abwesend für ${row.displayName}`"
                  />
                </td>
                <td>
                  <input
                    v-model="gradingDrafts[row.studentUid].isMadeUp"
                    type="checkbox"
                    :aria-label="`Nacharbeit für ${row.displayName}`"
                  />
                </td>
                <td>
                  <input
                    v-model="gradingDrafts[row.studentUid].note"
                    type="text"
                    class="sm-input"
                    placeholder="Kommentar …"
                    maxlength="2000"
                  />
                </td>
                <td>
                  <input
                    v-model="dueDrafts[row.studentUid]"
                    type="date"
                    class="sm-input"
                    :aria-label="`Rücklauf-Frist für ${row.displayName}`"
                  />
                </td>
                <td>
                  <span v-if="row.isSigned" class="sm-badge sm-badge-graded">Unterschrieben</span>
                  <span v-else-if="row.isOverdue" class="sm-badge sm-badge-overdue">Überfällig</span>
                  <span v-else-if="row.dueDate" class="sm-badge sm-badge-open">Offen</span>
                  <span v-else class="sm-muted">–</span>
                </td>
                <td>
                  <div class="sm-flex-gap" style="flex-wrap: nowrap">
                    <button
                      type="button"
                      class="sm-btn sm-btn-sm"
                      :disabled="gradingDrafts[row.studentUid]?.saving || !rowChanged(row)"
                      @click="saveGrade(row)"
                    >
                      {{ gradingDrafts[row.studentUid]?.saving ? '…' : 'Bewertung speichern' }}
                    </button>
                    <button
                      type="button"
                      class="sm-btn sm-btn-sm"
                      :disabled="row.isSigned || !/^\d{4}-\d{2}-\d{2}$/.test((dueDrafts[row.studentUid] ?? '').trim()) || dueDrafts[row.studentUid] === row.dueDate"
                      @click="saveDue(row)"
                    >
                      Frist setzen
                    </button>
                    <button
                      v-if="row.dueDate && !row.isSigned"
                      type="button"
                      class="sm-btn sm-btn-primary sm-btn-sm"
                      @click="signReturn(row)"
                    >
                      Unterschrieben
                    </button>
                  </div>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </template>

    <!-- Assessment list -->
    <template v-else>
      <div class="sm-card">
        <div class="sm-row-between">
          <div>
            <h3 style="margin: 0 0 4px; font-size: 17px">Tests &amp; Schularbeiten</h3>
            <p class="sm-muted" style="margin: 0; font-size: 13px">
              Punkte eintragen → Note wird automatisch per Notenschlüssel berechnet. Rücklauf: unterschriebene
              Arbeiten bis zur Frist zurückverfolgen.
            </p>
          </div>
          <button type="button" class="sm-btn sm-btn-primary sm-btn-sm" @click="openCreateModal">
            + Neue Arbeit
          </button>
        </div>
      </div>

      <div v-if="loading" class="sm-card sm-muted">Lade Tests und Schularbeiten …</div>
      <div v-else-if="assessments.length === 0" class="sm-card sm-muted">
        Noch keine Tests oder Schularbeiten in {{ course.groupDisplayName }} · {{ course.subject }}.
      </div>

      <div v-for="assessment in assessments" :key="assessment.id" class="sm-card">
        <div class="sm-row-between">
          <div>
            <h3 style="margin: 0 0 4px; font-size: 16px">
              {{ assessment.title }}
              <span class="sm-badge" :class="typeBadgeClass(assessment.type)" style="margin-left: 6px">
                {{ assessmentTypeLabel(assessment.type) }}
              </span>
              <span v-if="!assessment.isCounted" class="sm-badge sm-badge-late" style="margin-left: 6px">
                Nicht gewichtet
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
          </div>
          <div class="sm-flex-gap">
            <button class="sm-btn sm-btn-primary sm-btn-sm" @click="openRoster(assessment.id)">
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

          <div class="sm-flex-gap">
            <div class="sm-field" style="flex: 1">
              <label>Art der Arbeit</label>
              <select v-model="assessmentForm.type" class="sm-select">
                <option value="schularbeit">Schularbeit</option>
                <option value="test">Test</option>
                <option value="wiederholung">Wiederholung</option>
              </select>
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

          <div class="sm-field">
            <label>Notenschlüssel</label>
            <div class="sm-flex-gap" style="margin-bottom: 8px">
              <button
                type="button"
                class="sm-tab"
                :class="{ active: scaleMode === 'template' }"
                @click="scaleMode = 'template'; applyTemplateScale()"
              >
                Vorlage
              </button>
              <button
                type="button"
                class="sm-tab"
                :class="{ active: scaleMode === 'custom' }"
                @click="scaleMode = 'custom'"
              >
                Eigene Schwellenwerte
              </button>
            </div>

            <select v-if="scaleMode === 'template'" v-model="selectedTemplateId" class="sm-select" @change="applyTemplateScale">
              <option v-for="t in templates" :key="t.id" :value="t.id">
                {{ t.name }}{{ t.isDefault ? ' (Standard)' : '' }}
              </option>
            </select>
            <p v-if="scaleMode === 'template' && activeTemplate" class="sm-muted" style="margin: 6px 0 0; font-size: 12px">
              {{ activeTemplate.description }}
            </p>

            <div v-if="scaleMode === 'custom'" class="sm-flex-gap" style="flex-wrap: wrap">
              <div class="sm-field" style="width: 120px">
                <label>Note 1 ab (%)</label>
                <input v-model="customThresholds.g1" type="number" min="0.1" max="100" step="0.1" class="sm-input" />
              </div>
              <div class="sm-field" style="width: 120px">
                <label>Note 2 ab (%)</label>
                <input v-model="customThresholds.g2" type="number" min="0.1" max="100" step="0.1" class="sm-input" />
              </div>
              <div class="sm-field" style="width: 120px">
                <label>Note 3 ab (%)</label>
                <input v-model="customThresholds.g3" type="number" min="0.1" max="100" step="0.1" class="sm-input" />
              </div>
              <div class="sm-field" style="width: 120px">
                <label>Note 4 ab (%)</label>
                <input v-model="customThresholds.g4" type="number" min="0.1" max="100" step="0.1" class="sm-input" />
              </div>
            </div>
            <p class="sm-muted" style="margin: 6px 0 0; font-size: 12px">
              Die Prozentgrenzen müssen streng absteigend sein. Unterhalb der Note-4-Schwelle gilt automatisch Note 5.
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
