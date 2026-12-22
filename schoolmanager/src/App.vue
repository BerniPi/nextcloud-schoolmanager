<script setup lang="ts">
import { ref } from 'vue';
import { api, loadInitialConfig } from './api/client';
import StudentHomeworkView from './components/StudentHomeworkView.vue';
import TeacherHomeworkView from './components/TeacherHomeworkView.vue';
import StudentsImportView from './components/StudentsImportView.vue';
import SettingsView from './components/SettingsView.vue';
import type { ClassGroup, Course } from './types';

const config = loadInitialConfig();
const activeSection = ref<'course' | 'students' | 'settings'>('course');
const sidebarOpen = ref(false);
const inSplitView = ref(false);

const courses = ref<Course[]>([]);
const groups = ref<ClassGroup[]>([]);
const selectedCourseId = ref<number | null>(null);
const loadingCourses = ref(false);
const teacherViewRef = ref<InstanceType<typeof TeacherHomeworkView> | null>(null);

async function loadTeacherWorkspace() {
  loadingCourses.value = true;
  try {
    const [coursesRes, groupsRes] = await Promise.all([api.getCourses(), api.getGroups()]);
    courses.value = coursesRes.courses;
    groups.value = groupsRes.groups;
    if (courses.value.length > 0 && selectedCourseId.value === null) {
      selectedCourseId.value = courses.value[0].id;
    }
  } finally {
    loadingCourses.value = false;
  }
}

if (config.role === 'teacher') {
  void loadTeacherWorkspace();
}

function selectCourse(courseId: number) {
  selectedCourseId.value = courseId;
  activeSection.value = 'course';
  sidebarOpen.value = false;
}

function openCreateCourseFromSidebar() {
  activeSection.value = 'course';
  sidebarOpen.value = false;
  // Wait a tick if switching back from students/settings
  setTimeout(() => {
    teacherViewRef.value?.openCreateCourseModal();
  }, 0);
}

function handleCourseCreated(course: Course) {
  courses.value.push(course);
  selectedCourseId.value = course.id;
}

function handleCourseUpdated(course: Course) {
  const idx = courses.value.findIndex((c) => c.id === course.id);
  if (idx !== -1) {
    courses.value[idx] = course;
  }
}

function handleCourseDeleted(courseId: number) {
  courses.value = courses.value.filter((c) => c.id !== courseId);
  selectedCourseId.value = courses.value.length > 0 ? courses.value[0].id : null;
}
</script>

<template>
  <StudentHomeworkView
    v-if="config.role === 'student'"
    :max-upload-mb="config.maxUploadMb"
  />

  <div v-else class="sm-shell">
    <aside v-if="!inSplitView" class="sm-sidebar" :class="{ open: sidebarOpen }">
      <div class="sm-sidebar-header">
        <span class="sm-sidebar-brand">{{ config.appLabel }}</span>
        <button
          v-if="sidebarOpen"
          type="button"
          class="sm-btn sm-btn-sm"
          @click="sidebarOpen = false"
        >
          ✕
        </button>
      </div>

      <div class="sm-nav-section">
        <div class="sm-nav-section-header">
          <span class="sm-nav-section-title">Mein Unterricht</span>
          <button
            type="button"
            class="sm-btn sm-btn-sm"
            title="Neuen Unterricht anlegen"
            @click="openCreateCourseFromSidebar"
          >
            + Unterricht
          </button>
        </div>

        <div v-if="loadingCourses" class="sm-muted" style="padding: 6px 8px">Lade Unterricht …</div>
        <div v-else-if="courses.length === 0" class="sm-muted" style="padding: 6px 8px">
          Noch kein Unterricht angelegt.
        </div>
        <button
          v-for="c in courses"
          :key="c.id"
          type="button"
          class="sm-nav-item"
          :class="{ active: activeSection === 'course' && selectedCourseId === c.id }"
          @click="selectCourse(c.id)"
        >
          <span class="sm-nav-item-label">{{ c.groupDisplayName }} · {{ c.subject }}</span>
          <span class="sm-nav-count">{{ c.studentCount }}</span>
        </button>
      </div>

      <div v-if="config.isAdmin" class="sm-nav-section">
        <div class="sm-nav-section-header">
          <span class="sm-nav-section-title">Verwaltung</span>
        </div>
        <button
          type="button"
          class="sm-nav-item"
          :class="{ active: activeSection === 'students' }"
          @click="activeSection = 'students'; sidebarOpen = false"
        >
          <span class="sm-nav-item-label">Schülerliste (CSV)</span>
        </button>
        <button
          type="button"
          class="sm-nav-item"
          :class="{ active: activeSection === 'settings' }"
          @click="activeSection = 'settings'; sidebarOpen = false"
        >
          <span class="sm-nav-item-label">Einstellungen</span>
        </button>
      </div>
    </aside>

    <main class="sm-main" :class="{ 'sm-main-flush': inSplitView }">
      <div v-if="!inSplitView" class="sm-mobile-bar">
        <button type="button" class="sm-btn sm-btn-sm" @click="sidebarOpen = !sidebarOpen">
          ☰ Menü
        </button>
        <strong>{{ config.appLabel }}</strong>
      </div>

      <SettingsView v-if="activeSection === 'settings' && config.isAdmin" />
      <StudentsImportView v-else-if="activeSection === 'students' && config.isAdmin" />
      <TeacherHomeworkView
        v-else
        ref="teacherViewRef"
        :courses="courses"
        :groups="groups"
        :selected-course-id="selectedCourseId"
        :loading-courses="loadingCourses"
        :ai-enabled="!!config.aiEnabled"
        :talk-enabled="!!config.talkEnabled"
        :web-untis-enabled="!!config.webUntisEnabled"
        :bgbb-admin-enabled="!!config.bgbbAdminEnabled"
        @course-created="handleCourseCreated"
        @course-updated="handleCourseUpdated"
        @course-deleted="handleCourseDeleted"
        @split-view-change="inSplitView = $event"
      />
    </main>
  </div>
</template>
