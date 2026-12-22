<script setup lang="ts">
// ---------------------------------------------------------------------------
// Verknüpfung eines Unterrichts mit WebUntis: Fachkürzel, Klassen und Gruppe, nach denen
// der Stundenplan gesucht wird. Vorschläge kommen aus BGBB_Admin, sonst Eingabe von Hand.
// ---------------------------------------------------------------------------
import { computed, ref, watch } from 'vue';
import { api } from '../../api/client';
import { untisLessonLabel } from '../../utils/untis';
import type { Course, CourseTimetableResponse, UntisLesson, UntisLink } from '../../types';

const props = defineProps<{
  course: Course;
  timetable?: CourseTimetableResponse | null;
}>();
const emit = defineEmits<{ linked: [link: UntisLink, courseId: number] }>();

const subject = ref('');
const classes = ref('');
const group = ref('');
const saving = ref(false);
const error = ref<string | null>(null);
const saved = ref(false);
/** Zuletzt gespeicherter Stand, zum Erkennen offener Eingaben. */
const stored = ref<UntisLink>({ untisSubject: '', untisClasses: [], untisGroup: '' });

const lessons = ref<UntisLesson[]>([]);
const lessonsError = ref<string | null>(null);

watch(
  () => props.course.id,
  () => {
    stored.value = {
      untisSubject: props.course.untisSubject ?? '',
      untisClasses: [...(props.course.untisClasses ?? [])],
      untisGroup: props.course.untisGroup ?? '',
    };
    subject.value = stored.value.untisSubject;
    classes.value = stored.value.untisClasses.join(', ');
    group.value = stored.value.untisGroup;
    error.value = null;
    saved.value = false;
  },
  { immediate: true },
);

async function loadLessons() {
  try {
    const res = await api.getUntisLessons();
    lessons.value = res.lessons;
    lessonsError.value = res.loadError;
  } catch {
    // Ohne Vorschläge bleibt die Eingabe von Hand.
  }
}
void loadLessons();

const selectedIndex = computed(() =>
  lessons.value.findIndex(
    (l) =>
      l.subject.toLowerCase() === subject.value.trim().toLowerCase() &&
      l.group === group.value.trim() &&
      l.classes.join(', ') === classes.value.trim(),
  ),
);

function pickLesson(event: Event) {
  const lesson = lessons.value[Number((event.target as HTMLSelectElement).value)];
  if (!lesson) return;
  subject.value = lesson.subject;
  classes.value = lesson.classes.join(', ');
  group.value = lesson.group;
  void save();
}

let pending: Promise<void> = Promise.resolve();
function save(): Promise<void> {
  pending = doSave();
  return pending;
}

const classList = () => classes.value.split(/[,;\s]+/).filter((c) => c !== '');

/** Wartet auf laufendes Speichern und meldet nicht gespeicherte Eingaben (vor dem Reiterwechsel). */
async function finishSaving(): Promise<string[]> {
  await pending;
  const { untisSubject, untisClasses, untisGroup } = stored.value;
  const unchanged =
    subject.value.trim() === untisSubject &&
    classList().join('|') === untisClasses.join('|') &&
    group.value.trim() === untisGroup;
  return unchanged ? [] : [`Verknüpfung mit WebUntis${error.value ? `: ${error.value}` : ''}`];
}

defineExpose({ finishSaving });

async function doSave() {
  const courseId = props.course.id;
  saving.value = true;
  error.value = null;
  saved.value = false;
  try {
    const link = await api.updateCourseUntisLink(courseId, {
      untisSubject: subject.value.trim(),
      untisClasses: classList(),
      untisGroup: group.value.trim(),
    });
    // Auch nach einem Unterrichtswechsel melden, sonst bliebe in der Kursliste die alte Verknüpfung.
    emit('linked', link, courseId);
    if (props.course.id !== courseId) return;
    stored.value = link;
    subject.value = link.untisSubject;
    group.value = link.untisGroup;
    classes.value = link.untisClasses.join(', ');
    saved.value = true;
  } catch (e) {
    if (props.course.id !== courseId) return;
    error.value = e instanceof Error ? e.message : 'Verknüpfung konnte nicht gespeichert werden.';
  } finally {
    saving.value = false;
  }
}
</script>

<template>
  <div class="sm-card">
    <h3 style="margin: 0 0 6px; font-size: 16px">Verknüpfung mit WebUntis</h3>
    <p class="sm-muted" style="margin: 0 0 10px; font-size: 13px">
      Damit findet der Stundenplan die Termine dieses Unterrichts: Das Fachkürzel muss so geschrieben sein wie im
      WebUntis-Kalender (z. B. „PH“ für Physik).
    </p>

    <div v-if="error" class="sm-alert sm-alert-error" style="font-size: 13px">{{ error }}</div>
    <div v-if="lessonsError" class="sm-muted" style="font-size: 12px; margin-bottom: 8px">
      Vorschläge aus BGBB_Admin nicht verfügbar: {{ lessonsError }}
    </div>

    <div v-if="lessons.length > 0" class="sm-field">
      <label>Meine Unterrichte aus WebUntis</label>
      <select class="sm-input" :value="selectedIndex" :disabled="saving" @change="pickLesson">
        <option :value="-1" disabled>Bitte wählen …</option>
        <option v-for="(lesson, idx) in lessons" :key="idx" :value="idx">{{ untisLessonLabel(lesson) }}</option>
      </select>
    </div>

    <form class="sm-flex-gap" style="flex-wrap: wrap; align-items: flex-end" @submit.prevent="save">
      <div class="sm-field" style="width: 120px; margin-bottom: 0">
        <label>Fachkürzel</label>
        <input v-model="subject" type="text" class="sm-input" maxlength="64" placeholder="z. B. PH" />
      </div>
      <div class="sm-field" style="width: 160px; margin-bottom: 0">
        <label>Klassen</label>
        <input v-model="classes" type="text" class="sm-input" placeholder="z. B. 3b oder 4b, 4e" />
      </div>
      <div class="sm-field" style="width: 180px; margin-bottom: 0">
        <label>Schülergruppe (optional)</label>
        <input v-model="group" type="text" class="sm-input" maxlength="128" placeholder="z. B. 4b4e_RK" />
      </div>
      <button type="submit" class="sm-btn sm-btn-primary sm-btn-sm" :disabled="saving">
        {{ saving ? 'Speichern …' : 'Speichern' }}
      </button>
    </form>

    <div v-if="saved" class="sm-muted" style="margin-top: 8px; font-size: 13px">Verknüpfung gespeichert.</div>
    <div v-if="timetable?.configured && timetable.error" class="sm-alert sm-alert-error" style="margin-top: 10px; font-size: 13px">
      {{ timetable.error }}
    </div>
    <div v-else-if="timetable?.configured" style="margin-top: 10px; font-size: 13px">
      <span v-if="timetable.matchedCount > 0" class="sm-muted">
        {{ timetable.matchedCount }} Termine im WebUntis-Kalender gefunden.
      </span>
      <template v-else>
        <strong>Kein passender Termin im WebUntis-Kalender.</strong>
        <span v-if="timetable.sampleTitles.length > 0" class="sm-muted">
          Im Kalender stehen z. B.: {{ timetable.sampleTitles.join(' · ') }}
        </span>
      </template>
    </div>
  </div>
</template>
