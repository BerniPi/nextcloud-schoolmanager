<script setup lang="ts">
// Modal "Notenarten in <Kurs>": legt fest, welche Bereiche der Kurs verwendet.
import { ref } from 'vue';
import { api } from '../../api/client';
import type { Course, GradeType } from '../../types';
import GradeTypePicker from './GradeTypePicker.vue';

const emit = defineEmits<{
  (e: 'saved', course: Course): void;
}>();

const show = ref(false);
const saving = ref(false);
const error = ref<string | null>(null);
const course = ref<Course | null>(null);
const gradeTypes = ref<GradeType[]>([]);

function open(selectedCourse: Course) {
  course.value = selectedCourse;
  gradeTypes.value = [...selectedCourse.gradeTypes];
  error.value = null;
  show.value = true;
}

async function save() {
  if (!course.value) return;
  saving.value = true;
  error.value = null;
  try {
    const res = await api.updateCourseGradeTypes(course.value.id, gradeTypes.value);
    show.value = false;
    emit('saved', res.course);
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Notenarten konnten nicht gespeichert werden.';
  } finally {
    saving.value = false;
  }
}

defineExpose({ open });
</script>

<template>
  <div v-if="show && course" class="sm-modal-backdrop" @click.self="show = false">
    <div class="sm-modal" style="max-width: 520px">
      <h2>Notenarten in {{ course.groupDisplayName }} · {{ course.subject }}</h2>
      <div v-if="error" class="sm-alert sm-alert-error">{{ error }}</div>
      <GradeTypePicker v-model="gradeTypes" />
      <p class="sm-muted" style="font-size: 13px">
        Nicht angehakte Arten werden ausgeblendet und zählen nicht für den Notenvorschlag. Vorhandene Einträge bleiben
        gespeichert und erscheinen wieder, sobald du die Art anhakst.
      </p>
      <div class="sm-flex-gap" style="justify-content: flex-end; margin-top: 16px">
        <button type="button" class="sm-btn" @click="show = false">Abbrechen</button>
        <button type="button" class="sm-btn sm-btn-primary" :disabled="saving || gradeTypes.length === 0" @click="save">
          {{ saving ? 'Speichern …' : 'Notenarten speichern' }}
        </button>
      </div>
    </div>
  </div>
</template>
