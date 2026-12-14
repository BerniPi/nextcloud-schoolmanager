<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import { api } from '../api/client';
import { formatDueDate, formatFileSize, formatTimestamp, isDeadlineInPast, todayIsoDate } from '../utils/hue';
import { collectRoundMaterialsForAi, renderSubmissionFilesForAi } from '../utils/pdf-renderer';
import GradingSplitView from './GradingSplitView.vue';
import type {
  ClassGroup,
  Course,
  CourseMaterialFile,
  GradingPolicy,
  HueRound,
  StudentOption,
  SubmissionFile,
  TeacherSubmissionRow,
} from '../types';

const props = defineProps<{
  courses: Course[];
  groups: ClassGroup[];
  selectedCourseId: number | null;
  loadingCourses: boolean;
  aiEnabled?: boolean;
}>();

const emit = defineEmits<{
  courseCreated: [course: Course];
  courseUpdated: [course: Course];
  courseDeleted: [courseId: number];
  splitViewChange: [active: boolean];
}>();

type CourseModuleTab = 'hausuebungen' | 'mitarbeit' | 'tests' | 'ueberpruefungen' | 'noten';
const activeModule = ref<CourseModuleTab>('hausuebungen');

const moduleTabs: Array<{ id: CourseModuleTab; label: string; plannedDesc?: string }> = [
  { id: 'hausuebungen', label: 'Hausübungen' },
  {
    id: 'mitarbeit',
    label: 'Mitarbeit',
    plannedDesc: 'Wöchentliche Mitarbeitserfassung (+ / ~ / −) je Schüler und ISO-Kalenderwoche.',
  },
  {
    id: 'tests',
    label: 'Tests & Schularbeiten',
    plannedDesc: 'Punkte, Notenschlüssel, Klassenstatistik und Rücklauf-Fristen unterschriebener Arbeiten.',
  },
  {
    id: 'ueberpruefungen',
    label: 'Überprüfungen',
    plannedDesc: 'Punktuelle Mitarbeitsüberprüfungen, mündliche Wiederholungen und Beobachtungen.',
  },
  {
    id: 'noten',
    label: 'Noten & Frühwarnung',
    plannedDesc: 'Gewichteter Notenvorschlag, Semester-Endnoten, § 19 Abs. 4 SchUG Frühwarnungen und Exporte.',
  },
];

const error = ref<string | null>(null);
const successMsg = ref<string | null>(null);
const loadingRounds = ref(false);
const rounds = ref<HueRound[]>([]);

const activeRound = ref<HueRound | null>(null);
const submissions = ref<TeacherSubmissionRow[]>([]);
const gradingPolicy = ref<GradingPolicy | null>(null);
const loadingDetails = ref(false);
const splitViewStudentUid = ref<string | null>(null);
const submissionTab = ref<'to_return' | 'returned'>('to_return');
const submissionSearch = ref('');

const draftGrades = reactive<Record<string, { grade: number | null; comment: string; saving: boolean }>>({});

// Course modal (with flexible student picker)
const showCourseModal = ref(false);
const newCourse = reactive({ className: '', subject: '', schoolYear: '2026/27' });
const creatingCourse = ref(false);

// Edit students modal
const showEditStudentsModal = ref(false);
const savingStudents = ref(false);

// Shared student picker state
const pickerGroupFilter = ref<string>('');
const pickerSearch = ref<string>('');
const pickerSelectedUids = ref<string[]>([]);

// Round modal (Create & Edit)
const showRoundModal = ref(false);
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
const savingRound = ref(false);
const courseMaterials = ref<CourseMaterialFile[]>([]);
const courseMaterialFolder = ref('');
const loadingMaterials = ref(false);

// Teacher & Course AI Rules modal
const showAiPromptModal = ref(false);
const loadingAiPrompts = ref(false);
const savingAiPrompts = ref(false);
const courseAiPromptDraft = ref('');
const teacherAiPromptDraft = ref('');
const schoolDefaultAiPrompt = ref('');

const selectedCourse = computed(
  () => props.courses.find((c) => c.id === props.selectedCourseId) ?? null,
);

const pendingReturnCount = computed(
  () =>
    submissions.value.filter(
      (s) => (s.gradedAt !== null || s.grade !== null) && !s.returnedAt,
    ).length,
);

const toReturnCount = computed(() => submissions.value.filter((s) => !s.returnedAt).length);
const returnedCount = computed(() => submissions.value.filter((s) => !!s.returnedAt).length);

const filteredSubmissions = computed(() => {
  const q = submissionSearch.value.trim().toLowerCase();
  return submissions.value.filter((s) => {
    const isReturned = !!s.returnedAt;
    if (submissionTab.value === 'to_return' && isReturned) return false;
    if (submissionTab.value === 'returned' && !isReturned) return false;
    if (q !== '') {
      return s.displayName.toLowerCase().includes(q);
    }
    return true;
  });
});

const allStudentsMap = computed(() => {
  const map = new Map<string, StudentOption & { groupNames: string[] }>();
  for (const g of props.groups) {
    for (const s of g.students) {
      const existing = map.get(s.uid);
      if (existing) {
        if (!existing.groupNames.includes(g.displayName)) {
          existing.groupNames.push(g.displayName);
        }
      } else {
        map.set(s.uid, { ...s, groupNames: [g.displayName] });
      }
    }
  }
  return map;
});

