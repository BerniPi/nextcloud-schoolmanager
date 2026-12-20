<script setup lang="ts">
// ---------------------------------------------------------------------------
// Modal "Neue Hausübung stellen / Hausübung bearbeiten": Titel, Frist,
// Maximalpunkte, Beschreibung, Angabe-/Musterlösungs-Dateien und die Auswahl
// von Schulbuch/Lösungsbuch aus dem Nextcloud-Material-Ordner des Kurses.
// Die Eltern-Komponente öffnet das Modal über openCreate()/openEdit()
// (defineExpose) und wendet das gespeicherte Ergebnis über 'saved' an.
// ---------------------------------------------------------------------------
import { computed, reactive, ref } from 'vue';
import { api } from '../../api/client';
import { formatDateDe } from '../../utils/grades';
import { parseThreshold } from '../../utils/assessment-grade';
import { isDeadlineInPast, todayIsoDate } from '../../utils/hue';
import type { Course, CourseMaterialFile, HueRound, TimetableEvent } from '../../types';

const props = defineProps<{
  course: Course | null;
  nextLessons?: TimetableEvent[];
}>();

const emit = defineEmits<{
  (e: 'saved', payload: { round: HueRound; created: boolean }): void;
}>();

const show = ref(false);
const error = ref<string | null>(null);
const editingRoundId = ref<number | null>(null);
const editingRoundHasAngabe = ref(false);
const editingRoundAngabeName = ref<string | null>(null);
const removeExistingAngabe = ref(false);
const editingRoundHasSolution = ref(false);
const editingRoundSolutionName = ref<string | null>(null);
const removeExistingSolution = ref(false);
const newRound = reactive({
  title: '',
  dueDate: '',
  dueTime: '',
  description: '',
  solutionNotes: '',
  bookFileName: '',
  bookPages: '',
  solutionBookFileName: '',
  solutionBookPages: '',
  maxPoints: 2,
  allowLate: true,
});
const angabeFile = ref<File | null>(null);
const solutionFile = ref<File | null>(null);
const saving = ref(false);
const courseMaterials = ref<CourseMaterialFile[]>([]);
const courseMaterialFolder = ref('');
const loadingMaterials = ref(false);
const todayDateStr = ref(todayIsoDate());

const isNewRoundDueInPast = computed(
  () => !editingRoundId.value && !!newRound.dueDate && isDeadlineInPast(newRound.dueDate, newRound.dueTime),
);

async function loadCourseMaterials() {
  if (!props.course) {
    courseMaterials.value = [];
    courseMaterialFolder.value = '';
    return;
  }
  loadingMaterials.value = true;
  try {
    const res = await api.getCourseMaterials(props.course.id);
    courseMaterials.value = res.files;
    courseMaterialFolder.value = res.folderPath;
  } catch {
    courseMaterials.value = [];
  } finally {
    loadingMaterials.value = false;
  }
}

function applyTimetableSlot(ev: TimetableEvent) {
  newRound.dueDate = ev.date;
  newRound.dueTime = ev.startTime ?? '';
}

function formatLessonLabel(ev: TimetableEvent): string {
  const datePart = formatDateDe(ev.date);
  return ev.startTime ? `${datePart} · ${ev.startTime}` : datePart;
}

function openCreate() {
  if (!props.course) return;
  todayDateStr.value = todayIsoDate();
  editingRoundId.value = null;
  editingRoundHasAngabe.value = false;
  editingRoundAngabeName.value = null;
  removeExistingAngabe.value = false;
  editingRoundHasSolution.value = false;
  editingRoundSolutionName.value = null;
  removeExistingSolution.value = false;
  newRound.title = '';
  newRound.dueDate = '';
  newRound.dueTime = '';
  newRound.description = '';
  newRound.solutionNotes = '';
  newRound.bookFileName = '';
  newRound.bookPages = '';
  newRound.solutionBookFileName = '';
  newRound.solutionBookPages = '';
  newRound.maxPoints = 2;
  newRound.allowLate = true;
  angabeFile.value = null;
  solutionFile.value = null;
  error.value = null;
  show.value = true;
  void loadCourseMaterials();
}

