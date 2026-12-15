<script setup lang="ts">
// ---------------------------------------------------------------------------
// KI-Korrekturregeln-Modal (Kurs-Regeln + Lehrer-Standard-Regeln + Schul-Standard).
// Laedt die Standard-Regeln beim Oeffnen selbst; nach erfolgreichem Speichern
// wird das aktualisierte Kurs-Objekt an die Eltern-Komponente gereicht.
// ---------------------------------------------------------------------------
import { ref } from 'vue';
import { api } from '../../api/client';
import type { Course } from '../../types';

const emit = defineEmits<{
  (e: 'saved', course: Course): void;
}>();

const show = ref(false);
const loading = ref(false);
const saving = ref(false);
const error = ref<string | null>(null);
const course = ref<Course | null>(null);
const courseAiPromptDraft = ref('');
const teacherAiPromptDraft = ref('');
const schoolDefaultAiPrompt = ref('');

async function open(selectedCourse: Course) {
  course.value = selectedCourse;
  courseAiPromptDraft.value = selectedCourse.aiPrompt ?? '';
  teacherAiPromptDraft.value = '';
  schoolDefaultAiPrompt.value = '';
  error.value = null;
  show.value = true;
  loading.value = true;
  try {
    const res = await api.getTeacherAiPrompt();
    teacherAiPromptDraft.value = res.teacherPrompt;
    schoolDefaultAiPrompt.value = res.defaultPrompt;
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'KI-Regeln konnten nicht geladen werden.';
  } finally {
    loading.value = false;
  }
}

async function save() {
  if (!course.value) return;
  saving.value = true;
  error.value = null;
  try {
    const [courseRes] = await Promise.all([
      api.updateCourseAiPrompt(course.value.id, courseAiPromptDraft.value),
      api.updateTeacherAiPrompt(teacherAiPromptDraft.value),
    ]);
    show.value = false;
    emit('saved', courseRes.course);
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'KI-Regeln konnten nicht gespeichert werden.';
  } finally {
    saving.value = false;
  }
}

defineExpose({ open });
</script>

<template>
  <div v-if="show && course" class="sm-modal-backdrop" @click.self="show = false">
    <div class="sm-modal" style="max-width: 640px">
      <h2>KI-Korrekturregeln</h2>
      <p class="sm-muted" style="margin: 0 0 12px; font-size: 13px">
        Reihenfolge: <strong>1. Unterrichts-Regeln</strong> (falls ausgefüllt) → <strong>2. Deine Standard-Regeln</strong> → <strong>3. Schul-Standard</strong>.
        Das JSON-Ausgabeformat wird automatisch ergänzt.
      </p>

      <div v-if="error" class="sm-alert sm-alert-error" style="margin-bottom: 12px; padding: 8px 10px; font-size: 13px">
        {{ error }}
      </div>

      <div v-if="loading" class="sm-muted">Lade Regeln …</div>
      <form v-else @submit.prevent="save">
        <div class="sm-field">
          <label>Regeln nur für diesen Unterricht ({{ course.groupDisplayName }} · {{ course.subject }})</label>
          <textarea
            v-model="courseAiPromptDraft"
            class="sm-textarea"
            rows="4"
            placeholder="Leer lassen, um deine Standard-Regeln zu verwenden. z. B. In Mathematik zählt der Rechenweg; bei fehlendem Lösungsweg max. 1 Punkt."
          ></textarea>
        </div>

        <div class="sm-field">
          <label>Meine Standard-Regeln (für jeden Unterricht ohne eigene Unterrichts-Regel)</label>
          <textarea
            v-model="teacherAiPromptDraft"
            class="sm-textarea"
            rows="4"
            placeholder="Leer lassen, um den Schul-Standard zu verwenden …"
          ></textarea>
        </div>

        <details v-if="schoolDefaultAiPrompt" style="margin-bottom: 14px; font-size: 12px">
          <summary class="sm-muted" style="cursor: pointer">Aktueller Schul-Standard-Prompt anzeigen</summary>
          <pre style="white-space: pre-wrap; margin: 6px 0 0; padding: 8px; border-radius: 6px; background: var(--sm-bg-hover)">{{ schoolDefaultAiPrompt }}</pre>
        </details>

        <div class="sm-flex-gap" style="justify-content: flex-end">
          <button type="button" class="sm-btn" @click="show = false">Abbrechen</button>
          <button type="submit" class="sm-btn sm-btn-primary" :disabled="saving">
            {{ saving ? 'Speichern …' : 'KI-Regeln speichern' }}
          </button>
        </div>
      </form>
    </div>
  </div>
</template>
