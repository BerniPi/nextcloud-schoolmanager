<script setup lang="ts">
// ---------------------------------------------------------------------------
// Roster (Bewerten + Rücklauf) für eine einzelne Arbeit.
// Eigene Zustände: Bewertungsentwürfe, Rücklauf-Fristen, Bulk-Frist.
// Die Eltern-Komponente (TestsModule) behält die Arbeitsliste und das
// Anlegen/Bearbeiten-Modal; sie löst nach einer Modal-Bearbeitung der aktiven
// Arbeit eine Roster-Neuladung über die exponierte reload()-Methode aus.
// ---------------------------------------------------------------------------
import { computed, reactive, ref, watch } from 'vue';
import { api } from '../../api/client';
import { gradeFromPoints, isPointScale, parseThreshold } from '../../utils/assessment-grade';
import { ASSESSMENT_TYPE_BADGE_CLASS, assessmentTypeLabel, formatDateDe, formatNumber, gradeBadgeClass, gradeLabel } from '../../utils/grades';
import { focusNeighbourPoints, pointsNavigationStep } from '../../utils/points-navigation';
import type { AssessmentRosterRow, AssessmentSummary } from '../../types';

interface GradeDraft {
  /** type="number" liefert nach dem Leeren '' statt null. */
  points: number | string | null;
  isAbsent: boolean;
  isMadeUp: boolean;
  note: string;
  saving: boolean;
  /** Während des Speicherns erneut gespeichert → danach nochmals senden. */
  saveAgain?: boolean;
  failed?: boolean;
}

const props = defineProps<{
  assessment: AssessmentSummary;
}>();

const emit = defineEmits<{
  (e: 'close'): void;
  (e: 'edit', assessment: AssessmentSummary): void;
  (e: 'delete', assessment: AssessmentSummary): void;
  (e: 'refresh'): void;
}>();

const loadingRoster = ref(false);
const error = ref<string | null>(null);
const successMsg = ref<string | null>(null);
const roster = ref<AssessmentRosterRow[]>([]);
const gradingDrafts = reactive<Record<string, GradeDraft>>({});
const dueDrafts = reactive<Record<string, string>>({});
const bulkDueDate = ref('');

watch(
  () => props.assessment.id,
  () => {
    void loadRoster();
  },
  { immediate: true },
);

async function loadRoster() {
  loadingRoster.value = true;
  error.value = null;
  try {
    const res = await api.getAssessmentRoster(props.assessment.id);
    roster.value = res.roster;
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
    bulkDueDate.value = defaultBulkDueDate(props.assessment);
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Schülerliste konnte nicht geladen werden.';
  } finally {
    loadingRoster.value = false;
  }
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
  if (!draft || draft.isAbsent) return null;
  const points = parseThreshold(draft.points);
  if (points === null) return null;
  return gradeFromPoints(points, props.assessment.maxPoints ?? 0, props.assessment.gradingScale);
}

function rowChanged(row: AssessmentRosterRow): boolean {
  const draft = gradingDrafts[row.studentUid];
  if (!draft) return false;
  return (
    parseThreshold(draft.points) !== row.points ||
    draft.isAbsent !== row.isAbsent ||
    draft.isMadeUp !== row.isMadeUp ||
    (draft.note ?? '') !== (row.note ?? '')
  );
}

function closeRoster() {
  const count = changedRows.value.length;
  if (count > 0 && !confirm(`${count} ${count === 1 ? 'Bewertung ist' : 'Bewertungen sind'} noch nicht gespeichert. Trotzdem zurück?`)) return;
  emit('close');
}

const changedRows = computed(() => roster.value.filter(rowChanged));
const savingAll = ref(false);

async function saveAllGrades() {
  if (savingAll.value) return;
  savingAll.value = true;
  successMsg.value = null;
  const errors: string[] = [];
  let saved = 0;
  // Nacheinander, damit der Server nicht mit einer ganzen Klasse gleichzeitig belastet wird.
  for (const row of changedRows.value) {
    if (await saveGrade(row, true)) saved++;
    else if (error.value) errors.push(error.value);
  }
  savingAll.value = false;
  if (saved > 0) {
    emit('refresh');
    successMsg.value = `${saved} ${saved === 1 ? 'Bewertung' : 'Bewertungen'} gespeichert.`;
  }
  error.value = errors.length > 0 ? `Nicht gespeichert – ${errors.join(' ')}` : null;
}

