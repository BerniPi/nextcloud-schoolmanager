<script setup lang="ts">
// Modal "Notenarten in <Kurs>": legt fest, welche Bereiche der Kurs verwendet.
import { computed, ref } from 'vue';
import { api } from '../../api/client';
import type { Course, CustomGradeTypeTemplate, GradeType } from '../../types';
import CustomGradeTypesModal from './CustomGradeTypesModal.vue';
import GradeTypePicker from './GradeTypePicker.vue';
import NewCustomGradeTypeForm from './NewCustomGradeTypeForm.vue';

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
/** false, wenn die Vorlagen nicht geladen werden konnten: dann bleiben die Zuweisungen unangetastet. */
const customLoaded = ref(false);
const customLoadFailed = ref(false);

interface CustomOption {
  id: string;
  label: string;
  weight: number;
  /** Bereits im Kurs (Snapshot), auch wenn die Vorlage gelöscht wurde. */
  assigned: boolean;
}

/** Zugewiesene Arten (mit ihrer Kurs-Gewichtung) + noch nicht zugewiesene Vorlagen. */
const customOptions = computed<CustomOption[]>(() => {
  const assigned = course.value?.customGradeTypes ?? [];
  const assignedKeys = new Set(assigned.map((ct) => ct.typeKey));
  return [
    ...assigned.map((ct) => ({ id: ct.typeKey, label: ct.label, weight: ct.weight, assigned: true })),
    ...customTemplates.value
      .filter((t) => !assignedKeys.has(t.id))
      .map((t) => ({ id: t.id, label: t.label, weight: t.weight, assigned: false })),
  ];
});

async function open(selectedCourse: Course) {
  course.value = selectedCourse;
  gradeTypes.value = [...selectedCourse.gradeTypes];
  // Bereits zugewiesene eigene Notenarten vorauswählen, auch ohne Vorlage.
  selectedCustom.value = selectedCourse.customGradeTypes.map((ct) => ct.typeKey);
  customTemplates.value = [];
  customLoaded.value = false;
  customLoadFailed.value = false;
  error.value = null;
  show.value = true;
  try {
    const res = await api.getCustomGradeTypes();
    customTemplates.value = res.templates;
    customLoaded.value = true;
  } catch {
    // Ohne Vorlagen-Liste werden die eigenen Notenarten nicht mitgesendet und bleiben unverändert.
    customTemplates.value = [];
    customLoadFailed.value = true;
  }
}

const templatesModal = ref<InstanceType<typeof CustomGradeTypesModal> | null>(null);

/** Hier angelegte Notenart gilt sofort für diesen Unterricht (wird beim Speichern zugewiesen). */
function onCustomCreated(template: CustomGradeTypeTemplate, templates: CustomGradeTypeTemplate[]) {
  customTemplates.value = templates;
  if (!selectedCustom.value.includes(template.id)) selectedCustom.value.push(template.id);
}

/** Nach dem Verwalten (Umbenennen/Löschen) die Vorlagen neu laden; gelöschte Vorlagen abwählen, sofern nicht zugewiesen. */
function onTemplatesChanged(templates: CustomGradeTypeTemplate[]) {
  customTemplates.value = templates;
  const valid = new Set([...templates.map((t) => t.id), ...(course.value?.customGradeTypes ?? []).map((ct) => ct.typeKey)]);
  selectedCustom.value = selectedCustom.value.filter((id) => valid.has(id));
}

async function save() {
  if (!course.value) return;
  saving.value = true;
  error.value = null;
  try {
    const res = await api.updateCourseGradeTypes(
      course.value.id,
      gradeTypes.value,
      customLoaded.value ? selectedCustom.value : undefined,
    );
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
      <div v-if="customLoaded" class="sm-field">
        <div class="sm-row-between">
          <label style="margin: 0">Eigene Notenarten</label>
          <button
            v-if="customTemplates.length > 0"
            type="button"
            class="sm-btn sm-btn-sm"
            @click="templatesModal?.open()"
          >
            Vorlagen verwalten …
          </button>
        </div>
        <div v-if="customOptions.length > 0" class="sm-flex-gap" style="flex-wrap: wrap; gap: 6px 18px; margin-top: 6px">
          <label
            v-for="option in customOptions"
            :key="option.id"
            style="display: inline-flex; align-items: center; gap: 6px; margin: 0; font-weight: normal; cursor: pointer"
          >
            <input v-model="selectedCustom" type="checkbox" :value="option.id" />
            {{ option.label }} ({{ option.weight }} %)
          </label>
        </div>
        <div style="margin-top: 10px">
          <NewCustomGradeTypeForm @created="onCustomCreated" />
        </div>
        <p class="sm-muted" style="font-size: 12px; margin: 6px 0 0">
          Eine hier angelegte Notenart wird gleich für diesen Unterricht angehakt und steht danach auch in anderen
          Unterrichten zur Auswahl. Bereits zugewiesene Arten behalten ihre Gewichtung aus dem Reiter „Einstellungen“; abgewählte
          Arten zählen nicht mehr für den Notenvorschlag. Arbeiten dafür legst du bei Tests oder Schularbeiten über
          „+ Neue Arbeit“ an.
        </p>
      </div>
      <p v-if="customLoadFailed" class="sm-muted" style="font-size: 13px">
        Eigene Notenarten konnten nicht geladen werden; ihre Zuweisungen bleiben beim Speichern unverändert.
      </p>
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
    <CustomGradeTypesModal ref="templatesModal" @changed="onTemplatesChanged" />
  </div>
</template>
