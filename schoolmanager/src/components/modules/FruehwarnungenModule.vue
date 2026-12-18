<script setup lang="ts">
import { computed, inject, reactive, ref, watch } from 'vue';
import { api } from '../../api/client';
import { formatDateDe, formatNumber } from '../../utils/grades';
import { STUDENT_INFO_KEY } from '../../utils/student-info-context';
import type { Course, CourseStudentEvaluation, EarlyWarningRow, GradeEvaluation } from '../../types';

const props = defineProps<{
  course: Course;
}>();

const openStudentInfo = inject(STUDENT_INFO_KEY, null);
const loading = ref(false);
const error = ref<string | null>(null);
const successMsg = ref<string | null>(null);
const evaluation = ref<GradeEvaluation | null>(null);

const warningModal = reactive({
  show: false,
  studentUid: '',
  studentName: '',
  reason: '',
  dueDate: '',
  semester: 1,
  allowStudentSelect: false,
});
const issuingWarning = ref(false);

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

watch(
  () => `${props.course.id}|${props.course.gradeTypes.join()}|${props.course.customGradeTypes.map((ct) => ct.typeKey).join()}`,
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
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Frühwarnungen konnten nicht geladen werden.';
    evaluation.value = null;
  } finally {
    loading.value = false;
  }
}

const activeWarnings = computed(
  () => evaluation.value?.earlyWarnings.filter((w) => w.status !== 'resolved') ?? [],
);

const suggestedStudents = computed(
  () =>
    evaluation.value?.students.filter(
      (s) => s.earlyWarningSuggestion.shouldWarn || s.earlyWarningSuggestion.parentNotice,
    ) ?? [],
);

function warningStatusBadge(warning: EarlyWarningRow): { label: string; class: string } {
  if (warning.status === 'resolved') return { label: 'Erledigt', class: 'sm-badge-graded' };
  if (warning.isSigned) return { label: 'Unterschrieben', class: 'sm-badge-submitted' };
  if (warning.isOverdue) return { label: `Überfällig (${warning.daysOverdue} T.)`, class: 'sm-badge-overdue' };
  return { label: 'Offen', class: 'sm-badge-open' };
}

function openWarningModalForStudent(student: CourseStudentEvaluation) {
  error.value = null;
  warningModal.show = true;
  warningModal.allowStudentSelect = false;
  warningModal.studentUid = student.studentUid;
  warningModal.studentName = student.displayName;
  warningModal.reason = student.earlyWarningSuggestion.reasons.join('; ');
  warningModal.dueDate = defaultDueDate();
  warningModal.semester = evaluation.value?.suggestedSemester ?? 1;
}

function openWarningModalManual() {
  const students = evaluation.value?.students ?? [];
  error.value = null;
  warningModal.show = true;
  warningModal.allowStudentSelect = true;
  warningModal.studentUid = students[0]?.studentUid ?? '';
  warningModal.studentName = students[0]?.displayName ?? '';
  warningModal.reason = '';
  warningModal.dueDate = defaultDueDate();
  warningModal.semester = evaluation.value?.suggestedSemester ?? 1;
}

