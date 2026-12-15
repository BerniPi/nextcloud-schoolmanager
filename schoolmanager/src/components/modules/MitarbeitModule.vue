<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import { api } from '../../api/client';
import { formatDateDe, formatNumber, participationLabel } from '../../utils/grades';
import { createSaveQueue } from '../../utils/save-queue';
import SaveStatus from './SaveStatus.vue';
import type { Course, ParticipationValue, ParticipationWeek } from '../../types';

const props = defineProps<{
  course: Course;
}>();

const loading = ref(false);
const error = ref<string | null>(null);
const queue = createSaveQueue();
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
  // Noch laufende Eingaben gehören zur bisherigen Woche.
  await queue.idle();
  queue.reset();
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

/**
 * Wert, der je Schüler noch auf das Speichern wartet. Ein zweiter Klick auf denselben
 * Wert (z. B. Doppelklick) würde serverseitig die Toggle-Regel auslösen und den
 * Eintrag sofort wieder löschen – er wird deshalb ignoriert.
 */
const pendingValues = new Map<string, ParticipationValue>();

function setValue(studentUid: string, value: ParticipationValue) {
  if (pendingValues.get(studentUid) === value) return;
  pendingValues.set(studentUid, value);
  save(studentUid, value, false);
}

function commentChanged(studentUid: string): boolean {
  const row = week.value?.students.find((s) => s.studentUid === studentUid);
  return !!row && (commentDrafts[studentUid] ?? '').trim() !== (row.comment ?? '');
}

/** Ohne Mitarbeitswert gibt es keinen Eintrag; der Kommentar geht dann mit dem Wert mit. */
function saveComment(studentUid: string) {
  const row = week.value?.students.find((s) => s.studentUid === studentUid);
  if (!row || row.value === null || !commentChanged(studentUid)) return;
  save(studentUid, row.value, true);
}

function save(studentUid: string, value: ParticipationValue, commentOnly: boolean) {
  const courseId = props.course.id;
  const date = focusDate.value;
  void queue.enqueue(studentUid, async () => {
    const row = week.value?.students.find((s) => s.studentUid === studentUid);
    if (commentOnly && (!row?.value || !commentChanged(studentUid))) return;
    const comment = commentDrafts[studentUid] ?? '';
    try {
      const res = await api.setParticipation(courseId, {
        studentUid,
        date,
        value: commentOnly ? row!.value : value,
        comment,
        commentOnly,
      });
      week.value = res;
      const saved = res.students.find((s) => s.studentUid === studentUid);
      if (saved?.value && commentDrafts[studentUid] === comment) commentDrafts[studentUid] = saved.comment ?? '';
    } catch (e) {
      throw new Error(`${row?.displayName ?? studentUid}: ${e instanceof Error ? e.message : 'Mitarbeit konnte nicht gespeichert werden.'}`);
    } finally {
      if (!commentOnly && pendingValues.get(studentUid) === value) pendingValues.delete(studentUid);
    }
  });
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
            Unterrichts-Summe:
            <strong>{{ week.totals.plus }}×</strong> Plus ·
            <strong>{{ week.totals.tilde }}</strong> Neutral ·
            <strong>{{ week.totals.minus }}</strong> Minus
            <span v-if="week.courseScore !== null"> · Mitarbeit-Score: <strong>{{ formatNumber(week.courseScore, 2) }}</strong></span>
          </div>
        </div>

        <SaveStatus :queue="queue" />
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
                  Keine Schüler in diesem Unterricht.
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
                      @click="setValue(st.studentUid, val)"
                    >
                      {{ participationLabel(val) }}
                    </button>
                  </div>
                </td>
                <td style="min-width: 220px">
                  <input
                    v-model="commentDrafts[st.studentUid]"
                    type="text"
                    class="sm-input"
                    placeholder="Kommentar …"
                    maxlength="512"
                    @keydown.enter.prevent="saveComment(st.studentUid)"
                    @blur="saveComment(st.studentUid)"
                  />
                  <div v-if="st.value === null && commentChanged(st.studentUid)" class="sm-muted" style="font-size: 12px">
                    Wird zusammen mit + / ~ / − gespeichert.
                  </div>
                </td>
                <td class="sm-muted">
                  {{ st.totals.plus }}× + · {{ st.totals.tilde }}× ~ · {{ st.totals.minus }}× −
                </td>
                <td>
                  <span
                    v-if="st.score !== null"
                    class="sm-badge"
                    :class="st.score <= 2.5 ? 'sm-badge-graded' : st.score <= 3.5 ? 'sm-badge-open' : 'sm-badge-missing'"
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
