<script setup lang="ts">
// Noten-Ansicht: eigene bewertete Arbeiten, zurückgegebene Hausübungen + Endnote je Kurs.
// Reines Presenter-Modul – das Laden der Daten bleibt in StudentHomeworkView,
// weil der Refresh an den visibilitychange-Workflow der Gesamtansicht gebunden ist.
import { computed, ref, watch } from 'vue';
import { assessmentBadgeClass, assessmentTypeLabel, formatDateDe, formatNumber, gradeBadgeClass, gradeLabel } from '../../utils/grades';
import type {
  StudentAssessmentGrade,
  StudentCourseGrades,
  StudentHomeworkGrade,
  StudentObservationGrade,
  StudentVisiblePart,
} from '../../types';

const DEFAULT_VISIBLE: StudentVisiblePart[] = ['arbeiten', 'hausuebungen', 'endnote'];

const props = defineProps<{
  courses: StudentCourseGrades[];
  loading: boolean;
  error: string | null;
}>();

const selectedCourseId = ref<number | null>(null);

watch(
  () => props.courses,
  (courses) => {
    if (selectedCourseId.value !== null && !courses.some((c) => c.courseId === selectedCourseId.value)) {
      selectedCourseId.value = null;
    }
  },
);

const visibleCourses = computed(() =>
  selectedCourseId.value === null
    ? props.courses
    : props.courses.filter((c) => c.courseId === selectedCourseId.value),
);

function showsPart(gradeCourse: StudentCourseGrades, part: StudentVisiblePart): boolean {
  const list = gradeCourse.visibleParts ?? DEFAULT_VISIBLE;
  return list.includes(part);
}

function hasAnyPartAverage(gradeCourse: StudentCourseGrades): boolean {
  const p = gradeCourse.partAverages;
  if (!p) return false;
  return (
    p.schularbeitenAverage !== null ||
    p.testsAverage !== null ||
    p.muendlichePruefungenAverage !== null ||
    p.customAverages.length > 0 ||
    p.participationScore !== null ||
    p.observationsScore !== null ||
    p.homeworkScore !== null
  );
}

function sortedAssessments(course: StudentCourseGrades): StudentAssessmentGrade[] {
  return [...course.assessments].sort(
    (a, b) => b.date.localeCompare(a.date) || b.assessmentId - a.assessmentId,
  );
}

function sortedObservations(course: StudentCourseGrades): StudentObservationGrade[] {
  return [...(course.observations ?? [])].sort(
    (a, b) => b.date.localeCompare(a.date) || b.observationId - a.observationId,
  );
}

function sortedHomework(course: StudentCourseGrades): StudentHomeworkGrade[] {
  return [...course.homework].sort(
    (a, b) => b.dueDate.localeCompare(a.dueDate) || b.roundId - a.roundId,
  );
}

function observationsTotal(observations: StudentObservationGrade[]): {
  points: number;
  max: number;
  percent: number;
} | null {
  if (observations.length === 0) return null;
  const points = observations.reduce((sum, o) => sum + o.points, 0);
  const max = observations.reduce((sum, o) => sum + o.maxPoints, 0);
  if (max <= 0) return null;
  return {
    points,
    max,
    percent: Math.round((points / max) * 100),
  };
}

function homeworkStats(homework: StudentHomeworkGrade[]): {
  totalCount: number;
  countedCount: number;
  points: number;
  max: number;
  percent: number | null;
  zeroCount: number;
} {
  const counted = homework.filter((hw) => hw.maxPoints > 0 && hw.points !== null);
  const points = counted.reduce((sum, hw) => sum + (hw.points ?? 0), 0);
  const max = counted.reduce((sum, hw) => sum + hw.maxPoints, 0);
  const zeroCount = counted.filter((hw) => hw.points === 0).length;
  return {
    totalCount: homework.length,
    countedCount: counted.length,
    points,
    max,
    percent: max > 0 ? Math.round((points / max) * 100) : null,
    zeroCount,
  };
}

function homeworkPointsBadgeClass(hw: StudentHomeworkGrade): string {
  if (hw.points === 0) return 'sm-badge-missing';
  if (hw.points !== null && hw.maxPoints > 0 && hw.points >= hw.maxPoints) return 'sm-badge-graded';
  return 'sm-badge-open';
}

function hasSummaryMetrics(gradeCourse: StudentCourseGrades): boolean {
  return (
    (showsPart(gradeCourse, 'arbeiten') && gradeCourse.assessments.length > 0) ||
    Boolean(gradeCourse.observations && gradeCourse.observations.length > 0) ||
    Boolean(gradeCourse.participation) ||
    gradeCourse.homework.length > 0
  );
}
</script>

