<script setup lang="ts">
// ---------------------------------------------------------------------------
// Gemeinsamer Schüler-Picker (Klassen-Tabs + Suche + Auswahl) für die
// Kurs-Modals. Die Auswahl wird per v-model:selectedUids gereicht;
// Gruppenfilter + Suche sind intern und starten bei jedem Mount mit
// initialGroupFilter (die Modals werden pro Öffnung neu gemountet).
// ---------------------------------------------------------------------------
import { computed, ref } from 'vue';
import type { ClassGroup, StudentOption } from '../../types';

type PickerStudent = StudentOption & { groupNames: string[] };

const props = defineProps<{
  groups: ClassGroup[];
  selectedUids: string[];
  initialGroupFilter: string;
  promptText: string;
  emptyText: string;
  listMaxHeight?: number;
}>();

const emit = defineEmits<{
  (e: 'update:selectedUids', uids: string[]): void;
  (e: 'groupChange', groupId: string): void;
}>();

const groupFilter = ref(props.initialGroupFilter);
const search = ref('');

const allStudentsMap = computed(() => {
  const map = new Map<string, PickerStudent>();
  for (const g of props.groups) {
    for (const s of g.students) {
      const existing = map.get(s.uid);
      if (existing) {
        if (!existing.groupNames.includes(g.displayName)) {
          existing.groupNames.push(g.displayName);
        }
      } else {
        map.set(s.uid, { ...s, groupNames: [g.displayName] });
      }
    }
  }
  return map;
});

const visibleStudents = computed(() => {
  const q = search.value.trim().toLowerCase();
  if (groupFilter.value === '' && q === '') {
    return [];
  }

  let list: PickerStudent[] = [];
  if (groupFilter.value === 'all' || (groupFilter.value === '' && q !== '')) {
    list = Array.from(allStudentsMap.value.values());
  } else {
    const group = props.groups.find((g) => g.id === groupFilter.value);
    if (group) {
      list = group.students.map((s) => allStudentsMap.value.get(s.uid) ?? { ...s, groupNames: [group.displayName] });
    }
  }

  if (q !== '') {
    list = list.filter(
      (s) => s.displayName.toLowerCase().includes(q) || s.uid.toLowerCase().includes(q),
    );
  }
  return list.sort((a, b) => a.displayName.localeCompare(b.displayName, 'de'));
});

function isUidSelected(uid: string): boolean {
  return props.selectedUids.includes(uid);
}

function toggleUid(uid: string) {
  if (isUidSelected(uid)) {
    emit('update:selectedUids', props.selectedUids.filter((u) => u !== uid));
  } else {
    emit('update:selectedUids', [...props.selectedUids, uid]);
  }
}

function selectAllVisible() {
  const set = new Set(props.selectedUids);
  for (const s of visibleStudents.value) {
    set.add(s.uid);
  }
  emit('update:selectedUids', Array.from(set));
}

function deselectAllVisible() {
  const visibleSet = new Set(visibleStudents.value.map((s) => s.uid));
  emit('update:selectedUids', props.selectedUids.filter((u) => !visibleSet.has(u)));
}

function chooseGroupFilter(groupId: string) {
  groupFilter.value = groupId;
  emit('groupChange', groupId);
}
</script>

<template>
  <div class="sm-tabs" style="margin-bottom: 8px">
    <button
      type="button"
      class="sm-tab"
      :class="{ active: groupFilter === 'all' }"
      @click="chooseGroupFilter('all')"
    >
      Alle Klassen
    </button>
    <button
      v-for="g in groups"
      :key="g.id"
      type="button"
      class="sm-tab"
      :class="{ active: groupFilter === g.id }"
      @click="chooseGroupFilter(g.id)"
    >
      {{ g.displayName }} ({{ g.studentCount }})
    </button>
  </div>

  <div class="sm-flex-gap" style="margin-bottom: 8px">
    <input
      v-model="search"
      type="search"
      class="sm-input"
      style="flex: 1"
      placeholder="Schüler suchen …"
    />
    <button type="button" class="sm-btn sm-btn-sm" @click="selectAllVisible">
      Alle auswählen
    </button>
    <button type="button" class="sm-btn sm-btn-sm" @click="deselectAllVisible">
      Auswahl aufheben
    </button>
  </div>

  <div
    :style="{
      maxHeight: `${listMaxHeight ?? 220}px`,
      overflowY: 'auto',
      border: '1px solid var(--sm-border-dark)',
      borderRadius: '8px',
      padding: '6px',
    }"
  >
    <div v-if="promptText && groupFilter === '' && search.trim() === ''" class="sm-muted" style="padding: 8px">
      {{ promptText }}
    </div>
    <div v-else-if="visibleStudents.length === 0" class="sm-muted" style="padding: 8px">
      {{ emptyText }}
    </div>
    <label
      v-for="st in visibleStudents"
      :key="st.uid"
      style="display: flex; align-items: center; gap: 8px; padding: 5px 6px; cursor: pointer; font-weight: 400; margin: 0"
    >
      <input
        type="checkbox"
        :checked="isUidSelected(st.uid)"
        @change="toggleUid(st.uid)"
      />
      <span style="flex: 1">{{ st.displayName }}</span>
      <span class="sm-muted">{{ st.groupNames.join(', ') }}</span>
    </label>
  </div>
</template>
