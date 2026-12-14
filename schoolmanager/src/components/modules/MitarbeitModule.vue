<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import { api } from '../../api/client';
import { formatDateDe, formatNumber, participationLabel } from '../../utils/grades';
import type { Course, ParticipationValue, ParticipationWeek } from '../../types';

const props = defineProps<{
  course: Course;
}>();

const loading = ref(false);
const savingUid = ref<string | null>(null);
const error = ref<string | null>(null);
const successMsg = ref<string | null>(null);
const week = ref<ParticipationWeek | null>(null);
const focusDate = ref<string>(todayIso());
const commentDrafts = reactive<Record<string, string>>({});

watch(
  () => props.course.id,
  () => {
    focusDate.value = todayIso();
    void loadWeek();
  },
  { immediate: true },
);

function todayIso(): string {
  const now = new Date();
  const y = now.getFullYear();
  const m = String(now.getMonth() + 1).padStart(2, '0');
  const d = String(now.getDate()).padStart(2, '0');
  return `${y}-${m}-${d}`;
}

function shiftFocusDate(days: number) {
  const base = new Date(`${focusDate.value}T12:00:00`);
  if (Number.isNaN(base.getTime())) return;
  base.setDate(base.getDate() + days);
  const y = base.getFullYear();
  const m = String(base.getMonth() + 1).padStart(2, '0');
  const d = String(base.getDate()).padStart(2, '0');
  focusDate.value = `${y}-${m}-${d}`;
  void loadWeek();
}

function goToCurrentWeek() {
  focusDate.value = todayIso();
  void loadWeek();
}

async function loadWeek() {
  loading.value = true;
  error.value = null;
  try {
    week.value = await api.getParticipation(props.course.id, focusDate.value);
    for (const st of week.value.students) {
      commentDrafts[st.studentUid] = st.comment ?? '';
    }
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Mitarbeit konnte nicht geladen werden.';
    week.value = null;
  } finally {
    loading.value = false;
  }
}

async function setValue(studentUid: string, value: ParticipationValue) {
  savingUid.value = studentUid;
  error.value = null;
  try {
    week.value = await api.setParticipation(props.course.id, {
      studentUid,
      date: focusDate.value,
      value,
      comment: commentDrafts[studentUid] ?? '',
    });
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Mitarbeit konnte nicht gespeichert werden.';
  } finally {
    savingUid.value = null;
  }
}

async function saveComment(studentUid: string) {
  const row = week.value?.students.find((s) => s.studentUid === studentUid);
  if (!row) return;
  if (row.value === null) {
    error.value = 'Bitte zuerst einen Mitarbeitswert (+ / ~ / −) setzen, bevor du einen Kommentar speicherst.';
    return;
  }
  savingUid.value = studentUid;
  error.value = null;
  try {
    week.value = await api.setParticipation(props.course.id, {
      studentUid,
      date: focusDate.value,
      value: row.value,
      comment: commentDrafts[studentUid] ?? '',
    });
    successMsg.value = `Kommentar für ${row.displayName} gespeichert.`;
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Kommentar konnte nicht gespeichert werden.';
  } finally {
    savingUid.value = null;
  }
}

function commentChanged(studentUid: string): boolean {
  const row = week.value?.students.find((s) => s.studentUid === studentUid);
  if (!row) return false;
  return (commentDrafts[studentUid] ?? '') !== (row.comment ?? '');
}

const weekRangeLabel = computed(() => {
  if (!week.value) return '';
  return `${formatDateDe(week.value.weekStart)} – ${formatDateDe(week.value.weekEnd)}`;
});

const currentWeekIsPast = computed(() => {
  if (!week.value || week.value.isCurrentWeek) return false;
  return week.value.weekEnd < todayIso();
});
</script>