const visiblePickerStudents = computed(() => {
  const q = pickerSearch.value.trim().toLowerCase();
  if (pickerGroupFilter.value === '' && q === '') {
    return [];
  }

  let list: Array<StudentOption & { groupNames: string[] }> = [];
  if (pickerGroupFilter.value === 'all' || (pickerGroupFilter.value === '' && q !== '')) {
    list = Array.from(allStudentsMap.value.values());
  } else {
    const group = props.groups.find((g) => g.id === pickerGroupFilter.value);
    if (group) {
      list = group.students.map((s) => allStudentsMap.value.get(s.uid) ?? { ...s, groupNames: [group.displayName] });
    }
  }

  if (q !== '') {
    list = list.filter(
      (s) => s.displayName.toLowerCase().includes(q) || s.uid.toLowerCase().includes(q),
    );
  }
  return list.sort((a, b) => a.displayName.localeCompare(b.displayName, 'de'));
});

watch(splitViewStudentUid, (val) => {
  emit('splitViewChange', val !== null);
});

watch(
  () => props.selectedCourseId,
  async () => {
    activeRound.value = null;
    splitViewStudentUid.value = null;
    submissions.value = [];
    await loadRounds();
  },
  { immediate: true },
);

function isUidSelected(uid: string): boolean {
  return pickerSelectedUids.value.includes(uid);
}

function toggleUid(uid: string) {
  if (isUidSelected(uid)) {
    pickerSelectedUids.value = pickerSelectedUids.value.filter((u) => u !== uid);
  } else {
    pickerSelectedUids.value = [...pickerSelectedUids.value, uid];
  }
}

function selectAllVisible() {
  const set = new Set(pickerSelectedUids.value);
  for (const s of visiblePickerStudents.value) {
    set.add(s.uid);
  }
  pickerSelectedUids.value = Array.from(set);
}

function deselectAllVisible() {
  const visibleSet = new Set(visiblePickerStudents.value.map((s) => s.uid));
  pickerSelectedUids.value = pickerSelectedUids.value.filter((u) => !visibleSet.has(u));
}

function chooseGroupFilter(groupId: string) {
  pickerGroupFilter.value = groupId;
  if (showCourseModal.value && groupId !== 'all' && !newCourse.className.trim()) {
    const g = props.groups.find((gr) => gr.id === groupId);
    if (g) newCourse.className = g.displayName;
  }
}

function openCreateCourseModal() {
  newCourse.className = '';
  newCourse.subject = '';
  pickerSearch.value = '';
  pickerGroupFilter.value = '';
  pickerSelectedUids.value = [];
  showCourseModal.value = true;
}

defineExpose({ openCreateCourseModal });

function openEditStudentsModal() {
  if (!selectedCourse.value) return;
  pickerSearch.value = '';
  pickerGroupFilter.value = 'all';
  pickerSelectedUids.value = [...(selectedCourse.value.studentUids ?? [])];
  showEditStudentsModal.value = true;
}

async function loadRounds() {
  if (!props.selectedCourseId) {
    rounds.value = [];
    return;
  }
  loadingRounds.value = true;
  error.value = null;
  try {
    const res = await api.getRounds(props.selectedCourseId);
    rounds.value = res.rounds;
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Hausübungen konnten nicht geladen werden.';
  } finally {
    loadingRounds.value = false;
  }
}

async function createCourse() {
  if (!newCourse.className.trim() || !newCourse.subject.trim() || pickerSelectedUids.value.length === 0) {
    error.value = 'Bitte Bezeichnung, Fach und mindestens einen Schüler angeben.';
    return;
  }
  creatingCourse.value = true;
  error.value = null;
  try {
    const res = await api.createCourse({
      className: newCourse.className.trim(),
      subject: newCourse.subject.trim(),
      schoolYear: newCourse.schoolYear.trim() || '2026/27',
      studentUids: pickerSelectedUids.value,
    });
    showCourseModal.value = false;
    emit('courseCreated', res.course);
    successMsg.value = `Kurs „${res.course.groupDisplayName} ${res.course.subject}“ (${res.course.studentCount} Schüler) angelegt.`;
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Kurs konnte nicht angelegt werden.';
  } finally {
    creatingCourse.value = false;
  }
}

async function deleteSelectedCourse() {
  if (!selectedCourse.value) return;
  const course = selectedCourse.value;
  if (!confirm(`Kurs „${course.groupDisplayName} · ${course.subject}“ inkl. aller Hausübungen und Abgaben wirklich löschen?`)) {
    return;
  }
  error.value = null;
  try {
    await api.deleteCourse(course.id);
    activeRound.value = null;
    splitViewStudentUid.value = null;
    submissions.value = [];
    emit('courseDeleted', course.id);
    successMsg.value = `Kurs „${course.groupDisplayName} · ${course.subject}“ gelöscht.`;
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Kurs konnte nicht gelöscht werden.';
  }
}

async function saveCourseStudents() {
  if (!selectedCourse.value || pickerSelectedUids.value.length === 0) {
    error.value = 'Bitte mindestens einen Schüler auswählen.';
    return;
  }
  savingStudents.value = true;
  error.value = null;
  try {
    const res = await api.updateCourseStudents(selectedCourse.value.id, pickerSelectedUids.value);
    emit('courseUpdated', res.course);
    showEditStudentsModal.value = false;
    await loadRounds();
    if (activeRound.value) {
      await openRound(activeRound.value);
    }
    successMsg.value = `Schülerliste aktualisiert (${res.course.studentCount} Schüler).`;
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Schülerliste konnte nicht gespeichert werden.';
  } finally {
    savingStudents.value = false;
  }
}

const todayDateStr = ref(todayIsoDate());
const isNewRoundDueInPast = computed(
  () => !editingRoundId.value && !!newRound.dueDate && isDeadlineInPast(newRound.dueDate, newRound.dueTime),
);

async function loadCourseMaterials() {
  if (!props.selectedCourseId) {
    courseMaterials.value = [];
    courseMaterialFolder.value = '';
    return;
  }
  loadingMaterials.value = true;
  try {
    const res = await api.getCourseMaterials(props.selectedCourseId);
    courseMaterials.value = res.files;
    courseMaterialFolder.value = res.folderPath;
  } catch {
    courseMaterials.value = [];
  } finally {
    loadingMaterials.value = false;
  }
}