function openEdit(round: HueRound) {
  if (!props.course) return;
  editingRoundId.value = round.id;
  editingRoundHasAngabe.value = round.hasAngabe;
  editingRoundAngabeName.value = round.angabeFileName;
  removeExistingAngabe.value = false;
  editingRoundHasSolution.value = !!round.hasSolution;
  editingRoundSolutionName.value = round.solutionFileName ?? null;
  removeExistingSolution.value = false;
  newRound.title = round.title;
  newRound.dueDate = round.dueDate;
  newRound.dueTime = round.dueTime ?? '';
  newRound.description = round.description ?? '';
  newRound.solutionNotes = round.solutionNotes ?? '';
  newRound.bookFileName = round.bookFileName ?? '';
  newRound.bookPages = round.bookPages ?? '';
  newRound.solutionBookFileName = round.solutionBookFileName ?? '';
  newRound.solutionBookPages = round.solutionBookPages ?? '';
  newRound.maxPoints = round.maxPoints;
  newRound.allowLate = round.allowLate !== false;
  angabeFile.value = null;
  solutionFile.value = null;
  error.value = null;
  show.value = true;
  void loadCourseMaterials();
}

function onAngabeChange(event: Event) {
  const input = event.target as HTMLInputElement;
  angabeFile.value = input.files?.[0] ?? null;
}

function onSolutionChange(event: Event) {
  const input = event.target as HTMLInputElement;
  solutionFile.value = input.files?.[0] ?? null;
}

async function saveRound() {
  if (!props.course || !newRound.title.trim() || !newRound.dueDate) return;
  if (isNewRoundDueInPast.value) {
    error.value = 'Das Abgabedatum darf beim Erstellen nicht in der Vergangenheit liegen.';
    return;
  }
  saving.value = true;
  error.value = null;
  try {
    const fd = new FormData();
    if (!editingRoundId.value) {
      fd.append('courseId', String(props.course.id));
    }
    fd.append('title', newRound.title.trim());
    fd.append('dueDate', newRound.dueDate);
    const parsedMax = parseThreshold(newRound.maxPoints) ?? 0;
    const clampedMax = Math.max(0, Math.min(1000, Math.round(parsedMax * 100) / 100));
    fd.append('maxPoints', String(clampedMax));
    fd.append('allowLate', newRound.allowLate ? '1' : '0');
    if (newRound.dueTime) fd.append('dueTime', newRound.dueTime);
    if (newRound.description.trim()) fd.append('description', newRound.description.trim());
    if (editingRoundId.value || newRound.solutionNotes.trim()) {
      fd.append('solutionNotes', newRound.solutionNotes.trim());
    }
    if (editingRoundId.value || newRound.bookFileName) {
      fd.append('bookFileName', newRound.bookFileName);
      fd.append('bookPages', newRound.bookPages.trim());
    }
    if (editingRoundId.value || newRound.solutionBookFileName) {
      fd.append('solutionBookFileName', newRound.solutionBookFileName);
      fd.append('solutionBookPages', newRound.solutionBookPages.trim());
    }
    if (removeExistingAngabe.value) fd.append('removeAngabe', '1');
    if (angabeFile.value) fd.append('angabe', angabeFile.value);
    if (removeExistingSolution.value) fd.append('removeSolution', '1');
    if (solutionFile.value) fd.append('solution', solutionFile.value);

    const created = !editingRoundId.value;
    const res = editingRoundId.value
      ? await api.updateRound(editingRoundId.value, fd)
      : await api.createRound(fd);
    show.value = false;
    angabeFile.value = null;
    solutionFile.value = null;
    emit('saved', { round: res.round, created });
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Hausübung konnte nicht gespeichert werden.';
  } finally {
    saving.value = false;
  }
}

defineExpose({ openCreate, openEdit });
</script>

