<script setup lang="ts">
// ---------------------------------------------------------------------------
// Modal "Neuen Kurs anlegen": Klasse/Fach/Schuljahr + Schülerauswahl.
// Die Eltern-Komponente öffnet das Modal über open() (defineExpose) und erhält
// das angelegte Kurs-Objekt über das 'created'-Event.
// ---------------------------------------------------------------------------
import { reactive, ref } from 'vue';
import { api } from '../../api/client';
import { untisLessonLabel } from '../../utils/untis';
import type { ClassGroup, Course, CustomGradeTypeTemplate, GradeType, UntisLesson, UntisLessonsResponse, UntisLink } from '../../types';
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
const untis = ref<UntisLessonsResponse | null>(null);
const pickedLesson = ref<UntisLesson | null>(null);

function open() {
  newCourse.className = '';
  newCourse.subject = '';
  newCourse.schoolYear = '2026/27';
  gradeTypes.value = [...ALL_GRADE_TYPES];
  selectedUids.value = [];
  initialGroupFilter.value = '';
  selectedCustom.value = [];
  error.value = null;
  untis.value = null;
  pickedLesson.value = null;
  show.value = true;
  void loadUntisLessons();
  void loadCustomTemplates();
}

async function loadUntisLessons() {
  try {
    untis.value = await api.getUntisLessons();
  } catch {
    // Ohne WebUntis-Vorschläge wird der Unterricht von Hand angelegt.
  }
}

/** Vom gewählten Unterricht vorbefüllte Werte; beim Aufheben der Auswahl wird nur Unverändertes geleert. */
const prefilled = { className: '', subject: '', schoolYear: '', studentUids: '' };
const uidKey = (uids: string[]) => [...uids].sort().join('|');

function unpickLesson() {
  pickedLesson.value = null;
  if (newCourse.className === prefilled.className) newCourse.className = '';
  if (newCourse.subject === prefilled.subject) newCourse.subject = '';
  if (newCourse.schoolYear === prefilled.schoolYear) newCourse.schoolYear = '2026/27';
  if (uidKey(selectedUids.value) === prefilled.studentUids) selectedUids.value = [];
}

function pickLesson(lesson: UntisLesson) {
  if (pickedLesson.value === lesson) {
    unpickLesson();
    return;
  }
  pickedLesson.value = lesson;
  newCourse.className = (lesson.classLabel || lesson.group).slice(0, 64);
  newCourse.subject = lesson.subjectName;
  if (untis.value?.schoolYear) newCourse.schoolYear = untis.value.schoolYear;
  selectedUids.value = [...lesson.studentUids];
  Object.assign(prefilled, { ...newCourse, studentUids: uidKey(lesson.studentUids) });
}

function untisLink(): UntisLink {
  const lesson = pickedLesson.value;
  return { untisSubject: lesson?.subject ?? '', untisClasses: lesson?.classes ?? [], untisGroup: lesson?.group ?? '' };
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
      ...untisLink(),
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

        <div v-if="untis?.enabled" class="sm-field">
          <label>Meine Unterrichte aus WebUntis</label>
          <div v-if="untis.loadError" class="sm-muted" style="font-size: 13px">{{ untis.loadError }}</div>
          <div v-else-if="untis.code === ''" class="sm-muted" style="font-size: 13px">
            Für dein Konto ist noch kein Lehrerkürzel hinterlegt. Das macht die Administration unter „Einstellungen“.
          </div>
          <div v-else-if="untis.lessons.length === 0" class="sm-muted" style="font-size: 13px">
            Keine laufenden Unterrichte für {{ untis.code }} gefunden.
          </div>
          <div v-else class="sm-flex-gap" style="flex-wrap: wrap; gap: 6px">
            <button
              v-for="(lesson, idx) in untis.lessons"
              :key="idx"
              type="button"
              class="sm-btn sm-btn-sm"
              :class="{ 'sm-btn-primary': pickedLesson === lesson }"
              :aria-pressed="pickedLesson === lesson"
              @click="pickLesson(lesson)"
            >
              {{ untisLessonLabel(lesson) }}
            </button>
          </div>
          <div v-if="pickedLesson" class="sm-muted" style="font-size: 13px; margin-top: 6px">
            Der Stundenplan wird mit „{{ untisLessonLabel(pickedLesson) }}“ verknüpft, auch wenn du Bezeichnung oder Fach änderst.
            <button type="button" class="sm-link-btn" @click="unpickLesson">Auswahl aufheben</button>
          </div>
          <div v-if="pickedLesson && !pickedLesson.studentsKnown" class="sm-muted" style="font-size: 13px; margin-top: 6px">
            Die Mitglieder dieser Gruppe sind nicht importiert. Bitte die Schüler unten auswählen.
          </div>
          <div v-else-if="pickedLesson && pickedLesson.unknownStudentCount > 0" class="sm-muted" style="font-size: 13px; margin-top: 6px">
            {{ pickedLesson.unknownStudentCount }} Schüler aus WebUntis nicht in der importierten Schülerliste gefunden.
          </div>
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