function openCreateRoundModal() {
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
  showRoundModal.value = true;
  void loadCourseMaterials();
}

function openEditRoundModal(round: HueRound) {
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
  showRoundModal.value = true;
  void loadCourseMaterials();
}

async function saveRound() {
  if (!props.selectedCourseId || !newRound.title.trim() || !newRound.dueDate) return;
  if (isNewRoundDueInPast.value) {
    error.value = 'Das Abgabedatum darf beim Erstellen nicht in der Vergangenheit liegen.';
    return;
  }
  savingRound.value = true;
  error.value = null;
  try {
    const fd = new FormData();
    if (!editingRoundId.value) {
      fd.append('courseId', String(props.selectedCourseId));
    }
    fd.append('title', newRound.title.trim());
    fd.append('dueDate', newRound.dueDate);
    fd.append('maxPoints', String(Math.max(0, Math.min(1000, Math.trunc(Number(newRound.maxPoints) || 0)))));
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

    if (editingRoundId.value) {
      const res = await api.updateRound(editingRoundId.value, fd);
      const idx = rounds.value.findIndex((r) => r.id === res.round.id);
      if (idx !== -1) {
        rounds.value[idx] = res.round;
      }
      if (activeRound.value?.id === res.round.id) {
        await openRound(res.round);
      }
      successMsg.value = `Hausübung „${res.round.title}“ aktualisiert.`;
    } else {
      const res = await api.createRound(fd);
      rounds.value.unshift(res.round);
      successMsg.value = `Hausübung „${res.round.title}“ erstellt.`;
    }
    showRoundModal.value = false;
    angabeFile.value = null;
    solutionFile.value = null;
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Hausübung konnte nicht gespeichert werden.';
  } finally {
    savingRound.value = false;
  }
}

async function openRound(round: HueRound) {
  loadingDetails.value = true;
  splitViewStudentUid.value = null;
  submissionSearch.value = '';
  error.value = null;
  try {
    const res = await api.getRoundDetails(round.id);
    activeRound.value = res.round;
    submissions.value = res.submissions;
    gradingPolicy.value = res.gradingPolicy;
    const hasPending = res.submissions.some((s) => !s.returnedAt);
    submissionTab.value = hasPending ? 'to_return' : 'returned';
    for (const row of res.submissions) {
      draftGrades[row.studentUid] = {
        grade: row.grade,
        comment: row.comment ?? '',
        saving: false,
      };
    }
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Details konnten nicht geladen werden.';
  } finally {
    loadingDetails.value = false;
  }
}

async function deleteRound(round: HueRound) {
  if (!confirm(`Hausübung „${round.title}“ inkl. aller Abgaben wirklich löschen?`)) return;
  try {
    await api.deleteRound(round.id);
    rounds.value = rounds.value.filter((r) => r.id !== round.id);
    if (activeRound.value?.id === round.id) {
      activeRound.value = null;
      splitViewStudentUid.value = null;
      submissions.value = [];
    }
    successMsg.value = 'Hausübung gelöscht.';
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Löschen fehlgeschlagen.';
  }
}

async function saveGrade(row: TeacherSubmissionRow, explicitGrade?: number) {
  if (!activeRound.value) return;
  const maxPts = activeRound.value.maxPoints;
  const draft = draftGrades[row.studentUid];
  const grade = maxPts === 0 ? null : (explicitGrade ?? draft?.grade);
  if (maxPts > 0 && (grade === null || grade === undefined)) return;

  draft.grade = grade;
  draft.saving = true;
  error.value = null;

  try {
    const res = row.submissionId
      ? await api.gradeSubmission(row.submissionId, grade, draft.comment)
      : await api.gradeStudent(activeRound.value.id, row.studentUid, grade, draft.comment);

    const idx = submissions.value.findIndex((s) => s.studentUid === row.studentUid);
    if (idx !== -1) {
      submissions.value[idx] = {
        ...submissions.value[idx],
        submissionId: res.submission.submissionId,
        grade: res.submission.grade,
        comment: res.submission.comment,
        gradedAt: res.submission.gradedAt,
        returnedAt: res.submission.returnedAt,
        events: res.submission.events ?? submissions.value[idx].events,
      };
    }
    await loadRounds();
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Bewertung konnte nicht gespeichert werden.';
  } finally {
    draft.saving = false;
  }
}

async function returnSingle(row: TeacherSubmissionRow) {
  if (!row.submissionId) return;
  error.value = null;
  try {
    const res = await api.returnSubmission(row.submissionId);
    const idx = submissions.value.findIndex((s) => s.studentUid === row.studentUid);
    if (idx !== -1) {
      submissions.value[idx] = {
        ...submissions.value[idx],
        returnedAt: res.submission.returnedAt,
        events: res.submission.events ?? submissions.value[idx].events,
      };
    }
    await loadRounds();
    successMsg.value = `Hausübung an ${row.displayName} zurückgegeben.`;
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Rückgabe fehlgeschlagen.';
  }
}

async function returnAllInRound() {
  if (!activeRound.value || pendingReturnCount.value === 0) return;
  error.value = null;
  try {
    const res = await api.returnAllSubmissions(activeRound.value.id);
    await openRound(activeRound.value);
    await loadRounds();
    successMsg.value = `${res.returnedCount} bewertete Hausübung(en) zurückgegeben.`;
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Rückgabe fehlgeschlagen.';
  }
}

function openSplitView(studentUid?: string) {
  if (studentUid) {
    splitViewStudentUid.value = studentUid;
    return;
  }
  const firstPending = submissions.value.find((s) => s.fileName && s.grade === null && s.gradedAt === null);
  const firstSubmitted = submissions.value.find((s) => s.fileName);
  splitViewStudentUid.value =
    firstPending?.studentUid ?? firstSubmitted?.studentUid ?? submissions.value[0]?.studentUid ?? null;
}