/** Returns false if the grade could not be saved (see `error`). */
async function saveGrade(row: AssessmentRosterRow, inBulk = false): Promise<boolean> {
  const draft = gradingDrafts[row.studentUid];
  if (!draft) return true;
  if (draft.saving) {
    draft.saveAgain = true;
    return true;
  }

  const points = draft.isAbsent ? null : parseThreshold(draft.points);
  if (points !== null && (points < 0 || points > props.assessment.maxPoints)) {
    draft.failed = true;
    error.value = `${row.displayName}: Punkte müssen zwischen 0 und ${formatNumber(props.assessment.maxPoints, 2)} liegen.`;
    return false;
  }

  const sent = { points: draft.points, isAbsent: draft.isAbsent, isMadeUp: draft.isMadeUp, note: draft.note };
  draft.saving = true;
  draft.failed = false;
  error.value = null;
  try {
    const res = await api.gradeAssessment(props.assessment.id, {
      studentUid: row.studentUid,
      points,
      isAbsent: sent.isAbsent,
      isMadeUp: sent.isMadeUp,
      note: sent.note,
    });
    // Nur diesen Schüler übernehmen: Eingaben bei anderen und seither geänderte
    // Felder dürfen nicht überschrieben werden.
    const updated = res.roster.find((r) => r.studentUid === row.studentUid);
    if (updated) {
      roster.value = roster.value.map((r) => (r.studentUid === updated.studentUid ? updated : r));
      if (draft.points === sent.points) draft.points = updated.points;
      if (draft.isAbsent === sent.isAbsent) draft.isAbsent = updated.isAbsent;
      if (draft.isMadeUp === sent.isMadeUp) draft.isMadeUp = updated.isMadeUp;
      if (draft.note === sent.note) draft.note = updated.note ?? '';
    }
    if (!inBulk) {
      emit('refresh');
      successMsg.value = `Bewertung für ${row.displayName} gespeichert.`;
    }
    return true;
  } catch (e) {
    draft.failed = true;
    error.value = `${row.displayName}: ${e instanceof Error ? e.message : 'Bewertung konnte nicht gespeichert werden.'}`;
    return false;
  } finally {
    draft.saving = false;
    if (draft.saveAgain) {
      draft.saveAgain = false;
      const current = roster.value.find((r) => r.studentUid === row.studentUid);
      if (current && rowChanged(current)) void saveGrade(current);
    }
  }
}

function onPointsKeydown(event: KeyboardEvent, row: AssessmentRosterRow) {
  const step = pointsNavigationStep(event);
  if (step === null) return;
  event.preventDefault();
  if (rowChanged(row)) {
    void saveGrade(row);
    // Ungültige Punkte: im Feld bleiben.
    const draft = gradingDrafts[row.studentUid];
    if (draft?.failed && !draft.saving) return;
  }
  focusNeighbourPoints(event.currentTarget as HTMLInputElement, step);
}

