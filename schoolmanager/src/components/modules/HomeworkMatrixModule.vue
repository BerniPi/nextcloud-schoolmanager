<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { api } from '../../api/client';
import { formatDateDe } from '../../utils/grades';
import type {
  HomeworkMatrix,
  HomeworkMatrixCell,
  HomeworkMatrixRound,
  HomeworkMatrixStudent,
} from '../../types';

const props = defineProps<{
  courseId: number;
  refreshKey?: number;
}>();

const emit = defineEmits<{
  openRound: [roundId: number, studentUid?: string];
}>();

const loading = ref(false);
const error = ref<string | null>(null);
const matrix = ref<HomeworkMatrix | null>(null);
const sortBy = ref<'missing' | 'name'>('missing');
const filterMode = ref<'all' | 'missingOnly'>('all');
const search = ref('');

watch(
  () => [props.courseId, props.refreshKey] as const,
  () => {
    void loadMatrix();
  },
  { immediate: true },
);

async function loadMatrix() {
  loading.value = true;
  error.value = null;
  try {
    matrix.value = await api.getHomeworkMatrix(props.courseId);
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Hausübungs-Übersicht konnte nicht geladen werden.';
    matrix.value = null;
  } finally {
    loading.value = false;
  }
}

const studentsWithMissingCount = computed(() => {
  if (!matrix.value) return 0;
  return matrix.value.students.filter((s) => s.missingCount > 0).length;
});

const hasAnyPointsRound = computed(() => {
  if (!matrix.value) return false;
  return matrix.value.rounds.some((r) => r.maxPoints > 0);
});

const visibleStudents = computed<HomeworkMatrixStudent[]>(() => {
  if (!matrix.value) return [];
  const q = search.value.trim().toLowerCase();
  let list = matrix.value.students.filter((s) => {
    if (filterMode.value === 'missingOnly' && s.missingCount === 0) return false;
    if (q && !s.displayName.toLowerCase().includes(q)) return false;
    return true;
  });

  if (sortBy.value === 'missing') {
    list = [...list].sort((a, b) => {
      if (b.missingCount !== a.missingCount) return b.missingCount - a.missingCount;
      return a.displayName.localeCompare(b.displayName, 'de');
    });
  } else {
    list = [...list].sort((a, b) => a.displayName.localeCompare(b.displayName, 'de'));
  }
  return list;
});

function shortDate(iso: string): string {
  const parts = iso.split('-');
  if (parts.length !== 3) return iso;
  return `${parts[2]}.${parts[1]}.`;
}

function cellLabel(cell: HomeworkMatrixCell | undefined): string {
  if (!cell) return '–';
  if (cell.status === 'missing') {
    return cell.grade === 0 && cell.maxPoints > 0 ? `0/${cell.maxPoints}` : '✗';
  }
  if (cell.status === 'graded' && cell.grade !== null) {
    return `${cell.grade}/${cell.maxPoints}`;
  }
  if (cell.status === 'checked') return '✓';
  if (cell.status === 'late') return 'Versp.';
  if (cell.status === 'submitted') return 'Abg.';
  return '–';
}

function cellClass(cell: HomeworkMatrixCell | undefined): string {
  if (!cell) return 'sm-hw-cell-open';
  if (cell.status === 'missing') return 'sm-hw-cell-missing';
  if (cell.status === 'checked') return 'sm-hw-cell-checked';
  if (cell.status === 'late') return 'sm-hw-cell-late';
  if (cell.status === 'submitted') return 'sm-hw-cell-submitted';
  if (cell.status === 'graded' && cell.grade !== null) {
    if (cell.grade === 0) return 'sm-hw-cell-graded-zero';
    if (cell.maxPoints > 0 && cell.grade >= cell.maxPoints) return 'sm-hw-cell-graded-full';
    return 'sm-hw-cell-graded-part';
  }
  return 'sm-hw-cell-open';
}

function cellTitle(round: HomeworkMatrixRound, cell: HomeworkMatrixCell | undefined): string {
  const header = `${round.title} (Frist ${formatDateDe(round.dueDate)})`;
  if (!cell) return header;
  if (cell.status === 'missing') return `${header}: Fehlt / nicht abgegeben`;
  if (cell.status === 'graded' && cell.grade !== null) {
    return `${header}: ${cell.grade}/${cell.maxPoints} Punkte${cell.isLate ? ' (verspätet)' : ''}`;
  }
  if (cell.status === 'checked') return `${header}: Geprüft`;
  if (cell.status === 'late') return `${header}: Verspätet abgegeben (unbewertet)`;
  if (cell.status === 'submitted') return `${header}: Abgegeben (unbewertet)`;
  return `${header}: Offen`;
}
</script>

