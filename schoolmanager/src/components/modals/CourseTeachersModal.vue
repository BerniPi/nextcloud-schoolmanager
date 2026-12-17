<script setup lang="ts">
import { ref } from 'vue';
import { api } from '../../api/client';
import type { Course, TeacherOption } from '../../types';

const emit = defineEmits<{
  saved: [course: Course];
}>();

const show = ref(false);
const loading = ref(false);
const saving = ref(false);
const error = ref<string | null>(null);
const course = ref<Course | null>(null);
const teachers = ref<TeacherOption[]>([]);
const ownerUid = ref('');
const coTeacherUids = ref<string[]>([]);

async function open(targetCourse: Course) {
  course.value = targetCourse;
  ownerUid.value = targetCourse.teacherUid;
  coTeacherUids.value = [...(targetCourse.coTeacherUids ?? [])];
  error.value = null;
  show.value = true;
  loading.value = true;
  try {
    const res = await api.getTeachers();
    teachers.value = res.teachers;
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Lehrkräfteliste konnte nicht geladen werden.';
  } finally {
    loading.value = false;
  }
}

async function save() {
  if (!course.value) return;
  saving.value = true;
  error.value = null;
  try {
    const res = await api.updateCourseTeachers(course.value.id, {
      ownerUid: ownerUid.value,
      coTeacherUids: coTeacherUids.value.filter((uid) => uid !== ownerUid.value),
    });
    show.value = false;
    emit('saved', res.course);
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Lehrkräfte konnten nicht gespeichert werden.';
  } finally {
    saving.value = false;
  }
}

defineExpose({ open });
</script>

<template>
  <div v-if="show && course" class="sm-modal-backdrop" @click.self="show = false">
    <div class="sm-modal" style="max-width: 520px">
      <h2>Lehrkräfte &amp; Vertretung · {{ course.groupDisplayName }} · {{ course.subject }}</h2>
      <p class="sm-muted" style="margin: 0 0 12px; font-size: 13px">
        Co-Lehrkräfte können diesen Unterricht vollständig mitbearbeiten (Teamteaching oder Vertretung). Nur die leitende Lehrkraft darf den Unterricht löschen oder übergeben.
      </p>

      <div v-if="error" class="sm-alert sm-alert-error" style="margin-bottom: 12px; padding: 8px 10px; font-size: 13px">
        {{ error }}
      </div>

      <div v-if="loading" class="sm-muted">Lade Lehrkräfte …</div>
      <form v-else @submit.prevent="save">
        <div class="sm-field">
          <label>Leitende Lehrkraft (Übergabe möglich)</label>
          <select v-model="ownerUid" class="sm-select">
            <option v-for="t in teachers" :key="t.uid" :value="t.uid">
              {{ t.displayName }} ({{ t.uid }})
            </option>
          </select>
        </div>

        <div class="sm-field">
          <label>Co-Lehrkräfte (Teamteaching / Vertretung)</label>
          <div style="max-height: 220px; overflow-y: auto; border: 1px solid var(--sm-border); border-radius: 6px; padding: 8px">
            <label
              v-for="t in teachers.filter((x) => x.uid !== ownerUid)"
              :key="t.uid"
              style="display: flex; align-items: center; gap: 8px; padding: 4px 2px; margin: 0; font-weight: 400; cursor: pointer"
            >
              <input v-model="coTeacherUids" type="checkbox" :value="t.uid" />
              <span>{{ t.displayName }} <span class="sm-muted">({{ t.uid }})</span></span>
            </label>
            <div v-if="teachers.filter((x) => x.uid !== ownerUid).length === 0" class="sm-muted" style="font-size: 13px">
              Keine weiteren Lehrkräfte vorhanden.
            </div>
          </div>
        </div>

        <div class="sm-flex-gap" style="justify-content: flex-end; margin-top: 16px">
          <button type="button" class="sm-btn" @click="show = false">Abbrechen</button>
          <button type="submit" class="sm-btn sm-btn-primary" :disabled="saving">
            {{ saving ? 'Speichern …' : 'Speichern' }}
          </button>
        </div>
      </form>
    </div>
  </div>
</template>