async function saveDue(row: AssessmentRosterRow) {
  const dueDate = (dueDrafts[row.studentUid] ?? '').trim();
  if (!/^\d{4}-\d{2}-\d{2}$/.test(dueDate)) {
    error.value = 'Bitte ein gültiges Rücklauf-Fristdatum angeben.';
    return;
  }
  error.value = null;
  try {
    const res = await api.returnAssessmentPaper(props.assessment.id, {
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
  error.value = null;
  try {
    const res = await api.signAssessmentReturn(props.assessment.id, { studentUid: row.studentUid });
    roster.value = res.roster;
    successMsg.value = `${row.displayName}: Arbeit als unterschrieben zurückverfolgt.`;
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Rücklauf konnte nicht bestätigt werden.';
  }
}

async function returnAllPapers() {
  error.value = null;
  try {
    const res = await api.returnAllAssessmentPapers(props.assessment.id, bulkDueDate.value || undefined);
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

defineExpose({ reload: loadRoster });
</script>

<template>
  <div>
    <div v-if="error" class="sm-alert sm-alert-error">{{ error }}</div>
    <div v-if="successMsg" class="sm-alert sm-alert-success">{{ successMsg }}</div>

    <div class="sm-card">
      <div class="sm-row-between" style="margin-bottom: 10px">
        <div>
          <button class="sm-btn sm-btn-sm" style="margin-bottom: 8px" @click="closeRoster">
            ← Zurück zur Übersicht
          </button>
          <h3 style="margin: 0; font-size: 18px">
            {{ assessment.title }}
            <span class="sm-badge" :class="ASSESSMENT_TYPE_BADGE_CLASS[assessment.type]" style="margin-left: 6px">
              {{ assessmentTypeLabel(assessment.type) }}
            </span>
          </h3>
          <div class="sm-muted">
            {{ formatDateDe(assessment.date) }} · Maximalpunkte: {{ formatNumber(assessment.maxPoints, 2) }}
            <span v-if="!assessment.isCounted" class="sm-badge sm-badge-late" style="margin-left: 6px">
              Zählt nicht für die Note
            </span>
          </div>
          <div v-if="assessment.note" class="sm-muted" style="margin-top: 4px; font-size: 13px">
            {{ assessment.note }}
          </div>
        </div>
        <div class="sm-flex-gap" style="flex-wrap: wrap">
          <button class="sm-btn sm-btn-sm" @click="$emit('edit', assessment)">Bearbeiten</button>
          <button class="sm-btn sm-btn-danger sm-btn-sm" @click="$emit('delete', assessment)">Löschen</button>
        </div>
      </div>

      <details style="margin-bottom: 12px">
        <summary class="sm-muted" style="cursor: pointer; font-size: 13px">
          Notenschlüssel anzeigen (Note 1 ab
          <template v-if="isPointScale(assessment.gradingScale)">{{ formatNumber(assessment.gradingScale[0]?.minPoints, 2) }} Pkt.</template>
          <template v-else>{{ formatNumber(assessment.gradingScale[0]?.minPercent ?? 88) }} %</template>, …)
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
              <tr v-for="interval in assessment.gradeIntervals" :key="interval.grade">
                <td><strong>{{ interval.grade }}</strong></td>
                <td>{{ interval.label }}</td>
                <td>{{ formatNumber(interval.minPercent, 1) }} %</td>
                <td>{{ formatNumber(interval.minPoints, 2) }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </details>

      <div class="sm-row-between" style="margin-bottom: 10px; flex-wrap: wrap; gap: 8px">
        <div class="sm-muted" style="font-size: 13px">
          Rücklauf: {{ assessment.signedCount }}/{{ assessment.totalStudents }} unterschrieben
          <span v-if="assessment.overdueCount > 0" style="color: #8a4600">
            · {{ assessment.overdueCount }} überfällig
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
        <div class="sm-row-between" style="margin-bottom: 8px">
          <p class="sm-muted" style="margin: 0; font-size: 13px">
            Enter oder ↓ speichert die Punkte und springt zum nächsten Schüler, ↑ zum vorigen.
          </p>
          <button
            type="button"
            class="sm-btn sm-btn-primary sm-btn-sm"
            :disabled="savingAll || changedRows.length === 0"
            @click="saveAllGrades"
          >
            {{ savingAll ? 'Speichern …' : changedRows.length > 0 ? `Alle speichern (${changedRows.length})` : 'Alle speichern' }}
          </button>
        </div>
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
                  :max="assessment.maxPoints"
                  step="any"
                  class="sm-input"
                  style="width: 84px"
                  :disabled="gradingDrafts[row.studentUid]?.isAbsent"
                  :aria-label="`Punkte für ${row.displayName}`"
                  data-points
                  @keydown="onPointsKeydown($event, row)"
                />
                <div v-if="gradingDrafts[row.studentUid]?.failed" style="color: var(--color-error-text, #b00020); font-size: 12px">
                  Nicht gespeichert
                </div>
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
                  :class="gradeBadgeClass(previewGrade(row)!)"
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
                  @keydown.enter.prevent="rowChanged(row) && saveGrade(row)"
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
  </div>
</template>
