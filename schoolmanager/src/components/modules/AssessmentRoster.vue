<script setup lang="ts">
// ---------------------------------------------------------------------------
// Roster (Bewerten + Rücklauf) für eine einzelne Arbeit.
// Eigene Zustände: Bewertungsentwürfe, Rücklauf-Fristen, Bulk-Frist.
// Die Eltern-Komponente (TestsModule) behält die Arbeitsliste und das
// Anlegen/Bearbeiten-Modal; sie löst nach einer Modal-Bearbeitung der aktiven
// Arbeit eine Roster-Neuladung über die exponierte reload()-Methode aus.
// ---------------------------------------------------------------------------
import { computed, inject, reactive, ref, watch } from 'vue';
import { api } from '../../api/client';
import AssessmentFileLinks from './AssessmentFileLinks.vue';
import { gradeFromPoints, isPointScale, parseThreshold } from '../../utils/assessment-grade';
import { assessmentBadgeClass, assessmentTypeLabel, formatDateDe, formatNumber, gradeBadgeClass, gradeLabel } from '../../utils/grades';
import { focusNeighbourPoints, pointsNavigationStep } from '../../utils/points-navigation';
import { createSaveQueue, hasBadInput } from '../../utils/save-queue';
import { STUDENT_INFO_KEY } from '../../utils/student-info-context';
import SaveStatus from './SaveStatus.vue';
import type { AssessmentRosterRow, AssessmentSummary, GradeAuditEntry } from '../../types';

interface GradeDraft {
  /** type="number" liefert nach dem Leeren '' statt null. */
  points: number | string | null;
  manualGrade: number | null;
  isAbsent: boolean;
  isMadeUp: boolean;
  note: string;
}

const props = defineProps<{
  assessment: AssessmentSummary;
}>();

const emit = defineEmits<{
  (e: 'close'): void;
  (e: 'edit', assessment: AssessmentSummary): void;
  (e: 'delete', assessment: AssessmentSummary): void;
  (e: 'createRepeat', assessment: AssessmentSummary): void;
  (e: 'createCompensation', assessment: AssessmentSummary, row: AssessmentRosterRow): void;
  (e: 'openAssessment', assessmentId: number): void;
  (e: 'refresh'): void;
}>();

const loadingRoster = ref(false);
const error = ref<string | null>(null);
const openStudentInfo = inject(STUDENT_INFO_KEY, null);
const successMsg = ref<string | null>(null);
const roster = ref<AssessmentRosterRow[]>([]);
const absentFilter = ref<'all' | 'absent'>('all');
const gradingDrafts = reactive<Record<string, GradeDraft>>({});
const dueDrafts = reactive<Record<string, string>>({});
const bulkDueDate = ref('');
const queue = createSaveQueue();
const auditEntries = ref<GradeAuditEntry[]>([]);
const loadingAudit = ref(false);
const auditLoaded = ref(false);