const batchAiRunning = ref(false);
const batchAiCancelRequested = ref(false);
const batchAiProgress = ref<{ done: number; total: number; currentName: string } | null>(null);

const ungradedSubmittedRows = computed(() =>
  submissions.value.filter(
    (s) =>
      s.submissionId &&
      (s.fileName || (s.files && s.files.length > 0)) &&
      s.grade === null &&
      s.gradedAt === null &&
      !s.returnedAt,
  ),
);

function rowFilesForAi(row: TeacherSubmissionRow): Array<{ url: string; fileName: string }> {
  if (row.files && row.files.length > 0) {
    return row.files.map((f: SubmissionFile) => ({
      url:
        f.id > 0
          ? api.submissionFileDownloadUrl(f.id)
          : api.submissionDownloadUrl(row.submissionId!),
      fileName: f.fileName,
    }));
  }
  if (row.fileName && row.submissionId) {
    return [{ url: api.submissionDownloadUrl(row.submissionId), fileName: row.fileName }];
  }
  return [];
}

async function runBatchAiReview() {
  if (!activeRound.value || batchAiRunning.value) return;
  const targets = ungradedSubmittedRows.value;
  if (targets.length === 0) return;

  batchAiRunning.value = true;
  batchAiCancelRequested.value = false;
  error.value = null;
  successMsg.value = null;
  let reviewedCount = 0;

  try {
    const roundRef = activeRound.value;
    const refs = await collectRoundMaterialsForAi(roundRef, {
      angabeUrl: api.angabeDownloadUrl(roundRef.id),
      solutionUrl: api.solutionDownloadUrl(roundRef.id),
      listMaterials: async () => (await api.getCourseMaterials(roundRef.courseId)).files,
      materialUrl: (name) => api.courseMaterialDownloadUrl(roundRef.courseId, name),
    });

    for (let i = 0; i < targets.length; i++) {
      if (batchAiCancelRequested.value) break;
      const row = targets[i];
      batchAiProgress.value = { done: i, total: targets.length, currentName: row.displayName };

      const files = rowFilesForAi(row);
      if (files.length === 0 || !row.submissionId) continue;

      const rendered = await renderSubmissionFilesForAi(files);
      const res = await api.aiReviewSubmission(row.submissionId, {
        images: rendered.images,
        text: rendered.text,
        angabeImages: refs.angabeImages,
        angabeText: refs.angabeText,
        solutionImages: refs.solutionImages,
        solutionText: refs.solutionText,
      });
      const idx = submissions.value.findIndex((s) => s.studentUid === row.studentUid);
      if (idx !== -1) {
        submissions.value[idx] = res.submission;
      }
      draftGrades[row.studentUid] = {
        grade: res.submission.grade,
        comment: res.submission.comment ?? '',
        saving: false,
      };
      reviewedCount++;
    }
    await loadRounds();
    successMsg.value = batchAiCancelRequested.value
      ? `KI-Vorkontrolle abgebrochen (${reviewedCount} Entwürfe gespeichert).`
      : `KI-Vorkontrolle abgeschlossen (${reviewedCount} Entwürfe gespeichert).`;
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'KI-Vorkontrolle fehlgeschlagen.';
  } finally {
    batchAiRunning.value = false;
    batchAiProgress.value = null;
  }
}

function handleSplitGraded(updated: TeacherSubmissionRow) {
  const idx = submissions.value.findIndex((s) => s.studentUid === updated.studentUid);
  if (idx !== -1) {
    submissions.value[idx] = updated;
  }
  draftGrades[updated.studentUid] = {
    grade: updated.grade,
    comment: updated.comment ?? '',
    saving: false,
  };
  void loadRounds();
}

function onAngabeChange(event: Event) {
  const input = event.target as HTMLInputElement;
  angabeFile.value = input.files?.[0] ?? null;
}

function onSolutionChange(event: Event) {
  const input = event.target as HTMLInputElement;
  solutionFile.value = input.files?.[0] ?? null;
}

async function openAiPromptModal() {
  if (!selectedCourse.value) return;
  courseAiPromptDraft.value = selectedCourse.value.aiPrompt ?? '';
  teacherAiPromptDraft.value = '';
  schoolDefaultAiPrompt.value = '';
  showAiPromptModal.value = true;
  loadingAiPrompts.value = true;
  try {
    const res = await api.getTeacherAiPrompt();
    teacherAiPromptDraft.value = res.teacherPrompt;
    schoolDefaultAiPrompt.value = res.defaultPrompt;
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'KI-Regeln konnten nicht geladen werden.';
  } finally {
    loadingAiPrompts.value = false;
  }
}

async function saveAiPrompts() {
  if (!selectedCourse.value) return;
  savingAiPrompts.value = true;
  error.value = null;
  try {
    const [courseRes] = await Promise.all([
      api.updateCourseAiPrompt(selectedCourse.value.id, courseAiPromptDraft.value),
      api.updateTeacherAiPrompt(teacherAiPromptDraft.value),
    ]);
    emit('courseUpdated', courseRes.course);
    showAiPromptModal.value = false;
    successMsg.value = 'KI-Korrekturregeln gespeichert.';
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'KI-Regeln konnten nicht gespeichert werden.';
  } finally {
    savingAiPrompts.value = false;
  }
}

const activeModuleMeta = computed(
  () => moduleTabs.find((t) => t.id === activeModule.value),
);
</script>

