<script setup lang="ts">
// Modal "Notenarten in <Kurs>": legt fest, welche Bereiche der Kurs verwendet.
import { ref } from 'vue';
import { api } from '../../api/client';
import type { Course, CustomGradeTypeTemplate, GradeType } from '../../types';
import GradeTypePicker from './GradeTypePicker.vue';

const emit = defineEmits<{
  (e: 'saved', course: Course): void;
}>();

const show = ref(false);
const saving = ref(false);
const error = ref<string | null>(null);
const course = ref<Course | null>(null);
const gradeTypes = ref<GradeType[]>([]);
const customTemplates = ref<CustomGradeTypeTemplate[]>([]);
const selectedCustom = ref<string[]>([]);

async function open(selectedCourse: Course) {
  course.value = selectedCourse;
  gradeTypes.value = [...selectedCourse.gradeTypes];
  selectedCustom.value = [];
  customTemplates.value = [];
  error.value = null;
  show.value = true;
  try {
    const res = await api.getCustomGradeTypes();
    customTemplates.value = res.templates;
    // Bereits zugewiesene eigene Notenarten vorauswählen (nur vorhandene Vorlagen).
    const available = new Set(res.templates.map((t) => t.id));
    selectedCustom.value = selectedCourse.customGradeTypes.filter((ct) => available.has(ct.typeKey)).map((ct) => ct.typeKey);
  } catch {
    // Ohne Vorlagen-Liste bleibt der Abschnitt leer; System-Notenarten bleiben editierbar.
    customTemplates.value = [];
  }
}

async function save() {
  if (!course.value) return;
  saving.value = true;
  error.value = null;
  try {
    const res = await api.updateCourseGradeTypes(course.value.id, gradeTypes.value, selectedCustom.value);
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
      <div v-if="customTemplates.length > 0" class="sm-field">
        <label>Eigene Notenarten (Lehrkraft-Vorlagen)</label>
        <div class="sm-flex-gap" style="flex-wrap: wrap; gap: 6px 18px">
          <label
            v-for="template in customTemplates"
            :key="template.id"
            style="display: inline-flex; align-items: center; gap: 6px; margin: 0; font-weight: normal; cursor: pointer"
          >
            <input v-model="selectedCustom" type="checkbox" :value="template.id" />
            {{ template.label }} ({{ template.weight }} %)
          </label>
        </div>
        <p class="sm-muted" style="font-size: 12px; margin: 6px 0 0">
          Beim Speichern wird die Vorlage als Snapshot kopiert (Label + Gewichtung); die Gewichtung je Art passt du
          danach im Noten-Tab an.
        </p>
      </div>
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