<template>
  <div v-if="show" class="sm-modal-backdrop" @click.self="show = false">
    <div class="sm-modal">
      <h2>{{ editingRoundId ? 'Hausübung bearbeiten' : 'Neue Hausübung stellen' }}</h2>
      <div v-if="error" class="sm-alert sm-alert-error" style="margin-bottom: 12px; padding: 8px 10px; font-size: 13px">
        {{ error }}
      </div>
      <form @submit.prevent="saveRound">
        <div class="sm-field">
          <label>Titel</label>
          <input
            v-model="newRound.title"
            type="text"
            class="sm-input"
            placeholder="z. B. Hausübung bis 18.12."
            required
          />
        </div>
        <div class="sm-flex-gap">
          <div class="sm-field" style="flex: 1">
            <label>Abgabedatum</label>
            <input
              v-model="newRound.dueDate"
              type="date"
              class="sm-input"
              :min="!editingRoundId ? todayDateStr : undefined"
              required
            />
          </div>
          <div class="sm-field" style="width: 140px">
            <label>Uhrzeit (optional)</label>
            <input v-model="newRound.dueTime" type="time" class="sm-input" />
          </div>
        </div>
        <div
          v-if="!editingRoundId && nextLessons && nextLessons.length > 0"
          class="sm-field"
          style="margin-top: -6px"
        >
          <span class="sm-muted" style="display: block; font-size: 12px; margin-bottom: 4px">
            Aus WebUntis-Stundenplan übernehmen:
          </span>
          <div class="sm-flex-gap" style="flex-wrap: wrap">
            <button
              v-for="(lesson, idx) in nextLessons.slice(0, 4)"
              :key="idx"
              type="button"
              class="sm-btn sm-btn-sm"
              @click="applyTimetableSlot(lesson)"
            >
              {{ formatLessonLabel(lesson) }}
            </button>
          </div>
        </div>
        <div
          v-if="isNewRoundDueInPast"
          class="sm-alert sm-alert-error"
          style="margin: -4px 0 12px; padding: 8px 10px; font-size: 13px"
        >
          Das gewählte Abgabedatum bzw. die Uhrzeit liegt in der Vergangenheit.
        </div>
        <div class="sm-field">
          <label style="display: flex; align-items: center; gap: 8px; cursor: pointer">
            <input v-model="newRound.allowLate" type="checkbox" />
            <span>Verspätete Abgabe nach Frist erlauben</span>
          </label>
        </div>
        <div class="sm-field">
          <label>Maximalpunkte (0 = ohne Punkte)</label>
          <div class="sm-flex-gap">
            <button
              v-for="preset in [
                { label: 'Ohne Punkte', value: 0 },
                { label: '2', value: 2 },
                { label: '5', value: 5 },
                { label: '10', value: 10 },
              ]"
              :key="preset.value"
              type="button"
              class="sm-tab"
              :class="{ active: newRound.maxPoints === preset.value }"
              @click="newRound.maxPoints = preset.value"
            >
              {{ preset.label }}
            </button>
            <input
              v-model.number="newRound.maxPoints"
              type="number"
              min="0"
              max="1000"
              step="any"
              class="sm-input"
              style="width: 90px"
              aria-label="Maximalpunkte"
            />
          </div>
        </div>
        <div class="sm-field">
          <label>Aufgabenbeschreibung</label>
          <textarea
            v-model="newRound.description"
            class="sm-textarea"
            rows="3"
            placeholder="z. B. Buch S. 45: 1192a, 1194a, 1196"
          ></textarea>
        </div>
        <div class="sm-field">
          <label>Angabe-Datei (optional)</label>
          <div v-if="editingRoundId && editingRoundHasAngabe" style="margin-bottom: 6px; font-size: 13px">
            <span class="sm-muted">Aktuell: {{ editingRoundAngabeName || 'Angabe-Datei' }}</span>
            <label style="display: flex; align-items: center; gap: 6px; margin-top: 4px; font-weight: 400; cursor: pointer">
              <input v-model="removeExistingAngabe" type="checkbox" />
              <span>Bestehende Angabe entfernen</span>
            </label>
          </div>
          <input type="file" class="sm-input" @change="onAngabeChange" />
        </div>
        <div class="sm-field">
          <label>Musterlösung / KI-Hinweise (nur für Lehrkraft &amp; KI sichtbar)</label>
          <textarea
            v-model="newRound.solutionNotes"
            class="sm-textarea"
            rows="2"
            placeholder="z. B. Erwartete Ergebnisse, Lösungsweg oder Bewertungskriterien …"
            style="margin-bottom: 8px"
          ></textarea>
          <div v-if="editingRoundId && editingRoundHasSolution" style="margin-bottom: 6px; font-size: 13px">
            <span class="sm-muted">Aktuell: {{ editingRoundSolutionName || 'Musterlösung' }}</span>
            <label style="display: flex; align-items: center; gap: 6px; margin-top: 4px; font-weight: 400; cursor: pointer">
              <input v-model="removeExistingSolution" type="checkbox" />
              <span>Bestehende Musterlösung entfernen</span>
            </label>
          </div>
          <input type="file" class="sm-input" @change="onSolutionChange" />
        </div>
        <div class="sm-field" style="padding: 10px; border-radius: 8px; background: var(--sm-bg-hover); border: 1px solid var(--sm-border)">
          <div class="sm-row-between" style="margin-bottom: 6px">
            <label style="margin: 0">Schulbuch &amp; Lösungsbuch aus Nextcloud-Ordner</label>
            <button type="button" class="sm-btn sm-btn-sm" :disabled="loadingMaterials" @click="loadCourseMaterials">
              {{ loadingMaterials ? 'Lädt …' : 'Aktualisieren' }}
            </button>
          </div>
          <div class="sm-muted" style="font-size: 12px; margin-bottom: 8px">
            Ordner in deinen Nextcloud-Dateien: <code>{{ courseMaterialFolder || 'SchoolManager/.../_Material' }}</code><br />
            Wenn du nichts auswählst (oder die Seiten leer lässt), sucht die KI anhand der Aufgabennummern/Beschreibung automatisch im Ordner.
          </div>
          <div v-if="courseMaterials.length === 0 && !loadingMaterials" class="sm-muted" style="font-size: 12px">
            Noch keine PDFs in diesem Ordner abgelegt.
          </div>
          <template v-else>
            <div class="sm-flex-gap" style="margin-bottom: 8px">
              <div style="flex: 1; min-width: 0">
                <label style="font-size: 12px">Schulbuch (Angabe)</label>
                <select v-model="newRound.bookFileName" class="sm-select">
                  <option value="">– keines –</option>
                  <option v-for="m in courseMaterials" :key="m.name" :value="m.name">
                    {{ m.name }}
                  </option>
                </select>
              </div>
              <div style="width: 130px">
                <label style="font-size: 12px">PDF-Seiten</label>
                <input
                  v-model="newRound.bookPages"
                  type="text"
                  class="sm-input"
                  placeholder="z. B. 45-46"
                  :disabled="!newRound.bookFileName"
                />
              </div>
            </div>
            <div class="sm-flex-gap">
              <div style="flex: 1; min-width: 0">
                <label style="font-size: 12px">Lösungsbuch (nur KI)</label>
                <select v-model="newRound.solutionBookFileName" class="sm-select">
                  <option value="">– keines –</option>
                  <option v-for="m in courseMaterials" :key="m.name" :value="m.name">
                    {{ m.name }}
                  </option>
                </select>
              </div>
              <div style="width: 130px">
                <label style="font-size: 12px">PDF-Seiten</label>
                <input
                  v-model="newRound.solutionBookPages"
                  type="text"
                  class="sm-input"
                  placeholder="z. B. 18"
                  :disabled="!newRound.solutionBookFileName"
                />
              </div>
            </div>
          </template>
        </div>
        <div class="sm-flex-gap" style="justify-content: flex-end; margin-top: 16px">
          <button type="button" class="sm-btn" @click="show = false">Abbrechen</button>
          <button type="submit" class="sm-btn sm-btn-primary" :disabled="saving || isNewRoundDueInPast">
            {{
              saving
                ? 'Speichern …'
                : editingRoundId
                  ? 'Änderungen speichern'
                  : 'Hausübung erstellen'
            }}
          </button>
        </div>
      </form>
    </div>
  </div>
</template>