<template>
  <div>
    <div v-if="error" class="sm-alert sm-alert-error">{{ error }}</div>
    <div v-if="successMsg" class="sm-alert sm-alert-success">{{ successMsg }}</div>

    <div class="sm-card">
      <div class="sm-row-between" style="margin-bottom: 10px">
        <div>
          <h3 style="margin: 0 0 4px; font-size: 17px">Mitarbeit diese Woche</h3>
          <div class="sm-muted">
            {{ weekRangeLabel || '…' }}
            <span v-if="week?.isCurrentWeek" class="sm-badge sm-badge-open" style="margin-left: 6px">Aktuelle Woche</span>
            <span v-else-if="currentWeekIsPast" class="sm-badge sm-badge-late" style="margin-left: 6px">Vergangene Woche</span>
          </div>
        </div>
        <div class="sm-flex-gap">
          <button type="button" class="sm-btn sm-btn-sm" @click="shiftFocusDate(-7)">← Vorwoche</button>
          <button type="button" class="sm-btn sm-btn-sm" @click="goToCurrentWeek">Aktuelle Woche</button>
          <button type="button" class="sm-btn sm-btn-sm" @click="shiftFocusDate(7)">Folgewoche →</button>
        </div>
      </div>

      <p class="sm-muted" style="margin: 0 0 12px; font-size: 13px">
        Erfassung der wöchentlichen Mitarbeit (+ / ~ / −). Erneutes Anklicken desselben Werts entfernt den Eintrag
        wieder. Mitarbeit-Score: 3,0 ist neutral, mehr Plus hebt die Note, mehr Minus senkt sie.
      </p>

      <div v-if="loading" class="sm-muted">Lade Mitarbeit …</div>
      <div v-else-if="!week" class="sm-muted">Keine Daten verfügbar.</div>

      <template v-else>
        <div class="sm-row-between" style="margin-bottom: 10px">
          <div class="sm-muted">
            Kurs-Summe:
            <strong>{{ week.totals.plus }}×</strong> Plus ·
            <strong>{{ week.totals.tilde }}</strong> Neutral ·
            <strong>{{ week.totals.minus }}</strong> Minus
            <span v-if="week.courseScore !== null"> · Mitarbeit-Score: <strong>{{ formatNumber(week.courseScore, 2) }}</strong></span>
          </div>
        </div>

        <div class="sm-table-wrap">
          <table class="sm-table">
            <thead>
              <tr>
                <th>Schüler</th>
                <th style="width: 150px">Diese Woche</th>
                <th>Kommentar</th>
                <th style="width: 170px">Summe (+/~/−)</th>
                <th style="width: 90px">Score</th>
              </tr>
            </thead>
            <tbody>
              <tr v-if="week.students.length === 0">
                <td colspan="5" class="sm-muted" style="text-align: center; padding: 18px">
                  Keine Schüler in diesem Kurs.
                </td>
              </tr>
              <tr v-for="st in week.students" :key="st.studentUid">
                <td style="font-weight: 600">{{ st.displayName }}</td>
                <td>
                  <div class="sm-grade-pills">
                    <button
                      v-for="val in (['plus', 'tilde', 'minus'] as ParticipationValue[])"
                      :key="val"
                      type="button"
                      class="sm-grade-pill"
                      :class="{ selected: st.value === val }"
                      :title="`Mitarbeit: ${participationLabel(val)}`"
                      :disabled="savingUid === st.studentUid"
                      @click="setValue(st.studentUid, val)"
                    >
                      {{ participationLabel(val) }}
                    </button>
                  </div>
                </td>
                <td style="min-width: 220px">
                  <div class="sm-flex-gap" style="flex-wrap: nowrap">
                    <input
                      v-model="commentDrafts[st.studentUid]"
                      type="text"
                      class="sm-input"
                      placeholder="Kommentar …"
                      maxlength="512"
                      @keydown.enter.prevent="saveComment(st.studentUid)"
                    />
                    <button
                      type="button"
                      class="sm-btn sm-btn-sm"
                      :disabled="st.value === null || !commentChanged(st.studentUid) || savingUid === st.studentUid"
                      @click="saveComment(st.studentUid)"
                    >
                      {{ savingUid === st.studentUid ? '…' : 'Speichern' }}
                    </button>
                  </div>
                </td>
                <td class="sm-muted">
                  {{ st.totals.plus }}× + · {{ st.totals.tilde }}× ~ · {{ st.totals.minus }}× −
                </td>
                <td>
                  <span
                    v-if="st.score !== null"
                    class="sm-badge"
                    :class="st.score >= 3.5 ? 'sm-badge-graded' : st.score >= 2.5 ? 'sm-badge-open' : 'sm-badge-missing'"
                    :title="`Mitarbeit-Score 1–5 (3,0 = neutral)`"
                  >
                    {{ formatNumber(st.score, 2) }}
                  </span>
                  <span v-else class="sm-muted">–</span>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </template>
    </div>
  </div>
</template>
