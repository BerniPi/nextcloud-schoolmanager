<script setup lang="ts">
// ---------------------------------------------------------------------------
// Modal "Neuen Kurs anlegen": Klasse/Fach/Schuljahr + Schülerauswahl.
// Die Eltern-Komponente öffnet das Modal über open() (defineExpose) und erhält
// das angelegte Kurs-Objekt über das 'created'-Event.
// ---------------------------------------------------------------------------
import { reactive, ref } from 'vue';
import { api } from '../../api/client';
import type { ClassGroup, Course, CustomGradeTypeTemplate, GradeType } from '../../types';
import GradeTypePicker from './GradeTypePicker.vue';
import NewCustomGradeTypeForm from './NewCustomGradeTypeForm.vue';
import StudentPicker from './StudentPicker.vue';

const props = defineProps<{
  groups: ClassGroup[];
}>();

const emit = defineEmits<{
  (e: 'created', course: Course): void;
}>();

const show = ref(false);
const creating = ref(false);
const error = ref<string | null>(null);
const newCourse = reactive({ className: '', subject: '', schoolYear: '2026/27' });
const ALL_GRADE_TYPES: GradeType[] = ['hausuebungen', 'mitarbeit', 'tests', 'schularbeiten', 'muendliche_pruefungen', 'ueberpruefungen'];
const gradeTypes = ref<GradeType[]>([...ALL_GRADE_TYPES]);
const selectedUids = ref<string[]>([]);
const initialGroupFilter = ref('');
const customTemplates = ref<CustomGradeTypeTemplate[]>([]);
const selectedCustom = ref<string[]>([]);

function open() {
  newCourse.className = '';
  newCourse.subject = '';
  newCourse.schoolYear = '2026/27';
  gradeTypes.value = [...ALL_GRADE_TYPES];
  selectedUids.value = [];
  initialGroupFilter.value = '';
  selectedCustom.value = [];
  error.value = null;
  show.value = true;
  void loadCustomTemplates();
}

async function loadCustomTemplates() {
  try {
    const res = await api.getCustomGradeTypes();
    customTemplates.value = res.templates;
  } catch {
    // Ohne Vorlagen bleibt der Abschnitt verborgen; der Kurs-Dialog muss nicht scheitern.
    customTemplates.value = [];
  }
}

/** Hier angelegte Notenart gilt sofort für den neuen Unterricht. */
function onCustomCreated(template: CustomGradeTypeTemplate, templates: CustomGradeTypeTemplate[]) {
  customTemplates.value = templates;
  if (!selectedCustom.value.includes(template.id)) selectedCustom.value.push(template.id);
}

function onGroupChange(groupId: string) {
  // Komfort: Bei Auswahl einer Klasse die Bezeichnung vorbefüllen,
  // falls das Feld noch leer ist (wie bisher im Eltern-View).
  if (groupId !== 'all' && !newCourse.className.trim()) {
    const g = props.groups.find((gr) => gr.id === groupId);
    if (g) newCourse.className = g.displayName;
  }
}

async function createCourse() {
  if (!newCourse.className.trim() || !newCourse.subject.trim() || selectedUids.value.length === 0) {
    error.value = 'Bitte Bezeichnung, Fach und mindestens einen Schüler angeben.';
    return;
  }
  if (gradeTypes.value.length === 0) {
    error.value = 'Bitte mindestens eine Notenart anhaken.';
    return;
  }
  creating.value = true;
  error.value = null;
  try {
    const res = await api.createCourse({
      className: newCourse.className.trim(),
      subject: newCourse.subject.trim(),
      schoolYear: newCourse.schoolYear.trim() || '2026/27',
      gradeTypes: gradeTypes.value,
      customGradeTypes: selectedCustom.value,
      studentUids: selectedUids.value,
    });
    show.value = false;
    emit('created', res.course);
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Unterricht konnte nicht angelegt werden.';
  } finally {
    creating.value = false;
  }
}

defineExpose({ open });
</script>

<template>
  <div v-if="show" class="sm-modal-backdrop" @click.self="show = false">
    <div class="sm-modal" style="max-width: 620px">
      <h2>Neuen Unterricht anlegen</h2>
      <form @submit.prevent="createCourse">
        <div v-if="error" class="sm-alert sm-alert-error" style="margin-bottom: 12px; padding: 8px 10px; font-size: 13px">
          {{ error }}
        </div>

        <div class="sm-flex-gap">
          <div class="sm-field" style="flex: 1">
            <label>Klasse / Unterrichtsgruppe</label>
            <input
              v-model="newCourse.className"
              type="text"
              class="sm-input"
              placeholder="z. B. 3B, 3B Gr. 1, 7A/7B WPF"
              required
            />
          </div>
          <div class="sm-field" style="flex: 1">
            <label>Fach</label>
            <input v-model="newCourse.subject" type="text" class="sm-input" placeholder="z. B. Mathematik" required />
          </div>
          <div class="sm-field" style="width: 110px">
            <label>Schuljahr</label>
            <input v-model="newCourse.schoolYear" type="text" class="sm-input" placeholder="2026/27" required />
          </div>
        </div>

        <GradeTypePicker v-model="gradeTypes" />

        <div class="sm-field">
          <label>Eigene Notenarten (optional)</label>
          <div v-if="customTemplates.length > 0" class="sm-flex-gap" style="flex-wrap: wrap; gap: 6px 18px; margin-bottom: 10px">
            <label
              v-for="template in customTemplates"
              :key="template.id"
              style="display: inline-flex; align-items: center; gap: 6px; margin: 0; font-weight: normal; cursor: pointer"
            >
              <input v-model="selectedCustom" type="checkbox" :value="template.id" />
              {{ template.label }} ({{ template.weight }} %)
            </label>
          </div>
          <NewCustomGradeTypeForm @created="onCustomCreated" />
        </div>

        <div class="sm-field">
          <label>Schüler auswählen ({{ selectedUids.length }} ausgewählt)</label>
          <StudentPicker
            :groups="groups"
            v-model:selected-uids="selectedUids"
            :initial-group-filter="initialGroupFilter"
            prompt-text="Bitte oben eine Klasse wählen oder einen Namen suchen."
            empty-text="Keine Schüler in dieser Auswahl gefunden. Die Schülerliste wird von der Administration importiert."
            @group-change="onGroupChange"
          />
        </div>

        <div class="sm-flex-gap" style="justify-content: flex-end; margin-top: 16px">
          <button type="button" class="sm-btn" @click="show = false">Abbrechen</button>
          <button
            type="submit"
            class="sm-btn sm-btn-primary"
            :disabled="creating || selectedUids.length === 0"
          >
            {{ creating ? 'Speichern …' : 'Unterricht anlegen' }}
          </button>
        </div>
      </form>
    </div>
  </div>
</template>