async function submitWarning() {
  if (!warningModal.studentUid) {
    error.value = 'Bitte einen Schüler auswählen.';
    return;
  }
  if (!warningModal.reason.trim()) {
    error.value = 'Bitte eine Begründung angeben.';
    return;
  }
  if (!/^\d{4}-\d{2}-\d{2}$/.test(warningModal.dueDate)) {
    error.value = 'Bitte ein gültiges Rücklauf-Fristdatum angeben.';
    return;
  }

  const selectedStudent = evaluation.value?.students.find((s) => s.studentUid === warningModal.studentUid);
  const displayName = selectedStudent?.displayName ?? warningModal.studentName;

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
    successMsg.value = `Frühwarnung für ${displayName} ausgestellt (Frist: ${formatDateDe(warningModal.dueDate)}).`;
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
</script>

<template>
  <div>
    <div v-if="error" class="sm-alert sm-alert-error">{{ error }}</div>
    <div v-if="successMsg" class="sm-alert sm-alert-success">{{ successMsg }}</div>

    <div class="sm-card">
      <div class="sm-row-between">
        <div>
          <div class="sm-flex-gap" style="align-items: center; margin-bottom: 4px">
            <h3 style="margin: 0; font-size: 17px">Frühwarnungen (§ 19 Abs. 4 SchUG)</h3>
            <span class="sm-badge" :class="activeWarnings.length > 0 ? 'sm-badge-overdue' : 'sm-badge-open'">
              {{ activeWarnings.length }} aktiv
            </span>
          </div>
          <p class="sm-muted" style="margin: 0; font-size: 13px">
            Kriterien für Vorschläge: Schularbeit Note 5, ≥ 2 Tests Note 5, stark negative Mitarbeit oder
            Notendurchschnitt ≥ 4,5. Bei ≥ 3 nicht gemachten HÜs erscheint ein Eltern-Info-Hinweis.
          </p>
        </div>
        <button
          v-if="evaluation && evaluation.students.length > 0"
          type="button"
          class="sm-btn sm-btn-primary sm-btn-sm"
          @click="openWarningModalManual"
        >
          + Frühwarnung ausstellen
        </button>
      </div>
    </div>

    <div v-if="loading" class="sm-card sm-muted">Lade Frühwarnungen …</div>

    <template v-else-if="evaluation">
      <!-- Vorschläge & Hinweise -->
      <div class="sm-card">
        <h3 style="margin: 0 0 8px; font-size: 16px">Vorschläge &amp; Hinweise</h3>
        <div v-if="suggestedStudents.length === 0" class="sm-muted" style="font-size: 13px">
          Derzeit erfüllen keine Schüler in diesem Unterricht ein Frühwarn- oder Eltern-Hinweis-Kriterium.
        </div>
        <div v-else class="sm-table-wrap">
          <table class="sm-table">
            <thead>
              <tr>
                <th>Schüler</th>
                <th>Notenvorschlag</th>
                <th>Begründung / Hinweis</th>
                <th>Aktion</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="student in suggestedStudents" :key="student.studentUid">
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
                  <template v-if="student.breakdown.suggestedGrade !== null">
                    <strong>{{ student.breakdown.suggestedGrade }}</strong>
                    <span class="sm-muted" style="font-size: 12px">
                      (Ø {{ formatNumber(student.breakdown.calculatedAverage, 2) }})
                    </span>
                  </template>
                  <span v-else class="sm-muted">–</span>
                </td>
                <td>
                  <div v-if="student.earlyWarningSuggestion.reasons.length > 0" style="font-size: 13px">
                    {{ student.earlyWarningSuggestion.reasons.join('; ') }}
                  </div>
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
                  <span v-if="student.hasActiveEarlyWarning" class="sm-badge sm-badge-overdue">Aktiv</span>
                  <button
                    v-else-if="student.earlyWarningSuggestion.shouldWarn"
                    type="button"
                    class="sm-btn sm-btn-sm"
                    @click="openWarningModalForStudent(student)"
                  >
                    Frühwarnung ausstellen
                  </button>
                  <span v-else class="sm-muted">–</span>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>

      <!-- Ausgestellte Frühwarnungen -->
      <div class="sm-card">
        <h3 style="margin: 0 0 8px; font-size: 16px">Ausgestellte Frühwarnungen</h3>
        <div v-if="evaluation.earlyWarnings.length === 0" class="sm-muted" style="font-size: 13px">
          Noch keine Frühwarnungen in diesem Unterricht ausgestellt.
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
                <td style="font-weight: 600">
                  <button
                    v-if="openStudentInfo"
                    type="button"
                    class="sm-student-link"
                    @click="openStudentInfo(warning.studentUid, warning.studentName)"
                  >
                    {{ warning.studentName }}
                  </button>
                  <template v-else>{{ warning.studentName }}</template>
                </td>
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
      </div>
    </template>

    <!-- Frühwarnung ausstellen Modal -->
    <div v-if="warningModal.show" class="sm-modal-backdrop" @click.self="warningModal.show = false">
      <div class="sm-modal" style="max-width: 560px">
        <h2>Frühwarnung ausstellen</h2>
        <div v-if="error" class="sm-alert sm-alert-error">{{ error }}</div>
        <div v-if="warningModal.allowStudentSelect && evaluation" class="sm-field">
          <label>Schüler</label>
          <select v-model="warningModal.studentUid" class="sm-select">
            <option v-for="s in evaluation.students" :key="s.studentUid" :value="s.studentUid">
              {{ s.displayName }}
            </option>
          </select>
        </div>
        <p v-else class="sm-muted" style="margin: 0 0 12px; font-size: 13px">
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
