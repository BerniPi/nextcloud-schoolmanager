<script setup lang="ts">
// ---------------------------------------------------------------------------
// Modal "Schüler in <Kurs>": Teilnehmerliste ändern + speichern.
// Die Eltern-Komponente öffnet das Modal über open() (defineExpose); nach
// erfolgreichem Speichern wird das aktualisierte Kurs-Objekt über 'saved'
// gereicht (die Eltern-Komponente aktualisiert dann Kurse + Hausübungsliste).
// ---------------------------------------------------------------------------
import { ref } from 'vue';
import { api } from '../../api/client';
import type { ClassGroup, Course } from '../../types';
import StudentPicker from './StudentPicker.vue';

const props = defineProps<{
  groups: ClassGroup[];
}>();

const emit = defineEmits<{
  (e: 'saved', course: Course): void;
}>();

const show = ref(false);
const saving = ref(false);
const error = ref<string | null>(null);
const course = ref<Course | null>(null);
const selectedUids = ref<string[]>([]);
const initialGroupFilter = ref('all');

function open(selectedCourse: Course) {
  course.value = selectedCourse;
  selectedUids.value = [...(selectedCourse.studentUids ?? [])];
  initialGroupFilter.value = 'all';
  error.value = null;
  show.value = true;
}

async function save() {
  if (!course.value || selectedUids.value.length === 0) {
    error.value = 'Bitte mindestens einen Schüler auswählen.';
    return;
  }
  saving.value = true;
  error.value = null;
  try {
    const res = await api.updateCourseStudents(course.value.id, selectedUids.value);
    show.value = false;
    emit('saved', res.course);
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Schülerliste konnte nicht gespeichert werden.';
  } finally {
    saving.value = false;
  }
}

defineExpose({ open });
</script>

<template>
  <div v-if="show && course" class="sm-modal-backdrop" @click.self="show = false">
    <div class="sm-modal" style="max-width: 620px">
      <h2>Schüler in {{ course.groupDisplayName }} · {{ course.subject }}</h2>

      <div v-if="error" class="sm-alert sm-alert-error" style="margin-bottom: 12px; padding: 8px 10px; font-size: 13px">
        {{ error }}
      </div>

      <div class="sm-field">
        <label>Schülerliste ({{ selectedUids.length }} ausgewählt)</label>
        <StudentPicker
          :groups="groups"
          v-model:selected-uids="selectedUids"
          :initial-group-filter="initialGroupFilter"
          prompt-text=""
          empty-text="Keine Schüler in dieser Auswahl gefunden."
          :list-max-height="260"
        />
      </div>

      <div class="sm-flex-gap" style="justify-content: flex-end; margin-top: 16px">
        <button type="button" class="sm-btn" @click="show = false">Abbrechen</button>
        <button
          type="button"
          class="sm-btn sm-btn-primary"
          :disabled="saving || selectedUids.length === 0"
          @click="save"
        >
          {{ saving ? 'Speichern …' : 'Schülerliste speichern' }}
        </button>
      </div>
    </div>
  </div>
</template>