<template>
  <div>
    <div v-if="error" class="sm-alert sm-alert-error">{{ error }}</div>
    <div v-if="successMsg" class="sm-alert sm-alert-success">{{ successMsg }}</div>

    <!-- Split-view grading page (uses 100% width, hides sidebar) -->
    <GradingSplitView
      v-if="activeRound && splitViewStudentUid"
      :round="activeRound"
      :submissions="submissions"
      :initial-student-uid="splitViewStudentUid"
      :grading-policy="gradingPolicy"
      :ai-enabled="aiEnabled"
      @close="splitViewStudentUid = null"
      @graded="handleSplitGraded"
    />

    <template v-else-if="loadingCourses">
      <div class="sm-card sm-muted">Lade Kurse …</div>
    </template>

    <template v-else-if="!selectedCourse">
      <div class="sm-card">
        <h2 style="margin: 0 0 8px; font-size: 19px">Willkommen bei SchoolManager</h2>
        <p class="sm-muted" style="margin: 0 0 14px">
          Lege deinen ersten Kurs (Klasse/Gruppe + Fach) an, um Hausübungen zu stellen und Abgaben einzusammeln.
        </p>
        <button class="sm-btn sm-btn-primary" @click="openCreateCourseModal">
          + Ersten Kurs anlegen
        </button>
      </div>
    </template>

    <template v-else>
      <!-- Course header & module tabs -->
      <div class="sm-course-header">
        <div>
          <h2>{{ selectedCourse.groupDisplayName }} · {{ selectedCourse.subject }}</h2>
          <div class="sm-muted">
            Schuljahr {{ selectedCourse.schoolYear }} · {{ selectedCourse.studentCount }} Schüler
          </div>
        </div>

        <div class="sm-flex-gap">
          <button v-if="aiEnabled" type="button" class="sm-btn sm-btn-sm" @click="openAiPromptModal">
            KI-Regeln
          </button>
          <button class="sm-btn sm-btn-sm" @click="openEditStudentsModal">
            Schüler ({{ selectedCourse.studentCount }})
          </button>
          <button class="sm-btn sm-btn-danger sm-btn-sm" @click="deleteSelectedCourse">
            Kurs löschen
          </button>
          <button
            v-if="activeModule === 'hausuebungen' && !activeRound"
            class="sm-btn sm-btn-primary sm-btn-sm"
            @click="openCreateRoundModal"
          >
            + Neue Hausübung
          </button>
        </div>
      </div>

      <div class="sm-course-tabs">
        <button
          v-for="tab in moduleTabs"
          :key="tab.id"
          type="button"
          class="sm-course-tab"
          :class="{ active: activeModule === tab.id }"
          @click="activeModule = tab.id; if (tab.id !== 'hausuebungen') activeRound = null"
        >
          {{ tab.label }}
        </button>
      </div>

      <!-- Planned Notenmanager modules -->
      <div v-if="activeModule !== 'hausuebungen'" class="sm-card">
        <h3 style="margin: 0 0 6px; font-size: 17px">{{ activeModuleMeta?.label }}</h3>
        <p class="sm-muted" style="margin: 0 0 10px">{{ activeModuleMeta?.plannedDesc }}</p>
        <span class="sm-badge sm-badge-open">Geplant für den nächsten Ausbauschritt</span>
      </div>

      <!-- Round detail view -->
      <template v-else-if="activeRound">
        <div class="sm-card">
          <div class="sm-row-between" style="margin-bottom: 10px">
            <div>
              <button class="sm-btn sm-btn-sm" style="margin-bottom: 8px" @click="activeRound = null">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                  <line x1="19" y1="12" x2="5" y2="12" />
                  <polyline points="12 19 5 12 12 5" />
                </svg>
                <span>Zurück zur Übersicht</span>
              </button>
              <h3 style="margin: 0; font-size: 18px">{{ activeRound.title }}</h3>
              <div class="sm-muted">
                Frist: {{ formatDueDate(activeRound.dueDate, activeRound.dueTime) }}
                <span v-if="activeRound.allowLate === false" class="sm-badge sm-badge-late" style="margin-left: 6px">
                  Keine verspätete Abgabe
                </span>
              </div>
            </div>

            <div class="sm-flex-gap">
              <button
                v-if="pendingReturnCount > 0"
                class="sm-btn sm-btn-sm"
                @click="returnAllInRound"
              >
                Alle bewerteten zurückgeben ({{ pendingReturnCount }})
              </button>
              <button
                v-if="aiEnabled && ungradedSubmittedRows.length > 0 && !batchAiRunning"
                type="button"
                class="sm-btn sm-btn-sm"
                @click="runBatchAiReview"
              >
                Unbewertete mit KI prüfen ({{ ungradedSubmittedRows.length }})
              </button>
              <button
                v-if="batchAiRunning"
                type="button"
                class="sm-btn sm-btn-danger sm-btn-sm"
                @click="batchAiCancelRequested = true"
              >
                KI-Prüfung abbrechen
              </button>
              <button
                v-if="submissions.length > 0"
                class="sm-btn sm-btn-primary sm-btn-sm"
                @click="openSplitView()"
              >
                Korrektur-Ansicht öffnen
              </button>
              <a
                v-if="activeRound.hasAngabe"
                class="sm-btn sm-btn-sm"
                :href="api.angabeDownloadUrl(activeRound.id)"
                target="_blank"
                rel="noopener"
              >
                Angabe öffnen
              </a>
              <a
                v-if="activeRound.hasSolution"
                class="sm-btn sm-btn-sm"
                :href="api.solutionDownloadUrl(activeRound.id)"
                target="_blank"
                rel="noopener"
              >
                Musterlösung öffnen
              </a>
              <button class="sm-btn sm-btn-sm" @click="openEditRoundModal(activeRound)">
                Bearbeiten
              </button>
              <button class="sm-btn sm-btn-danger sm-btn-sm" @click="deleteRound(activeRound)">
                Hausübung löschen
              </button>
            </div>
          </div>

          <p v-if="activeRound.description" style="margin: 0 0 12px; white-space: pre-wrap">
            {{ activeRound.description }}
          </p>

          <div v-if="batchAiProgress" class="sm-alert sm-alert-success" style="margin-bottom: 12px">
            KI prüft {{ batchAiProgress.done + 1 }} / {{ batchAiProgress.total }}: <strong>{{ batchAiProgress.currentName }}</strong> …
          </div>

          <div v-if="activeRound.maxPoints === 0" class="sm-muted" style="margin-bottom: 12px">
            Bewertung: <strong>Ohne Punkte</strong> (nur Rückmeldung / Kommentar).
          </div>
          <div v-else-if="gradingPolicy" class="sm-muted" style="margin-bottom: 12px">
            Bewertungsregel: 0–{{ activeRound.maxPoints }} Punkte (Vollständigkeit), Verspätungsabzug
            −{{ gradingPolicy.latePenaltyPoints }} erst bei Abgabe &gt; {{ gradingPolicy.lateGraceHours }} h nach Frist.
          </div>

          <div v-if="loadingDetails" class="sm-muted">Lade Schülerliste …</div>

          <template v-else>
            <div class="sm-row-between" style="margin-bottom: 10px">
              <div class="sm-course-tabs" style="margin-bottom: 0; border-bottom: 0">
                <button
                  type="button"
                  class="sm-course-tab"
                  :class="{ active: submissionTab === 'to_return' }"
                  @click="submissionTab = 'to_return'"
                >
                  Zurückzugeben ({{ toReturnCount }})
                </button>
                <button
                  type="button"
                  class="sm-course-tab"
                  :class="{ active: submissionTab === 'returned' }"
                  @click="submissionTab = 'returned'"
                >
                  Zurückgegeben ({{ returnedCount }})
                </button>
              </div>

              <input
                v-model="submissionSearch"
                type="search"
                class="sm-input"
                style="max-width: 240px"
                placeholder="Schüler suchen …"
              />
            </div>

            <div class="sm-table-wrap">
            <table class="sm-table">
              <thead>
                <tr>
                  <th>Schüler</th>
                  <th>Status</th>
                  <th>Abgabe</th>
                  <th>Punkte</th>
                  <th>Kommentar</th>
                  <th></th>
                </tr>
              </thead>
              <tbody>
                <tr v-if="filteredSubmissions.length === 0">
                  <td colspan="6" class="sm-muted" style="text-align: center; padding: 18px">
                    Keine Einträge in dieser Ansicht.
                  </td>
                </tr>
                <tr v-for="row in filteredSubmissions" :key="row.studentUid">
                  <td>
                    <button
                      type="button"
                      class="sm-link-btn"
                      style="text-decoration: none; color: var(--sm-text); font-weight: 600"
                      @click="openSplitView(row.studentUid)"
                    >
                      {{ row.displayName }}
                    </button>
                  </td>
                  <td>
                    <span v-if="!row.fileName" class="sm-badge sm-badge-missing">Fehlt</span>
                    <span v-else-if="row.late" class="sm-badge sm-badge-late">Verspätet</span>
                    <span v-else class="sm-badge sm-badge-submitted">Abgegeben</span>
                  </td>
                  <td>
                    <template v-if="row.files && row.files.length > 0">
                      <div style="display: flex; flex-wrap: wrap; gap: 4px; margin-bottom: 4px">
                        <a
                          v-for="f in row.files"
                          :key="f.id || f.fileName"
                          class="sm-btn sm-btn-sm"
                          :href="
                            f.id > 0
                              ? api.submissionFileDownloadUrl(f.id)
                              : api.submissionDownloadUrl(row.submissionId!)
                          "
                          target="_blank"
                          rel="noopener"
                        >
                          {{ f.fileName }}
                        </a>
                      </div>
                      <div class="sm-muted">{{ formatTimestamp(row.uploadedAt) }}</div>
                    </template>
                    <template v-else-if="row.fileName && row.submissionId">
                      <a
                        class="sm-btn sm-btn-sm"
                        :href="api.submissionDownloadUrl(row.submissionId)"
                        target="_blank"
                        rel="noopener"
                      >
                        {{ row.fileName }}
                      </a>
                      <div class="sm-muted">
                        {{ formatTimestamp(row.uploadedAt) }}
                        <span v-if="row.fileSize"> · {{ formatFileSize(row.fileSize) }}</span>
                      </div>
                    </template>
                    <span v-else class="sm-muted">–</span>
                  </td>
                  <td>
                    <span v-if="activeRound.maxPoints === 0" class="sm-muted">Ohne Punkte</span>
                    <div v-else-if="activeRound.maxPoints <= 5" class="sm-grade-pills">
                      <button
                        v-for="pts in Array.from({ length: activeRound.maxPoints + 1 }, (_, i) => i)"
                        :key="pts"
                        type="button"
                        class="sm-grade-pill"
                        :class="{ selected: draftGrades[row.studentUid]?.grade === pts }"
                        :disabled="draftGrades[row.studentUid]?.saving"
                        @click="saveGrade(row, pts)"
                      >
                        {{ pts }}
                      </button>
                    </div>
                    <div v-else class="sm-flex-gap" style="flex-wrap: nowrap">
                      <input
                        v-model.number="draftGrades[row.studentUid].grade"
                        type="number"
                        min="0"
                        :max="activeRound.maxPoints"
                        class="sm-input"
                        style="width: 72px"
                        @keydown.enter.prevent="saveGrade(row)"
                      />
                      <span class="sm-muted">/ {{ activeRound.maxPoints }}</span>
                    </div>
                  </td>
                  <td style="min-width: 200px">
                    <input
                      v-model="draftGrades[row.studentUid].comment"
                      type="text"
                      class="sm-input"
                      placeholder="Kommentar …"
                      maxlength="1000"
                      @keydown.enter.prevent="saveGrade(row)"
                    />
                  </td>
                  <td>
                    <div class="sm-flex-gap" style="flex-wrap: nowrap">
                      <button
                        class="sm-btn sm-btn-sm"
                        :disabled="
                          (activeRound.maxPoints > 0 && draftGrades[row.studentUid]?.grade === null) ||
                          draftGrades[row.studentUid]?.saving
                        "
                        @click="saveGrade(row)"
                      >
                        {{ draftGrades[row.studentUid]?.saving ? '…' : 'Speichern' }}
                      </button>
                      <button
                        v-if="(row.gradedAt !== null || row.grade !== null) && !row.returnedAt && row.submissionId"
                        class="sm-btn sm-btn-sm"
                        @click="returnSingle(row)"
                      >
                        Zurückgeben
                      </button>
                      <span
                        v-else-if="row.returnedAt"
                        class="sm-badge sm-badge-submitted"
                        title="Für Schüler sichtbar"
                      >
                        Zurückgegeben
                      </span>
                      <button
                        class="sm-btn sm-btn-primary sm-btn-sm"
                        @click="openSplitView(row.studentUid)"
                      >
                        Prüfen
                      </button>
                    </div>
                  </td>
                </tr>
              </tbody>
            </table>
            </div>
          </template>
        </div>
      </template>

      <!-- Rounds list -->
      <template v-else>
        <div v-if="loadingRounds" class="sm-card sm-muted">Lade Hausübungen …</div>
        <div v-else-if="rounds.length === 0" class="sm-card sm-muted">
          Noch keine Hausübungen in {{ selectedCourse.groupDisplayName }} · {{ selectedCourse.subject }}.
        </div>

        <div v-for="round in rounds" :key="round.id" class="sm-card">
          <div class="sm-row-between">
            <div>
              <h3 style="margin: 0 0 4px; font-size: 17px">{{ round.title }}</h3>
              <div class="sm-muted">
                Frist: {{ formatDueDate(round.dueDate, round.dueTime) }}
                <span v-if="round.allowLate === false" class="sm-badge sm-badge-late" style="margin-left: 6px">
                  Keine verspätete Abgabe
                </span>
                <span v-if="round.stats">
                  · Abgaben: <strong>{{ round.stats.uploaded }}/{{ round.stats.students }}</strong>
                  · Bewertet: <strong>{{ round.stats.graded }}/{{ round.stats.students }}</strong>
                  <span v-if="round.stats.returned !== undefined">
                    · Zurückgegeben: <strong>{{ round.stats.returned }}/{{ round.stats.students }}</strong>
                  </span>
                  <span v-if="round.stats.late > 0" style="color: #8a4600">
                    · {{ round.stats.late }} verspätet
                  </span>
                </span>
              </div>
            </div>
            <div class="sm-flex-gap">
              <button class="sm-btn sm-btn-primary sm-btn-sm" @click="openRound(round)">
                Abgaben prüfen
              </button>
              <button class="sm-btn sm-btn-sm" @click="openEditRoundModal(round)">
                Bearbeiten
              </button>
              <button class="sm-btn sm-btn-danger sm-btn-sm" @click="deleteRound(round)">
                Löschen
              </button>
            </div>
          </div>
        </div>
      </template>
    </template>

    <!-- Create Course Modal -->
    <div v-if="showCourseModal" class="sm-modal-backdrop" @click.self="showCourseModal = false">
      <div class="sm-modal" style="max-width: 620px">
        <h2>Neuen Kurs anlegen</h2>
        <form @submit.prevent="createCourse">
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

          <div class="sm-field">
            <label>Schüler auswählen ({{ pickerSelectedUids.length }} ausgewählt)</label>
            <div class="sm-tabs" style="margin-bottom: 8px">
              <button
                type="button"
                class="sm-tab"
                :class="{ active: pickerGroupFilter === 'all' }"
                @click="chooseGroupFilter('all')"
              >
                Alle Klassen
              </button>
              <button
                v-for="g in groups"
                :key="g.id"
                type="button"
                class="sm-tab"
                :class="{ active: pickerGroupFilter === g.id }"
                @click="chooseGroupFilter(g.id)"
              >
                {{ g.displayName }} ({{ g.studentCount }})
              </button>
            </div>

            <div class="sm-flex-gap" style="margin-bottom: 8px">
              <input
                v-model="pickerSearch"
                type="search"
                class="sm-input"
                style="flex: 1"
                placeholder="Schüler suchen …"
              />
              <button type="button" class="sm-btn sm-btn-sm" @click="selectAllVisible">
                Alle auswählen
              </button>
              <button type="button" class="sm-btn sm-btn-sm" @click="deselectAllVisible">
                Auswahl aufheben
              </button>
            </div>

            <div
              style="max-height: 220px; overflow-y: auto; border: 1px solid var(--sm-border-dark); border-radius: 8px; padding: 6px"
            >
              <div v-if="pickerGroupFilter === '' && pickerSearch.trim() === ''" class="sm-muted" style="padding: 8px">
                Bitte oben eine Klasse wählen oder einen Namen suchen.
              </div>
              <div v-else-if="visiblePickerStudents.length === 0" class="sm-muted" style="padding: 8px">
                Keine Schüler in dieser Auswahl gefunden. Bitte zuerst im Tab „Schülerliste“ eine CSV-Datei importieren.
              </div>
              <label
                v-for="st in visiblePickerStudents"
                :key="st.uid"
                style="display: flex; align-items: center; gap: 8px; padding: 5px 6px; cursor: pointer; font-weight: 400; margin: 0"
              >
                <input
                  type="checkbox"
                  :checked="isUidSelected(st.uid)"
                  @change="toggleUid(st.uid)"
                />
                <span style="flex: 1">{{ st.displayName }}</span>
                <span class="sm-muted">{{ st.groupNames.join(', ') }}</span>
              </label>
            </div>
          </div>

          <div class="sm-flex-gap" style="justify-content: flex-end; margin-top: 16px">
            <button type="button" class="sm-btn" @click="showCourseModal = false">Abbrechen</button>
            <button
              type="submit"
              class="sm-btn sm-btn-primary"
              :disabled="creatingCourse || pickerSelectedUids.length === 0"
            >
              {{ creatingCourse ? 'Speichern …' : 'Kurs anlegen' }}
            </button>
          </div>
        </form>
      </div>
    </div>

    <!-- Edit Course Students Modal -->
    <div v-if="showEditStudentsModal && selectedCourse" class="sm-modal-backdrop" @click.self="showEditStudentsModal = false">
      <div class="sm-modal" style="max-width: 620px">
        <h2>Schüler in {{ selectedCourse.groupDisplayName }} · {{ selectedCourse.subject }}</h2>
        <div class="sm-field">
          <label>Schülerliste ({{ pickerSelectedUids.length }} ausgewählt)</label>
          <div class="sm-tabs" style="margin-bottom: 8px">
            <button
              type="button"
              class="sm-tab"
              :class="{ active: pickerGroupFilter === 'all' }"
              @click="pickerGroupFilter = 'all'"
            >
              Alle Klassen
            </button>
            <button
              v-for="g in groups"
              :key="g.id"
              type="button"
              class="sm-tab"
              :class="{ active: pickerGroupFilter === g.id }"
              @click="pickerGroupFilter = g.id"
            >
              {{ g.displayName }} ({{ g.studentCount }})
            </button>
          </div>

          <div class="sm-flex-gap" style="margin-bottom: 8px">
            <input
              v-model="pickerSearch"
              type="search"
              class="sm-input"
              style="flex: 1"
              placeholder="Schüler suchen …"
            />
            <button type="button" class="sm-btn sm-btn-sm" @click="selectAllVisible">
              Alle auswählen
            </button>
            <button type="button" class="sm-btn sm-btn-sm" @click="deselectAllVisible">
              Auswahl aufheben
            </button>
          </div>

          <div
            style="max-height: 260px; overflow-y: auto; border: 1px solid var(--sm-border-dark); border-radius: 8px; padding: 6px"
          >
            <div v-if="visiblePickerStudents.length === 0" class="sm-muted" style="padding: 8px">
              Keine Schüler in dieser Auswahl gefunden.
            </div>
            <label
              v-for="st in visiblePickerStudents"
              :key="st.uid"
              style="display: flex; align-items: center; gap: 8px; padding: 5px 6px; cursor: pointer; font-weight: 400; margin: 0"
            >
              <input
                type="checkbox"
                :checked="isUidSelected(st.uid)"
                @change="toggleUid(st.uid)"
              />
              <span style="flex: 1">{{ st.displayName }}</span>
              <span class="sm-muted">{{ st.groupNames.join(', ') }}</span>
            </label>
          </div>
        </div>

        <div class="sm-flex-gap" style="justify-content: flex-end; margin-top: 16px">
          <button type="button" class="sm-btn" @click="showEditStudentsModal = false">Abbrechen</button>
          <button
            type="button"
            class="sm-btn sm-btn-primary"
            :disabled="savingStudents || pickerSelectedUids.length === 0"
            @click="saveCourseStudents"
          >
            {{ savingStudents ? 'Speichern …' : 'Schülerliste speichern' }}
          </button>
        </div>
      </div>
    </div>

    <!-- Create / Edit Round Modal -->
    <div v-if="showRoundModal" class="sm-modal-backdrop" @click.self="showRoundModal = false">
      <div class="sm-modal">
        <h2>{{ editingRoundId ? 'Hausübung bearbeiten' : 'Neue Hausübung stellen' }}</h2>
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
            <button type="button" class="sm-btn" @click="showRoundModal = false">Abbrechen</button>
            <button type="submit" class="sm-btn sm-btn-primary" :disabled="savingRound || isNewRoundDueInPast">
              {{
                savingRound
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

    <!-- Teacher & Course AI Rules Modal -->
    <div v-if="showAiPromptModal && selectedCourse" class="sm-modal-backdrop" @click.self="showAiPromptModal = false">
      <div class="sm-modal" style="max-width: 640px">
        <h2>KI-Korrekturregeln</h2>
        <p class="sm-muted" style="margin: 0 0 12px; font-size: 13px">
          Reihenfolge: <strong>1. Kurs-Regeln</strong> (falls ausgefüllt) → <strong>2. Deine Standard-Regeln</strong> → <strong>3. Schul-Standard</strong>.
          Das JSON-Ausgabeformat wird automatisch ergänzt.
        </p>

        <div v-if="loadingAiPrompts" class="sm-muted">Lade Regeln …</div>
        <form v-else @submit.prevent="saveAiPrompts">
          <div class="sm-field">
            <label>Regeln nur für diesen Kurs ({{ selectedCourse.groupDisplayName }} · {{ selectedCourse.subject }})</label>
            <textarea
              v-model="courseAiPromptDraft"
              class="sm-textarea"
              rows="4"
              placeholder="Leer lassen, um deine Standard-Regeln zu verwenden. z. B. In Mathematik zählt der Rechenweg; bei fehlendem Lösungsweg max. 1 Punkt."
            ></textarea>
          </div>

          <div class="sm-field">
            <label>Meine Standard-Regeln (für alle meine Kurse ohne eigene Kurs-Regel)</label>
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
            <button type="button" class="sm-btn" @click="showAiPromptModal = false">Abbrechen</button>
            <button type="submit" class="sm-btn sm-btn-primary" :disabled="savingAiPrompts">
              {{ savingAiPrompts ? 'Speichern …' : 'KI-Regeln speichern' }}
            </button>
          </div>
        </form>
      </div>
    </div>
  </div>
</template>