<template>
  <div class="sm-card">
    <div v-if="error" class="sm-alert sm-alert-error">{{ error }}</div>

    <div class="sm-row-between" style="margin-bottom: 10px">
      <div class="sm-flex-gap">
        <div class="sm-segmented" role="group" aria-label="Sortierung">
          <button
            type="button"
            class="sm-segmented-btn"
            :class="{ active: sortBy === 'missing' }"
            @click="sortBy = 'missing'"
          >
            Meiste fehlend zuerst
          </button>
          <button
            type="button"
            class="sm-segmented-btn"
            :class="{ active: sortBy === 'name' }"
            @click="sortBy = 'name'"
          >
            Name A–Z
          </button>
        </div>

        <div class="sm-segmented" role="group" aria-label="Filter">
          <button
            type="button"
            class="sm-segmented-btn"
            :class="{ active: filterMode === 'all' }"
            @click="filterMode = 'all'"
          >
            Alle ({{ matrix?.students.length ?? 0 }})
          </button>
          <button
            type="button"
            class="sm-segmented-btn"
            :class="{ active: filterMode === 'missingOnly' }"
            @click="filterMode = 'missingOnly'"
          >
            Mit fehlenden HÜ ({{ studentsWithMissingCount }})
          </button>
        </div>
      </div>

      <input
        v-model="search"
        type="search"
        class="sm-input"
        style="width: 220px"
        placeholder="Schüler suchen …"
      />
    </div>

    <div v-if="loading" class="sm-muted">Lade Übersichtstabelle …</div>
    <div v-else-if="!matrix || matrix.rounds.length === 0" class="sm-muted">
      Noch keine Hausübungen vorhanden.
    </div>
    <template v-else>
      <div class="sm-sheet-wrap">
        <table class="sm-sheet">
          <thead>
            <tr>
              <th class="sm-sheet-sticky-col">Schüler</th>
              <th style="text-align: center; width: 68px">Fehlt</th>
              <th style="text-align: center; width: 68px">Abg.</th>
              <th v-if="hasAnyPointsRound" style="text-align: center; width: 76px">Punkte</th>
              <th
                v-for="round in matrix.rounds"
                :key="round.id"
                style="min-width: 92px; max-width: 140px; cursor: pointer"
                :title="`${round.title} · Frist ${formatDateDe(round.dueDate)} – Klick öffnet Hausübung`"
                @click="emit('openRound', round.id)"
              >
                <div style="overflow: hidden; text-overflow: ellipsis; white-space: nowrap; max-width: 130px">
                  {{ round.title }}
                </div>
                <div class="sm-muted" style="font-size: 11px; font-weight: 400">
                  {{ shortDate(round.dueDate) }}
                  <span v-if="round.maxPoints > 0">· {{ round.maxPoints }}P</span>
                </div>
              </th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="visibleStudents.length === 0">
              <td :colspan="4 + matrix.rounds.length" class="sm-muted" style="text-align: center; padding: 18px">
                Keine passenden Schüler gefunden.
              </td>
            </tr>
            <tr v-for="st in visibleStudents" :key="st.studentUid">
              <td class="sm-sheet-sticky-col">{{ st.displayName }}</td>
              <td style="text-align: center">
                <span
                  v-if="st.missingCount > 0"
                  class="sm-badge"
                  :class="st.missingCount >= 3 ? 'sm-badge-missing' : 'sm-badge-late'"
                >
                  {{ st.missingCount }}
                </span>
                <span v-else class="sm-muted">0</span>
              </td>
              <td style="text-align: center" class="sm-muted">
                {{ st.submittedCount }}/{{ matrix.rounds.length }}
              </td>
              <td v-if="hasAnyPointsRound" style="text-align: center" class="sm-muted">
                <template v-if="st.pointsPossible > 0">{{ st.pointsEarned }}/{{ st.pointsPossible }}</template>
                <template v-else>–</template>
              </td>
              <td v-for="round in matrix.rounds" :key="round.id" style="text-align: center">
                <button
                  type="button"
                  class="sm-hw-cell"
                  :class="cellClass(st.cells[String(round.id)])"
                  :title="cellTitle(round, st.cells[String(round.id)])"
                  @click="emit('openRound', round.id, st.studentUid)"
                >
                  {{ cellLabel(st.cells[String(round.id)]) }}
                </button>
              </td>
            </tr>
          </tbody>
          <tfoot>
            <tr>
              <td class="sm-sheet-sticky-col">Klasse ({{ matrix.students.length }})</td>
              <td style="text-align: center">
                {{ matrix.students.reduce((sum, s) => sum + s.missingCount, 0) }}
              </td>
              <td style="text-align: center">–</td>
              <td v-if="hasAnyPointsRound" style="text-align: center">–</td>
              <td v-for="round in matrix.rounds" :key="round.id" style="text-align: center" class="sm-muted">
                {{ round.submittedCount }} Abg.
                <span v-if="round.missingCount > 0" style="color: #912018"> · {{ round.missingCount }} ✗</span>
              </td>
            </tr>
          </tfoot>
        </table>
      </div>
      <div class="sm-muted" style="margin-top: 8px; font-size: 12px">
        Legende: <strong style="color: #912018">✗</strong> fehlt (Frist abgelaufen) ·
        <strong style="color: #14532d">✓ / volle Punkte</strong> ·
        <strong style="color: #8a4600">Versp. / Teilpunkte</strong> ·
        <strong style="color: #00507a">Abg.</strong> abgegeben (noch unbewertet) ·
        Klick auf eine Zelle öffnet direkt die Korrektur für diesen Schüler.
      </div>
    </template>
  </div>
</template>