<template>
  <div v-if="error" class="sm-alert sm-alert-error">{{ error }}</div>

  <div v-if="loading" class="sm-card sm-muted">Lade Noten …</div>

  <div v-else-if="courses.length === 0" class="sm-card sm-muted">
    Für dich liegen noch keine Noten vor.
  </div>

  <template v-else>
    <div v-if="courses.length > 1" class="sm-card sm-sg-filter-bar">
      <button
        type="button"
        class="sm-btn sm-btn-sm"
        :class="{ 'sm-btn-primary': selectedCourseId === null }"
        @click="selectedCourseId = null"
      >
        Alle Fächer ({{ courses.length }})
      </button>
      <button
        v-for="c in courses"
        :key="c.courseId"
        type="button"
        class="sm-btn sm-btn-sm"
        :class="{ 'sm-btn-primary': selectedCourseId === c.courseId }"
        @click="selectedCourseId = c.courseId"
      >
        {{ c.subject }}
        <template v-if="c.finalGrade"> · {{ c.finalGrade.grade }}</template>
        <template v-else-if="c.suggestedGrade !== null && c.suggestedGrade !== undefined"> · ~{{ c.suggestedGrade }}</template>
      </button>
    </div>

    <div v-for="gradeCourse in visibleCourses" :key="gradeCourse.courseId" class="sm-card">
      <div class="sm-row-between" style="margin-bottom: 10px; flex-wrap: wrap; gap: 8px">
        <div>
          <h3 style="margin: 0; font-size: 17px">
            {{ gradeCourse.className }} · {{ gradeCourse.subject }}
          </h3>
          <div class="sm-muted" style="font-size: 13px">Schuljahr {{ gradeCourse.schoolYear }}</div>
        </div>
        <div class="sm-flex-gap" style="flex-wrap: wrap">
          <span
            v-for="snap in gradeCourse.snapshots ?? []"
            :key="snap.id"
            class="sm-badge sm-badge-submitted"
            style="font-size: 13px; padding: 5px 10px"
          >
            {{ snap.title }} ({{ formatDateDe(snap.cutoffDate) }}):
            {{ snap.grade }} · {{ gradeLabel(snap.grade) }}
          </span>
          <span
            v-if="gradeCourse.suggestedGrade !== null && gradeCourse.suggestedGrade !== undefined"
            class="sm-badge sm-badge-open"
            style="font-size: 13px; padding: 5px 10px"
          >
            Aktueller Stand: {{ gradeCourse.suggestedGrade }} · {{ gradeLabel(gradeCourse.suggestedGrade) }}
          </span>
          <span
            v-if="gradeCourse.finalGrade"
            class="sm-badge sm-badge-graded"
            style="font-size: 14px; padding: 6px 12px"
          >
            Endnote {{ gradeCourse.finalGrade.semester }}. Halbjahr:
            {{ gradeCourse.finalGrade.grade }} · {{ gradeLabel(gradeCourse.finalGrade.grade) }}
          </span>
        </div>
      </div>

      <!-- Kompakte Bereichs-Übersicht -->
      <div v-if="hasSummaryMetrics(gradeCourse)" class="sm-sg-metrics">
        <div v-if="showsPart(gradeCourse, 'arbeiten') && gradeCourse.assessments.length > 0" class="sm-sg-metric">
          <span class="sm-sg-metric-label">Arbeiten</span>
          <strong>{{ gradeCourse.assessments.length }}</strong>
        </div>

        <div v-if="gradeCourse.observations && gradeCourse.observations.length > 0" class="sm-sg-metric">
          <span class="sm-sg-metric-label">Überprüfungen</span>
          <strong>{{ gradeCourse.observations.length }}</strong>
          <template v-if="observationsTotal(gradeCourse.observations)">
            <span class="sm-muted">
              ({{ formatNumber(observationsTotal(gradeCourse.observations)!.points, 2) }}/{{ formatNumber(observationsTotal(gradeCourse.observations)!.max, 2) }} P. · {{ observationsTotal(gradeCourse.observations)!.percent }} %)
            </span>
          </template>
        </div>

        <div v-if="gradeCourse.participation" class="sm-sg-metric">
          <span class="sm-sg-metric-label">Mitarbeit</span>
          <strong>{{ gradeCourse.participation.plus }}×</strong> + ·
          <strong>{{ gradeCourse.participation.tilde }}×</strong> ~ ·
          <strong>{{ gradeCourse.participation.minus }}×</strong> −
          <span
            v-if="gradeCourse.participation.score !== null"
            class="sm-badge sm-badge-open"
            style="margin-left: 4px"
          >
            Score: {{ formatNumber(gradeCourse.participation.score, 2) }}
          </span>
        </div>

        <div v-if="gradeCourse.homework.length > 0" class="sm-sg-metric">
          <span class="sm-sg-metric-label">Hausübungen</span>
          <strong>{{ gradeCourse.homework.length }}</strong>
          <template v-if="homeworkStats(gradeCourse.homework).percent !== null">
            <span class="sm-muted">
              ({{ formatNumber(homeworkStats(gradeCourse.homework).points, 2) }}/{{ formatNumber(homeworkStats(gradeCourse.homework).max, 2) }} P. · {{ homeworkStats(gradeCourse.homework).percent }} %)
            </span>
          </template>
          <span
            v-if="homeworkStats(gradeCourse.homework).zeroCount > 0"
            class="sm-badge sm-badge-missing"
            style="margin-left: 4px"
          >
            {{ homeworkStats(gradeCourse.homework).zeroCount }}× 0 P.
          </span>
        </div>
      </div>

      <div
        v-if="hasAnyPartAverage(gradeCourse)"
        class="sm-flex-gap"
        style="margin-bottom: 12px; padding: 8px 10px; border-radius: 6px; background: var(--sm-bg-hover); font-size: 13px; flex-wrap: wrap"
      >
        <strong style="margin-right: 4px">Teilnoten:</strong>
        <span v-if="gradeCourse.partAverages?.schularbeitenAverage !== null && gradeCourse.partAverages?.schularbeitenAverage !== undefined">
          SA Ø <strong>{{ formatNumber(gradeCourse.partAverages.schularbeitenAverage, 2) }}</strong>
        </span>
        <span v-if="gradeCourse.partAverages?.testsAverage !== null && gradeCourse.partAverages?.testsAverage !== undefined">
          Test Ø <strong>{{ formatNumber(gradeCourse.partAverages.testsAverage, 2) }}</strong>
        </span>
        <span v-if="gradeCourse.partAverages?.muendlichePruefungenAverage !== null && gradeCourse.partAverages?.muendlichePruefungenAverage !== undefined">
          Mündl. Ø <strong>{{ formatNumber(gradeCourse.partAverages.muendlichePruefungenAverage, 2) }}</strong>
        </span>
        <span v-for="custom in gradeCourse.partAverages?.customAverages ?? []" :key="custom.typeKey">
          {{ custom.label }} Ø <strong>{{ formatNumber(custom.average, 2) }}</strong>
        </span>
        <span v-if="gradeCourse.partAverages?.participationScore !== null && gradeCourse.partAverages?.participationScore !== undefined">
          Mitarbeit <strong>{{ formatNumber(gradeCourse.partAverages.participationScore, 2) }}</strong>
        </span>
        <span v-if="gradeCourse.partAverages?.observationsScore !== null && gradeCourse.partAverages?.observationsScore !== undefined">
          Überprüfungen <strong>{{ gradeCourse.partAverages.observationsScore }}</strong>
        </span>
        <span v-if="gradeCourse.partAverages?.homeworkScore !== null && gradeCourse.partAverages?.homeworkScore !== undefined">
          Hausübungen <strong>{{ gradeCourse.partAverages.homeworkScore }}</strong>
        </span>
      </div>

      <div v-if="(gradeCourse.visibleParts ?? DEFAULT_VISIBLE).length === 0" class="sm-muted" style="font-size: 13px">
        Die Einsicht in Teilnoten ist für diesen Unterricht derzeit nicht freigegeben.
      </div>

      <!-- Arbeiten -->
      <template v-if="showsPart(gradeCourse, 'arbeiten')">
        <div v-if="gradeCourse.assessments.length === 0" class="sm-muted" style="font-size: 13px">
          Noch keine bewerteten Schularbeiten oder Tests in diesem Unterricht.
        </div>
        <details v-else class="sm-sg-details" :open="gradeCourse.assessments.length <= 8">
          <summary class="sm-sg-summary">
            <span>Schularbeiten, Tests &amp; Prüfungen ({{ gradeCourse.assessments.length }})</span>
          </summary>
          <div class="sm-table-wrap" style="margin-top: 8px">
            <table class="sm-table">
              <thead>
                <tr>
                  <th>Arbeit</th>
                  <th style="width: 130px">Art</th>
                  <th style="width: 110px">Datum</th>
                  <th style="width: 130px">Punkte</th>
                  <th style="width: 150px">Note</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="grade in sortedAssessments(gradeCourse)" :key="grade.assessmentId">
                  <td style="font-weight: 600">
                    {{ grade.title }}
                    <div v-if="grade.repeatOfTitle" class="sm-muted" style="font-size: 11px; font-weight: 400">
                      Wiederholung von „{{ grade.repeatOfTitle }}“ (bessere Note zählt)
                    </div>
                  </td>
                  <td>
                    <span class="sm-badge" :class="assessmentBadgeClass(grade.type)">
                      {{ grade.typeLabel ?? assessmentTypeLabel(grade.type) }}
                    </span>
                  </td>
                  <td>{{ formatDateDe(grade.date) }}</td>
                  <td>
                    <span v-if="grade.isAbsent" class="sm-badge sm-badge-missing">Entschuldigt</span>
                    <span v-else-if="grade.points === null" class="sm-muted">–</span>
                    <span v-else>{{ formatNumber(grade.points, 2) }} / {{ formatNumber(grade.maxPoints, 2) }}</span>
                  </td>
                  <td>
                    <span
                      v-if="grade.grade !== null"
                      class="sm-badge"
                      :class="gradeBadgeClass(grade.grade)"
                      :title="gradeLabel(grade.grade)"
                    >
                      {{ grade.grade }} · {{ gradeLabel(grade.grade) }}
                    </span>
                    <span v-else class="sm-muted">–</span>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </details>
      </template>

      <!-- Überprüfungen (standardmäßig eingeklappt) -->
      <details v-if="gradeCourse.observations && gradeCourse.observations.length > 0" class="sm-sg-details">
        <summary class="sm-sg-summary">
          <span>Überprüfungen ({{ gradeCourse.observations.length }})</span>
          <span v-if="observationsTotal(gradeCourse.observations)" class="sm-muted" style="font-size: 13px; font-weight: 400">
            {{ formatNumber(observationsTotal(gradeCourse.observations)!.points, 2) }} / {{ formatNumber(observationsTotal(gradeCourse.observations)!.max, 2) }} Punkte ({{ observationsTotal(gradeCourse.observations)!.percent }} %)
          </span>
        </summary>
        <div class="sm-table-wrap" style="margin-top: 8px">
          <table class="sm-table">
            <thead>
              <tr>
                <th>Überprüfung</th>
                <th style="width: 110px">Datum</th>
                <th style="width: 140px">Punkte</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="obs in sortedObservations(gradeCourse)" :key="obs.observationId">
                <td style="font-weight: 600">{{ obs.title }}</td>
                <td>{{ formatDateDe(obs.date) }}</td>
                <td>{{ formatNumber(obs.points, 2) }} / {{ formatNumber(obs.maxPoints, 2) }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </details>

      <!-- Bewertete Hausübungen (standardmäßig eingeklappt) -->
      <details v-if="gradeCourse.homework.length > 0" class="sm-sg-details">
        <summary class="sm-sg-summary">
          <span>Bewertete Hausübungen ({{ gradeCourse.homework.length }})</span>
          <span class="sm-flex-gap" style="font-size: 13px; font-weight: 400">
            <span v-if="homeworkStats(gradeCourse.homework).percent !== null" class="sm-muted">
              {{ formatNumber(homeworkStats(gradeCourse.homework).points, 2) }} / {{ formatNumber(homeworkStats(gradeCourse.homework).max, 2) }} Punkte
              ({{ homeworkStats(gradeCourse.homework).percent }} %)
            </span>
            <span v-if="homeworkStats(gradeCourse.homework).zeroCount > 0" class="sm-badge sm-badge-missing">
              {{ homeworkStats(gradeCourse.homework).zeroCount }}× 0 P.
            </span>
          </span>
        </summary>
        <div class="sm-table-wrap" style="margin-top: 8px">
          <table class="sm-table">
            <thead>
              <tr>
                <th>Hausübung</th>
                <th style="width: 110px">Frist</th>
                <th style="width: 130px">Punkte</th>
                <th>Kommentar</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="hw in sortedHomework(gradeCourse)" :key="hw.roundId">
                <td style="font-weight: 600">{{ hw.title }}</td>
                <td>{{ formatDateDe(hw.dueDate) }}</td>
                <td>
                  <span
                    v-if="hw.maxPoints > 0 && hw.points !== null"
                    class="sm-badge"
                    :class="homeworkPointsBadgeClass(hw)"
                  >
                    {{ formatNumber(hw.points, 2) }} / {{ formatNumber(hw.maxPoints, 2) }}
                  </span>
                  <span v-else class="sm-muted">Ohne Punkte</span>
                </td>
                <td style="white-space: pre-line">{{ hw.comment ?? '–' }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </details>
    </div>
  </template>
</template>

<style scoped>
.sm-sg-filter-bar {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  padding: 10px 14px;
}

.sm-sg-metrics {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin-bottom: 12px;
}

.sm-sg-metric {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 6px 10px;
  border-radius: 6px;
  border: 1px solid var(--sm-border, #e5e7eb);
  background: var(--sm-bg-hover, #f5f5f5);
  font-size: 13px;
}

.sm-sg-metric-label {
  color: var(--sm-text-muted, #666);
}

.sm-sg-details {
  margin-top: 10px;
  border-top: 1px solid var(--sm-border, #e5e7eb);
  padding-top: 10px;
}

.sm-sg-summary {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 8px;
  cursor: pointer;
  font-weight: 600;
  font-size: 14px;
  user-select: none;
}
</style>
