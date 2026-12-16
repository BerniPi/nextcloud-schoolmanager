<script setup lang="ts">
// Noten-Ansicht: eigene bewertete Arbeiten, zurückgegebene Hausübungen + Endnote je Kurs.
// Reines Presenter-Modul – das Laden der Daten bleibt in StudentHomeworkView,
// weil der Refresh an den visibilitychange-Workflow der Gesamtansicht gebunden ist.
import { assessmentBadgeClass, assessmentTypeLabel, formatDateDe, formatNumber, gradeBadgeClass, gradeLabel } from '../../utils/grades';
import type { StudentCourseGrades, StudentHomeworkGrade } from '../../types';

function homeworkTotal(homework: StudentHomeworkGrade[]): string | null {
  const counted = homework.filter((hw) => hw.maxPoints > 0 && hw.points !== null);
  if (counted.length === 0) return null;
  const points = counted.reduce((sum, hw) => sum + (hw.points ?? 0), 0);
  const max = counted.reduce((sum, hw) => sum + hw.maxPoints, 0);
  return `${formatNumber(points, 0)} / ${formatNumber(max, 0)} Punkte`;
}

const props = defineProps<{
  courses: StudentCourseGrades[];
  loading: boolean;
  error: string | null;
}>();
</script>

<template>
  <div v-if="error" class="sm-alert sm-alert-error">{{ error }}</div>

  <div v-if="loading" class="sm-card sm-muted">Lade Noten …</div>

  <div v-else-if="courses.length === 0" class="sm-card sm-muted">
    Für dich liegen noch keine Noten vor.
  </div>

  <div v-for="gradeCourse in courses" :key="gradeCourse.courseId" class="sm-card">
    <div class="sm-row-between" style="margin-bottom: 10px; flex-wrap: wrap; gap: 8px">
      <div>
        <h3 style="margin: 0; font-size: 17px">
          {{ gradeCourse.className }} · {{ gradeCourse.subject }}
        </h3>
        <div class="sm-muted" style="font-size: 13px">Schuljahr {{ gradeCourse.schoolYear }}</div>
      </div>
      <span
        v-if="gradeCourse.finalGrade"
        class="sm-badge sm-badge-graded"
        style="font-size: 14px; padding: 6px 12px"
      >
        Endnote {{ gradeCourse.finalGrade.semester }}. Halbjahr:
        {{ gradeCourse.finalGrade.grade }} · {{ gradeLabel(gradeCourse.finalGrade.grade) }}
      </span>
    </div>

    <div v-if="gradeCourse.assessments.length === 0" class="sm-muted" style="font-size: 13px">
      Noch keine bewerteten Schularbeiten oder Tests in diesem Unterricht.
    </div>
    <div v-else class="sm-table-wrap">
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
          <tr v-for="grade in gradeCourse.assessments" :key="grade.assessmentId">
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

    <template v-if="gradeCourse.homework.length > 0">
      <div class="sm-row-between" style="margin: 16px 0 8px">
        <h4 style="margin: 0; font-size: 15px">Bewertete Hausübungen</h4>
        <strong v-if="homeworkTotal(gradeCourse.homework)">{{ homeworkTotal(gradeCourse.homework) }}</strong>
      </div>
      <div class="sm-table-wrap">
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
            <tr v-for="hw in gradeCourse.homework" :key="hw.roundId">
              <td style="font-weight: 600">{{ hw.title }}</td>
              <td>{{ formatDateDe(hw.dueDate) }}</td>
              <td>
                <span v-if="hw.maxPoints > 0 && hw.points !== null">{{ hw.points }} / {{ hw.maxPoints }}</span>
                <span v-else class="sm-muted">Ohne Punkte</span>
              </td>
              <td style="white-space: pre-line">{{ hw.comment ?? '–' }}</td>
            </tr>
          </tbody>
        </table>
      </div>
    </template>
  </div>
</template>