async function toggleAudit(event: Event) {
  const open = (event.target as HTMLDetailsElement).open;
  if (!open || auditLoaded.value) return;
  loadingAudit.value = true;
  try {
    const res = await api.getAssessmentAudit(props.assessment.id);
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
  if (snap.isMadeUp) parts.push('Nacharbeit/Ersatz');
  if (snap.note) parts.push(`„${snap.note}“`);
  return parts.length > 0 ? parts.join(' · ') : '–';
}

watch(
  () => props.assessment.id,
  () => {
    void loadRoster();
  },
  { immediate: true },
);

async function loadRoster() {
  await queue.idle();
  queue.reset();
  loadingRoster.value = true;
  error.value = null;
  try {
    const res = await api.getAssessmentRoster(props.assessment.id);
    roster.value = res.roster;
    for (const row of res.roster) {
      gradingDrafts[row.studentUid] = {
        points: row.points,
        manualGrade: row.points === null && !row.isAbsent ? row.grade : null,
        isAbsent: row.isAbsent,
        isMadeUp: row.isMadeUp,
        note: row.note ?? '',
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

function effectiveManualGrade(draft: GradeDraft): number | null {
  if (draft.isAbsent || parseThreshold(draft.points) !== null) return null;
  return draft.manualGrade;
}

function rowChanged(row: AssessmentRosterRow): boolean {
  const draft = gradingDrafts[row.studentUid];
  if (!draft) return false;
  const rowManual = row.points === null && !row.isAbsent ? row.grade : null;
  return (
    parseThreshold(draft.points) !== row.points ||
    effectiveManualGrade(draft) !== rowManual ||
    draft.isAbsent !== row.isAbsent ||
    draft.isMadeUp !== row.isMadeUp ||
    (draft.note ?? '') !== (row.note ?? '')
  );
}

/** Offener Fall: abwesend und noch nicht als erledigt („Nacharbeit / Ersatz“) markiert. */
function isOpenAbsence(studentUid: string): boolean {
  const draft = gradingDrafts[studentUid];
  return !!draft?.isAbsent && !draft.isMadeUp;
}

const absentCount = computed(() => roster.value.filter((r) => isOpenAbsence(r.studentUid)).length);

const visibleRoster = computed(() =>
  absentFilter.value === 'absent' ? roster.value.filter((r) => isOpenAbsence(r.studentUid)) : roster.value,
);

function startGradeCompensation(row: AssessmentRosterRow) {
  const draft = gradingDrafts[row.studentUid];
  if (!draft) return;
  draft.isAbsent = false;
  draft.isMadeUp = true;
  if (draft.note.trim() === '') {
    draft.note = 'Mündliche Kompensation';
  }
}

async function closeRoster() {
  await queue.idle();
  const count = queue.state.errors.size;
  if (count > 0 && !confirm(`${count} ${count === 1 ? 'Eingabe ist' : 'Eingaben sind'} nicht gespeichert. Trotzdem zurück?`)) return;
  emit('close');
}

// Übersicht (Anzahl bewertet, Durchschnitt) erst aktualisieren, wenn alles gespeichert ist.
watch(
  () => queue.state.pending,
  (pending) => {
    if (pending === 0) emit('refresh');
  },
  { flush: 'sync' },
);

function pointsError(row: AssessmentRosterRow): string | null {
  const draft = gradingDrafts[row.studentUid];
  const points = !draft || draft.isAbsent ? null : parseThreshold(draft.points);
  if (points === null || (points >= 0 && points <= props.assessment.maxPoints)) return null;
  return `${row.displayName}: Punkte müssen zwischen 0 und ${formatNumber(props.assessment.maxPoints, 2)} liegen.`;
}

/** Speichert geänderte Werte eines Schülers; false bei ungültiger Eingabe. */
function saveGrade(row: AssessmentRosterRow, event?: Event): boolean {
  const key = row.studentUid;
  const invalid = hasBadInput(event) ? `${row.displayName}: Punkte sind keine gültige Zahl.` : pointsError(row);
  if (invalid) {
    queue.fail(key, invalid);
    return false;
  }
  if (!rowChanged(row)) {
    queue.clear(key);
    return true;
  }
  const assessmentId = props.assessment.id;
  void queue.enqueue(key, () => sendGrade(assessmentId, key));
  return true;
}

async function sendGrade(assessmentId: number, studentUid: string) {
  const row = roster.value.find((r) => r.studentUid === studentUid);
  const draft = gradingDrafts[studentUid];
  if (!row || !draft || props.assessment.id !== assessmentId || !rowChanged(row)) return;
  const invalid = pointsError(row);
  if (invalid) throw new Error(invalid);

  const sent = {
    points: draft.points,
    manualGrade: effectiveManualGrade(draft),
    isAbsent: draft.isAbsent,
    isMadeUp: draft.isMadeUp,
    note: draft.note,
  };
  try {
    const res = await api.gradeAssessment(assessmentId, {
      studentUid,
      points: sent.isAbsent ? null : parseThreshold(sent.points),
      grade: sent.manualGrade,
      isAbsent: sent.isAbsent,
      isMadeUp: sent.isMadeUp,
      note: sent.note,
    });
    roster.value = res.roster;
    const updated = res.roster.find((r) => r.studentUid === studentUid);
    if (!updated) return;
    // Seither geänderte Felder nicht überschreiben.
    if (draft.points === sent.points) draft.points = updated.points;
    if (draft.manualGrade === sent.manualGrade) {
      draft.manualGrade = updated.points === null && !updated.isAbsent ? updated.grade : null;
    }
    if (draft.isAbsent === sent.isAbsent) draft.isAbsent = updated.isAbsent;
    if (draft.isMadeUp === sent.isMadeUp) draft.isMadeUp = updated.isMadeUp;
    if (draft.note === sent.note) draft.note = updated.note ?? '';
  } catch (e) {
    throw new Error(`${row.displayName}: ${e instanceof Error ? e.message : 'Bewertung konnte nicht gespeichert werden.'}`);
  }
}

function onPointsKeydown(event: KeyboardEvent, row: AssessmentRosterRow) {
  const step = pointsNavigationStep(event);
  if (step === null) return;
  event.preventDefault();
  // Bei ungültigen Punkten im Feld bleiben.
  if (saveGrade(row, event)) focusNeighbourPoints(event.currentTarget as HTMLInputElement, step);
}

function saveDue(row: AssessmentRosterRow, event: Event) {
  const key = `due:${row.studentUid}`;
  const dueDate = (dueDrafts[row.studentUid] ?? '').trim();
  if (hasBadInput(event) || (dueDate !== '' && !/^2\d{3}-\d{2}-\d{2}$/.test(dueDate))) {
    queue.fail(key, `${row.displayName}: Bitte ein gültiges Rücklauf-Fristdatum angeben.`);
    return;
  }
  if (dueDate === '') dueDrafts[row.studentUid] = row.dueDate ?? '';
  if (dueDate === '' || dueDate === row.dueDate) {
    queue.clear(key);
    return;
  }
  const assessmentId = props.assessment.id;
  void queue.enqueue(key, async () => {
    const res = await api.returnAssessmentPaper(assessmentId, { studentUid: row.studentUid, dueDate });
    roster.value = res.roster;
  });
}

function signReturn(row: AssessmentRosterRow) {
  const assessmentId = props.assessment.id;
  void queue.enqueue(`sign:${row.studentUid}`, async () => {
    const res = await api.signAssessmentReturn(assessmentId, { studentUid: row.studentUid });
    roster.value = res.roster;
    successMsg.value = `${row.displayName}: Arbeit als unterschrieben zurückverfolgt.`;
  });
}

async function returnAllPapers() {
  await queue.idle();
  error.value = null;
  try {
    const res = await api.returnAllAssessmentPapers(props.assessment.id, bulkDueDate.value || undefined);
    roster.value = res.roster;
    for (const row of res.roster) dueDrafts[row.studentUid] = row.dueDate ?? '';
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
            <span class="sm-badge" :class="assessmentBadgeClass(assessment.type)" style="margin-left: 6px">
              {{ assessment.typeLabel ?? assessmentTypeLabel(assessment.type) }}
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
          <AssessmentFileLinks :files="assessment.files ?? []" />
          <div v-if="assessment.repeatOfTitle" class="sm-muted" style="margin-top: 4px; font-size: 13px">
            Wiederholung von <strong>„{{ assessment.repeatOfTitle }}“</strong> – für die Note zählt jeweils das bessere Ergebnis.
            <button
              v-if="assessment.repeatOfId"
              type="button"
              class="sm-btn sm-btn-sm"
              style="margin-left: 6px; padding: 1px 8px"
              @click="$emit('openAssessment', assessment.repeatOfId)"
            >
              Zum Original
            </button>
          </div>
          <div v-else-if="assessment.repeatAssessmentId" class="sm-muted" style="margin-top: 4px; font-size: 13px">
            Wiederholt durch <strong>„{{ assessment.repeatAssessmentTitle }}“</strong> – für die Note zählt jeweils das bessere Ergebnis.
            <button
              type="button"
              class="sm-btn sm-btn-sm"
              style="margin-left: 6px; padding: 1px 8px"
              @click="$emit('openAssessment', assessment.repeatAssessmentId)"
            >
              Zur Wiederholung
            </button>
          </div>
        </div>
        <div class="sm-flex-gap" style="flex-wrap: wrap">
          <button
            v-if="assessment.needsRepeat && !assessment.repeatAssessmentId"
            class="sm-btn sm-btn-primary sm-btn-sm"
            @click="$emit('createRepeat', assessment)"
          >
            Wiederholung anlegen
          </button>
          <button class="sm-btn sm-btn-sm" @click="$emit('edit', assessment)">Bearbeiten</button>
          <button class="sm-btn sm-btn-danger sm-btn-sm" @click="$emit('delete', assessment)">Löschen</button>
        </div>
      </div>

      <div
        v-if="assessment.needsRepeat && !assessment.repeatAssessmentId"
        class="sm-alert sm-alert-error"
        style="margin-bottom: 12px; padding: 8px 12px; font-size: 13px; display: flex; align-items: center; justify-content: space-between; gap: 8px; flex-wrap: wrap"
      >
        <span>
          <strong>Wiederholung erforderlich:</strong>
          {{ assessment.negativeCount }} von {{ assessment.gradedGradeCount }} bewerteten Arbeiten sind negativ
          ({{ Math.round((assessment.negativeCount / assessment.gradedGradeCount) * 100) }} % – mehr als die Hälfte Note 5).
        </span>
        <button type="button" class="sm-btn sm-btn-sm" @click="$emit('createRepeat', assessment)">
          Wiederholung anlegen
        </button>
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
      <div v-else-if="roster.length === 0" class="sm-muted">Keine Schüler in diesem Unterricht.</div>

      <div v-else class="sm-table-wrap">
        <div class="sm-row-between" style="margin-bottom: 6px; gap: 8px; flex-wrap: wrap">
          <p class="sm-muted" style="margin: 0; font-size: 13px">
            Punkte eintragen (Note automatisch) oder ohne Punkte direkt eine Note 1–5 wählen (z. B. für mündliche Kompensation / Ersatzleistung). Enter oder ↓ springt zum nächsten Schüler.
          </p>
          <div v-if="absentCount > 0 || absentFilter === 'absent'" class="sm-segmented" role="group" aria-label="Schülerfilter">
            <button
              type="button"
              class="sm-segmented-btn"
              :class="{ active: absentFilter === 'all' }"
              @click="absentFilter = 'all'"
            >
              Alle ({{ roster.length }})
            </button>
            <button
              type="button"
              class="sm-segmented-btn"
              :class="{ active: absentFilter === 'absent' }"
              @click="absentFilter = 'absent'"
            >
              Offen: abwesend ({{ absentCount }})
            </button>
          </div>
        </div>
        <SaveStatus :queue="queue" />
        <table class="sm-table">
          <thead>
            <tr>
              <th>Schüler</th>
              <th style="width: 110px">Punkte</th>
              <th style="min-width: 155px">Note</th>
              <th style="width: 90px">Abwesend</th>
              <th style="width: 115px">Nacharbeit / Ersatz</th>
              <th style="min-width: 160px">Kommentar</th>
              <th style="width: 150px">Rücklauf-Frist</th>
              <th style="width: 110px">Rücklauf</th>
              <th></th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="row in visibleRoster" :key="row.studentUid">
              <td style="font-weight: 600">
                <button
                  v-if="openStudentInfo"
                  type="button"
                  class="sm-student-link"
                  @click="openStudentInfo(row.studentUid, row.displayName)"
                >
                  {{ row.displayName }}
                </button>
                <template v-else>{{ row.displayName }}</template>
              </td>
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
                  @blur="saveGrade(row, $event)"
                />
                <div v-if="queue.state.errors.has(row.studentUid)" style="color: var(--color-error-text, #b00020); font-size: 12px">
                  Nicht gespeichert
                </div>
              </td>
              <td>
                <template v-if="gradingDrafts[row.studentUid]?.isAbsent && gradingDrafts[row.studentUid]?.isMadeUp">
                  <span
                    class="sm-badge sm-badge-late"
                    title="Abwesend, Ersatz anderweitig erledigt (z. B. eigene Kompensationsprüfung) oder bewusst entfallen – zählt hier nicht"
                  >
                    Entschuldigt · erledigt
                  </span>
                </template>
                <template v-else-if="gradingDrafts[row.studentUid]?.isAbsent">
                  <span class="sm-badge sm-badge-missing">Entschuldigt</span>
                  <div class="sm-flex-gap" style="margin-top: 4px; gap: 4px">
                    <button
                      type="button"
                      class="sm-btn sm-btn-sm"
                      style="padding: 2px 6px; font-size: 11px"
                      title="Abwesend aufheben und stattdessen eine Kompensationsnote (1–5) eintragen"
                      @click="startGradeCompensation(row)"
                    >
                      Kompensation (Note)
                    </button>
                    <button
                      type="button"
                      class="sm-btn sm-btn-sm"
                      style="padding: 2px 6px; font-size: 11px"
                      title="Eigene Arbeit für die Kompensation anlegen – zählt je nach Wahl als Test, mündliche Prüfung oder eigene Notenart"
                      @click="$emit('createCompensation', assessment, row)"
                    >
                      + Kompensationsprüfung
                    </button>
                  </div>
                </template>
                <span
                  v-else-if="previewGrade(row) !== null"
                  class="sm-badge"
                  :class="gradeBadgeClass(previewGrade(row)!)"
                >
                  {{ previewGrade(row) }} · {{ gradeLabel(previewGrade(row)) }}
                </span>
                <select
                  v-else
                  v-model="gradingDrafts[row.studentUid].manualGrade"
                  class="sm-select"
                  style="min-width: 130px; padding: 4px 6px; font-size: 13px"
                  :aria-label="`Direkte Note für ${row.displayName}`"
                  @change="saveGrade(row)"
                >
                  <option :value="null">– Note wählen –</option>
                  <option :value="1">1 · Sehr gut</option>
                  <option :value="2">2 · Gut</option>
                  <option :value="3">3 · Befriedigend</option>
                  <option :value="4">4 · Genügend</option>
                  <option :value="5">5 · Nicht genügend</option>
                </select>
              </td>
              <td>
                <input
                  v-model="gradingDrafts[row.studentUid].isAbsent"
                  type="checkbox"
                  @change="saveGrade(row)"
                  :aria-label="`Abwesend für ${row.displayName}`"
                />
              </td>
              <td>
                <input
                  v-model="gradingDrafts[row.studentUid].isMadeUp"
                  type="checkbox"
                  @change="saveGrade(row)"
                  :title="gradingDrafts[row.studentUid]?.isAbsent ? 'Bei Abwesenden: Fall erledigt (Ersatz anderweitig oder bewusst entfallen)' : 'Nachgeschrieben bzw. Ersatzleistung'"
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
                  @keydown.enter.prevent="saveGrade(row)"
                  @blur="saveGrade(row)"
                />
              </td>
              <td>
                <input
                  v-model="dueDrafts[row.studentUid]"
                  type="date"
                  class="sm-input"
                  :disabled="row.isSigned"
                  :aria-label="`Rücklauf-Frist für ${row.displayName}`"
                  @blur="saveDue(row, $event)"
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

      <details style="margin-top: 14px" @toggle="toggleAudit">
        <summary class="sm-muted" style="cursor: pointer; font-size: 13px">
          Änderungsverlauf anzeigen (Bewertungsprotokoll)
        </summary>
        <div v-if="loadingAudit" class="sm-muted" style="margin-top: 8px; font-size: 13px">Lade Verlauf …</div>
        <div v-else-if="auditEntries.length === 0" class="sm-muted" style="margin-top: 8px; font-size: 13px">
          Noch keine Änderungen protokolliert.
        </div>
        <div v-else class="sm-table-wrap" style="margin-top: 8px">
          <table class="sm-table">
            <thead>
              <tr>
                <th>Zeitpunkt</th>
                <th>Schüler</th>
                <th>Lehrkraft</th>
                <th>Vorher</th>
                <th>Nachher</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="entry in auditEntries" :key="entry.id">
                <td class="sm-muted" style="white-space: nowrap">{{ new Date(entry.createdAt).toLocaleString('de-AT') }}</td>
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
