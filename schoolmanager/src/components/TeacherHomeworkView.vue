<script setup lang="ts">
import { computed, provide, reactive, ref, watch } from 'vue';
import { api } from '../api/client';
import { formatDueDate, formatFileSize, formatTimestamp } from '../utils/hue';
import { formatDateDe } from '../utils/grades';
import { parseThreshold } from '../utils/assessment-grade';
import { focusNeighbourPoints, pointsNavigationStep } from '../utils/points-navigation';
import { createSaveQueue, hasBadInput } from '../utils/save-queue';
import { loadPdfRenderer } from '../utils/pdf-loader';
import { STUDENT_INFO_KEY } from '../utils/student-info-context';
import { openOrCreateCourseTalkRoom, openTabOrFallback } from '../utils/talk';
import GradingSplitView from './GradingSplitView.vue';
import HomeworkMatrixModule from './modules/HomeworkMatrixModule.vue';
import MitarbeitModule from './modules/MitarbeitModule.vue';
import TestsModule from './modules/TestsModule.vue';
import UeberpruefungenModule from './modules/UeberpruefungenModule.vue';
import NotenModule from './modules/NotenModule.vue';
import FruehwarnungenModule from './modules/FruehwarnungenModule.vue';
import CourseSettingsModule from './modules/CourseSettingsModule.vue';
import SaveStatus from './modules/SaveStatus.vue';
import GradeTypesModal from './modals/GradeTypesModal.vue';
import AiRulesModal from './modals/AiRulesModal.vue';
import CourseModal from './modals/CourseModal.vue';
import CourseEmailsModal from './modals/CourseEmailsModal.vue';
import CourseTeachersModal from './modals/CourseTeachersModal.vue';
import EditStudentsModal from './modals/EditStudentsModal.vue';
import RoundModal from './modals/RoundModal.vue';
import StudentInfoModal from './modals/StudentInfoModal.vue';
import type {
  ClassGroup,
  Course,
  CourseTimetableResponse,
  GradingPolicy,
  HueRound,
  SubmissionFile,
  UntisLink,
  TeacherSubmissionRow,
} from '../types';

/** Projektname (fest); der Menüname in Nextcloud ist einstellbar (appLabel). */
const projectName = 'Unterrichtsmanager';

const props = defineProps<{
  courses: Course[];
  groups: ClassGroup[];
  selectedCourseId: number | null;
  loadingCourses: boolean;
  aiEnabled?: boolean;
  talkEnabled?: boolean;
  webUntisEnabled?: boolean;
  bgbbAdminEnabled?: boolean;
}>();

const emit = defineEmits<{
  courseCreated: [course: Course];
  courseUpdated: [course: Course];
  courseDeleted: [courseId: number];
  splitViewChange: [active: boolean];
}>();

type CourseModuleTab = 'hausuebungen' | 'mitarbeit' | 'tests' | 'ueberpruefungen' | 'noten' | 'fruehwarnungen' | 'einstellungen';
const activeModule = ref<CourseModuleTab>('hausuebungen');
const homeworkViewMode = ref<'matrix' | 'cards'>('matrix');
const matrixRefreshKey = ref(0);

// Nur die für den Kurs angehakten Notenarten anzeigen.
const moduleTabs = computed(() => {
  const types = selectedCourse.value?.gradeTypes ?? [];
  const tabs: Array<{ id: CourseModuleTab; label: string }> = [];
  if (types.includes('hausuebungen')) tabs.push({ id: 'hausuebungen', label: 'Hausübungen' });
  if (types.includes('mitarbeit')) tabs.push({ id: 'mitarbeit', label: 'Mitarbeit' });
  // Tests, Schularbeiten, mündliche Prüfungen und eigene Notenarten teilen sich den Reiter „Arbeiten“.
  const hasExams = types.includes('tests') || types.includes('schularbeiten') || types.includes('muendliche_pruefungen');
  if (hasExams || (selectedCourse.value?.customGradeTypes.length ?? 0) > 0) {
    tabs.push({ id: 'tests', label: 'Arbeiten' });
  }
  if (types.includes('ueberpruefungen')) tabs.push({ id: 'ueberpruefungen', label: 'Überprüfungen' });
  tabs.push({ id: 'noten', label: 'Noten' });
  tabs.push({ id: 'fruehwarnungen', label: 'Frühwarnungen' });
  tabs.push({ id: 'einstellungen', label: 'Einstellungen' });
  return tabs;
});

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

const draftGrades = reactive<Record<string, { grade: number | string | null; comment: string }>>({});
const queue = createSaveQueue();

// Course-/Schüler-Modals (Inhalte in modals/CourseModal.vue + modals/EditStudentsModal.vue)
const courseModalRef = ref<InstanceType<typeof CourseModal> | null>(null);
const editStudentsModalRef = ref<InstanceType<typeof EditStudentsModal> | null>(null);

// Round-Modal (Create & Edit) – Inhalt in modals/RoundModal.vue
const courseSettingsRef = ref<InstanceType<typeof CourseSettingsModule> | null>(null);
const gradeTypesModalRef = ref<InstanceType<typeof GradeTypesModal> | null>(null);
const courseTeachersModalRef = ref<InstanceType<typeof CourseTeachersModal> | null>(null);
const roundModalRef = ref<InstanceType<typeof RoundModal> | null>(null);

// Teacher & Course AI Rules modal (Inhalt in modals/AiRulesModal.vue)
const aiRulesModalRef = ref<InstanceType<typeof AiRulesModal> | null>(null);
const studentInfoModalRef = ref<InstanceType<typeof StudentInfoModal> | null>(null);
const courseEmailsModalRef = ref<InstanceType<typeof CourseEmailsModal> | null>(null);
const talkBusy = ref(false);
const fallbackCourseTalkUrl = ref<string | null>(null);
const webUntisActive = ref(!!props.webUntisEnabled);
const courseTimetable = ref<CourseTimetableResponse | null>(null);
let timetableRequest = 0;
// Vor den „immediate“-Watchern: Sie greifen sofort darauf zu.
const selectedCourse = computed(
  () => props.courses.find((c) => c.id === props.selectedCourseId) ?? null,
);

watch(
  () => props.webUntisEnabled,
  (val) => {
    webUntisActive.value = !!val;
  },
);

async function loadCourseTimetable() {
  // Sofort leeren: sonst stünden kurz die Stunden des vorigen Unterrichts da.
  courseTimetable.value = null;
  const request = ++timetableRequest;
  const course = selectedCourse.value;
  if (!course || !webUntisActive.value) {
    return;
  }
  try {
    const res = await api.getCourseTimetable(course.id);
    if (request === timetableRequest) courseTimetable.value = res;
  } catch {
    // Ohne Stundenplan bleibt alles andere nutzbar.
  }
}

watch(
  () => [props.selectedCourseId, webUntisActive.value] as const,
  () => {
    void loadCourseTimetable();
  },
  { immediate: true },
);

function handleWebUntisChanged(enabled: boolean) {
  webUntisActive.value = enabled;
  void loadCourseTimetable();
}

function handleUntisLinked(link: UntisLink, courseId: number) {
  const course = props.courses.find((c) => c.id === courseId);
  if (!course) return;
  emit('courseUpdated', { ...course, ...link });
  if (courseId === props.selectedCourseId) void loadCourseTimetable();
}

function openStudentInfo(studentUid: string, displayName?: string) {
  if (!selectedCourse.value) return;
  studentInfoModalRef.value?.open(selectedCourse.value, studentUid, displayName);
}

provide(STUDENT_INFO_KEY, openStudentInfo);

async function openCourseTalk() {
  const course = selectedCourse.value;
  if (!course || talkBusy.value) return;
  talkBusy.value = true;
  error.value = null;
  successMsg.value = null;
  fallbackCourseTalkUrl.value = null;

  const popup = window.open('about:blank', '_blank');
  if (popup) {
    try {
      popup.opener = null;
    } catch {
      // Cross-origin opener assignment may be blocked
    }
  }

  try {
    const res = await openOrCreateCourseTalkRoom(course.id, course.isOwner !== false);
    if (res.course) {
      emit('courseUpdated', res.course);
    }
    const navigated = openTabOrFallback(popup, res.url);
    if (!navigated) {
      fallbackCourseTalkUrl.value = res.url;
    }
    const parts: string[] = [];
    if (res.created) {
      parts.push(`Talk-Gruppe erstellt (${res.addedCount} Mitglieder hinzugefügt).`);
    } else if (res.addedCount > 0) {
      parts.push(`${res.addedCount} neue Mitglieder zur Talk-Gruppe hinzugefügt.`);
    }
    if (res.unlinkedStudentCount > 0) {
      parts.push(`${res.unlinkedStudentCount} Schüler ohne verknüpftes Nextcloud-Konto übersprungen.`);
    }
    if (parts.length > 0) {
      successMsg.value = parts.join(' ');
    }
  } catch (e) {
    if (popup && !popup.closed) {
      popup.close();
    }
    error.value = e instanceof Error ? e.message : 'Talk-Gruppe konnte nicht geöffnet werden.';
  } finally {
    talkBusy.value = false;
  }
}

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

watch(
  moduleTabs,
  (tabs) => {
    // Ohne Kurs (z. B. während des Ladens) den gewählten Tab behalten.
    if (!selectedCourse.value) return;
    if (!tabs.some((tab) => tab.id === activeModule.value)) activeModule.value = tabs[0].id;
  },
  { immediate: true },
);

let tabRequest = 0;
/**
 * Wechselt den Reiter. Beim Verlassen der Einstellungen erst laufende Speicherungen abwarten,
 * sonst laden „Noten“ und „Frühwarnungen“ noch mit den alten Gewichtungen.
 */
async function selectTab(tab: CourseModuleTab) {
  const request = ++tabRequest;
  if (tab === activeModule.value) {
    if (tab !== 'hausuebungen') activeRound.value = null;
    return;
  }
  const settings = courseSettingsRef.value;
  if (settings) {
    const unsaved = await settings.finishSaving();
    if (request !== tabRequest) return;
    if (unsaved.length > 0 && !window.confirm(`Nicht gespeichert:\n${unsaved.join('\n')}\n\nTrotzdem wechseln?`)) return;
  }
  activeModule.value = tab;
  if (tab !== 'hausuebungen') activeRound.value = null;
}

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

function openCreateCourseModal() {
  courseModalRef.value?.open();
}

defineExpose({ openCreateCourseModal });

function openEditStudentsModal() {
  if (!selectedCourse.value) return;
  editStudentsModalRef.value?.open(selectedCourse.value);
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

function handleCourseCreated(course: Course) {
  emit('courseCreated', course);
  successMsg.value = `Unterricht „${course.groupDisplayName} ${course.subject}“ (${course.studentCount} Schüler) angelegt.`;
}

async function deleteSelectedCourse() {
  if (!selectedCourse.value) return;
  const course = selectedCourse.value;
  if (!confirm(`Unterricht „${course.groupDisplayName} · ${course.subject}“ inkl. aller Hausübungen und Abgaben wirklich löschen?`)) {
    return;
  }
  error.value = null;
  try {
    await api.deleteCourse(course.id);
    activeRound.value = null;
    splitViewStudentUid.value = null;
    submissions.value = [];
    emit('courseDeleted', course.id);
    successMsg.value = `Unterricht „${course.groupDisplayName} · ${course.subject}“ gelöscht.`;
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Unterricht konnte nicht gelöscht werden.';
  }
}

async function handleCourseStudentsSaved(course: Course) {
  emit('courseUpdated', course);
  await loadRounds();
  if (activeRound.value) {
    await openRound(activeRound.value);
  }
  successMsg.value = `Schülerliste aktualisiert (${course.studentCount} Schüler).`;
}

function handleGradeTypesSaved(course: Course) {
  emit('courseUpdated', course);
  successMsg.value = 'Notenarten gespeichert.';
}

function openCreateRoundModal() {
  roundModalRef.value?.openCreate();
}

function openEditRoundModal(round: HueRound) {
  roundModalRef.value?.openEdit(round);
}

// Wendet das Ergebnis aus modals/RoundModal.vue auf die Rundenliste an.
async function handleRoundSaved(payload: { round: HueRound; created: boolean }) {
  const { round, created } = payload;
  error.value = null;
  if (created) {
    rounds.value.unshift(round);
    matrixRefreshKey.value++;
    successMsg.value = `Hausübung „${round.title}“ erstellt.`;
    return;
  }
  const idx = rounds.value.findIndex((r) => r.id === round.id);
  if (idx !== -1) {
    rounds.value[idx] = round;
  }
  matrixRefreshKey.value++;
  if (activeRound.value?.id === round.id) {
    await openRound(round);
  }
  successMsg.value = `Hausübung „${round.title}“ aktualisiert.`;
}

async function openRound(round: HueRound, initialStudentUid?: string) {
  await queue.idle();
  queue.reset();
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
      };
    }
    if (initialStudentUid) {
      openSplitView(initialStudentUid);
    }
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Details konnten nicht geladen werden.';
  } finally {
    loadingDetails.value = false;
  }
}

function handleMatrixRoundCreated(round: HueRound) {
  rounds.value.unshift(round);
  successMsg.value = `Hausübung „${round.title}“ angelegt.`;
}

function openRoundFromMatrix(roundId: number, studentUid?: string) {
  const round = rounds.value.find((r) => r.id === roundId);
  if (!round) return;
  void openRound(round, studentUid);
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

async function closeRound() {
  await queue.idle();
  const count = queue.state.errors.size;
  if (count > 0 && !confirm(`${count} ${count === 1 ? 'Eingabe ist' : 'Eingaben sind'} nicht gespeichert. Trotzdem zurück?`)) return;
  queue.reset();
  activeRound.value = null;
}

// Statistik der Runden erst aktualisieren, wenn alles gespeichert ist.
watch(
  () => queue.state.pending,
  (pending) => {
    if (pending === 0) void loadRounds();
  },
);

function gradeChanged(row: TeacherSubmissionRow): boolean {
  const draft = draftGrades[row.studentUid];
  if (!draft) return false;
  const pointsChanged = (activeRound.value?.maxPoints ?? 0) > 0 && parseThreshold(draft.grade) !== row.grade;
  return pointsChanged || draft.comment.trim() !== (row.comment ?? '');
}

function gradeError(row: TeacherSubmissionRow): string | null {
  const max = activeRound.value?.maxPoints ?? 0;
  if (max === 0) return null;
  const points = parseThreshold(draftGrades[row.studentUid]?.grade);
  if (points === null) return row.grade !== null ? `${row.displayName}: Bitte Punkte eingeben.` : null;
  if (points >= 0 && points <= max) return null;
  return `${row.displayName}: Punkte müssen zwischen 0 und ${max} liegen.`;
}

/** Kommentare ohne Punkte kann der Server nicht speichern; sie gehen mit den Punkten mit. */
function commentWaitsForPoints(row: TeacherSubmissionRow): boolean {
  const draft = draftGrades[row.studentUid];
  return (
    !!draft && (activeRound.value?.maxPoints ?? 0) > 0 && row.grade === null &&
    parseThreshold(draft.grade) === null && draft.comment.trim() !== ''
  );
}

/** Speichert geänderte Werte eines Schülers; false bei ungültiger Eingabe. */
function saveGrade(row: TeacherSubmissionRow, options: { event?: Event; force?: boolean } = {}): boolean {
  const round = activeRound.value;
  if (!round) return true;
  const key = row.studentUid;
  const invalid = hasBadInput(options.event) ? `${row.displayName}: Punkte sind keine gültige Zahl.` : gradeError(row);
  if (invalid) {
    queue.fail(key, invalid);
    return false;
  }
  const missingPoints = round.maxPoints > 0 && parseThreshold(draftGrades[key]?.grade) === null;
  if (missingPoints || (!options.force && !gradeChanged(row))) {
    queue.clear(key);
    return true;
  }
  void queue.enqueue(key, () => sendGrade(round, key, options.force === true));
  return true;
}

function selectPoints(row: TeacherSubmissionRow, points: number) {
  draftGrades[row.studentUid].grade = points;
  saveGrade(row);
}

async function sendGrade(round: HueRound, studentUid: string, force: boolean) {
  const row = submissions.value.find((s) => s.studentUid === studentUid);
  const draft = draftGrades[studentUid];
  if (activeRound.value?.id !== round.id || !row || !draft || (!force && !gradeChanged(row))) return;
  const invalid = gradeError(row);
  if (invalid) throw new Error(invalid);

  const sent = { grade: draft.grade, comment: draft.comment };
  const rawGrade = round.maxPoints === 0 ? null : parseThreshold(sent.grade);
  const grade = rawGrade === null ? null : Math.round(rawGrade * 100) / 100;
  try {
    const { submission } = row.submissionId
      ? await api.gradeSubmission(row.submissionId, grade, sent.comment)
      : await api.gradeStudent(round.id, studentUid, grade, sent.comment);
    if (activeRound.value?.id !== round.id) return;

    const idx = submissions.value.findIndex((s) => s.studentUid === studentUid);
    if (idx !== -1) {
      submissions.value[idx] = {
        ...submissions.value[idx],
        submissionId: submission.submissionId,
        grade: submission.grade,
        comment: submission.comment,
        gradedAt: submission.gradedAt,
        returnedAt: submission.returnedAt,
        events: submission.events ?? submissions.value[idx].events,
      };
    }
    // Seither geänderte Felder nicht überschreiben.
    if (draft.grade === sent.grade) draft.grade = submission.grade;
    if (draft.comment === sent.comment) draft.comment = submission.comment ?? '';
  } catch (e) {
    throw new Error(`${row.displayName}: ${e instanceof Error ? e.message : 'Bewertung konnte nicht gespeichert werden.'}`);
  }
}

function onPointsKeydown(event: KeyboardEvent, row: TeacherSubmissionRow) {
  const step = pointsNavigationStep(event);
  if (step === null) return;
  event.preventDefault();
  // Bei ungültigen Punkten im Feld bleiben.
  if (saveGrade(row, { event })) focusNeighbourPoints(event.currentTarget as HTMLInputElement, step);
}

async function returnSingle(row: TeacherSubmissionRow) {
  await queue.idle();
  // Nie mit einer noch nicht gespeicherten Bewertung zurückgeben.
  if (!row.submissionId || queue.state.errors.has(row.studentUid)) return;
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
  await queue.idle();
  if (!activeRound.value || pendingReturnCount.value === 0) return;
  if (queue.state.errors.size > 0) {
    error.value = 'Bitte zuerst die nicht gespeicherten Eingaben korrigieren.';
    return;
  }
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

async function openSplitView(studentUid?: string) {
  await queue.idle();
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
  await queue.idle();
  const targets = ungradedSubmittedRows.value;
  if (targets.length === 0) return;

  batchAiRunning.value = true;
  batchAiCancelRequested.value = false;
  error.value = null;
  successMsg.value = null;
  let reviewedCount = 0;

  try {
    const pdf = await loadPdfRenderer();
    const roundRef = activeRound.value;
    const refs = await pdf.collectRoundMaterialsForAi(roundRef, {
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

      const rendered = await pdf.renderSubmissionFilesForAi(files);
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
  };
  void loadRounds();
}

function openAiPromptModal() {
  if (!selectedCourse.value) return;
  aiRulesModalRef.value?.open(selectedCourse.value);
}

function handleAiRulesSaved(course: Course) {
  emit('courseUpdated', course);
  successMsg.value = 'KI-Korrekturregeln gespeichert.';
}
</script>

<template>
  <div>
    <div v-if="error" class="sm-alert sm-alert-error">{{ error }}</div>
    <div v-if="successMsg" class="sm-alert sm-alert-success">{{ successMsg }}</div>
    <div v-if="fallbackCourseTalkUrl" class="sm-alert sm-alert-success">
      Popup blockiert –
      <a :href="fallbackCourseTalkUrl" target="_blank" rel="noopener noreferrer">Talk-Gruppe öffnen</a>
    </div>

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
      <div class="sm-card sm-muted">Lade Unterricht …</div>
    </template>

    <template v-else-if="!selectedCourse">
      <div class="sm-card">
        <h2 style="margin: 0 0 8px; font-size: 19px">Willkommen im {{ projectName }}</h2>
        <p class="sm-muted" style="margin: 0 0 14px">
          Lege deinen ersten Unterricht (Klasse/Gruppe + Fach) an, um Hausübungen zu stellen und Abgaben einzusammeln.
        </p>
        <button class="sm-btn sm-btn-primary" @click="openCreateCourseModal">
          + Ersten Unterricht anlegen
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
            <template v-if="courseTimetable?.configured && courseTimetable.nextLessons.length > 0">
              · Nächste Stunde:
              <strong>
                {{ formatDateDe(courseTimetable.nextLessons[0].date)
                }}{{ courseTimetable.nextLessons[0].startTime ? ` ${courseTimetable.nextLessons[0].startTime}` : '' }}
              </strong>
              <span v-if="courseTimetable.nextLessons[0].location">
                ({{ courseTimetable.nextLessons[0].location }})
              </span>
            </template>
            <template v-else-if="courseTimetable?.configured && courseTimetable.error"> · {{ courseTimetable.error }} </template>
            <template v-else-if="courseTimetable?.configured && courseTimetable.matchedCount === 0">
              · Kein Termin im WebUntis-Kalender gefunden (Reiter „Einstellungen“ → „Verknüpfung mit WebUntis“)
            </template>
          </div>
        </div>

        <div class="sm-flex-gap">
          <button
            v-if="talkEnabled"
            type="button"
            class="sm-btn sm-btn-sm"
            :disabled="talkBusy"
            @click="openCourseTalk"
          >
            {{ talkBusy ? 'Talk …' : (selectedCourse.talkRoomToken ? 'Talk-Gruppe öffnen' : 'Talk-Gruppe') }}
          </button>
          <button
            type="button"
            class="sm-btn sm-btn-sm"
            @click="courseEmailsModalRef?.open(selectedCourse)"
          >
            E-Mails
          </button>
          <button
            v-if="selectedCourse.isOwner !== false"
            type="button"
            class="sm-btn sm-btn-sm"
            @click="courseTeachersModalRef?.open(selectedCourse)"
          >
            Lehrkräfte
          </button>
          <button class="sm-btn sm-btn-sm" @click="openEditStudentsModal">
            Schüler ({{ selectedCourse.studentCount }})
          </button>
          <button
            v-if="selectedCourse.isOwner !== false"
            class="sm-btn sm-btn-danger sm-btn-sm"
            @click="deleteSelectedCourse"
          >
            Unterricht löschen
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
          @click="selectTab(tab.id)"
        >
          {{ tab.label }}
        </button>
      </div>

      <!-- Notenmanager-Module: Mitarbeit, Tests & Schularbeiten, Überprüfungen, Noten, Frühwarnungen, Einstellungen -->
      <MitarbeitModule
        v-if="activeModule === 'mitarbeit'"
        :course="selectedCourse"
      />
      <TestsModule
        v-else-if="activeModule === 'tests'"
        :course="selectedCourse"
        :timetable="courseTimetable"
      />
      <UeberpruefungenModule
        v-else-if="activeModule === 'ueberpruefungen'"
        :course="selectedCourse"
        :timetable="courseTimetable"
      />
      <NotenModule
        v-else-if="activeModule === 'noten'"
        :course="selectedCourse"
      />
      <FruehwarnungenModule
        v-else-if="activeModule === 'fruehwarnungen'"
        :course="selectedCourse"
      />
      <CourseSettingsModule
        v-else-if="activeModule === 'einstellungen'"
        ref="courseSettingsRef"
        :timetable="courseTimetable"
        :course="selectedCourse"
        :ai-enabled="aiEnabled"
        @course-updated="emit('courseUpdated', $event)"
        @open-grade-types="gradeTypesModalRef?.open(selectedCourse)"
        @open-ai-rules="openAiPromptModal"
        @web-untis-changed="handleWebUntisChanged"
        @untis-linked="handleUntisLinked"
      />

      <!-- Hausübungen: Round detail view -->
      <template v-else-if="activeModule === 'hausuebungen' && activeRound">
        <div class="sm-card">
          <div class="sm-row-between" style="margin-bottom: 10px">
            <div>
              <button class="sm-btn sm-btn-sm" style="margin-bottom: 8px" @click="closeRound">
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

            <SaveStatus :queue="queue" />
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
                  <td style="white-space: nowrap">
                    <button
                      type="button"
                      class="sm-student-link"
                      title="Abgabe prüfen"
                      @click="openSplitView(row.studentUid)"
                    >
                      {{ row.displayName }}
                    </button>
                    <button
                      type="button"
                      class="sm-info-icon-btn"
                      title="Schülerinfo"
                      aria-label="Schülerinfo"
                      @click="openStudentInfo(row.studentUid, row.displayName)"
                    >
                      i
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
                    <div v-else-if="activeRound.maxPoints <= 5 && Number.isInteger(activeRound.maxPoints)" class="sm-grade-pills">
                      <button
                        v-for="pts in Array.from({ length: activeRound.maxPoints + 1 }, (_, i) => i)"
                        :key="pts"
                        type="button"
                        class="sm-grade-pill"
                        :class="{ selected: draftGrades[row.studentUid]?.grade === pts }"
                        @click="selectPoints(row, pts)"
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
                        step="any"
                        class="sm-input"
                        style="width: 72px"
                        :aria-label="`Punkte für ${row.displayName}`"
                        data-points
                        @keydown="onPointsKeydown($event, row)"
                        @blur="saveGrade(row, { event: $event })"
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
                      @blur="saveGrade(row)"
                    />
                    <div v-if="commentWaitsForPoints(row)" class="sm-muted" style="font-size: 12px">
                      Wird zusammen mit den Punkten gespeichert.
                    </div>
                  </td>
                  <td>
                    <div class="sm-flex-gap" style="flex-wrap: nowrap">
                      <button
                        v-if="activeRound.maxPoints === 0 && row.gradedAt === null"
                        type="button"
                        class="sm-btn sm-btn-sm"
                        @click="saveGrade(row, { force: true })"
                      >
                        Als geprüft markieren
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

      <!-- Rounds list / matrix -->
      <template v-else>
        <div v-if="loadingRounds" class="sm-card sm-muted">Lade Hausübungen …</div>
        <div v-else-if="rounds.length === 0 && homeworkViewMode === 'cards'" class="sm-card sm-muted">
          Noch keine Hausübungen in {{ selectedCourse.groupDisplayName }} · {{ selectedCourse.subject }}.
        </div>

        <template v-else>
          <div class="sm-row-between" style="margin-bottom: 10px">
            <div class="sm-muted">
              {{ rounds.length }} {{ rounds.length === 1 ? 'Hausübung' : 'Hausübungen' }}
            </div>
            <div class="sm-segmented" role="group" aria-label="Hausübungen-Ansicht">
              <button
                type="button"
                class="sm-segmented-btn"
                :class="{ active: homeworkViewMode === 'matrix' }"
                @click="homeworkViewMode = 'matrix'"
              >
                Tabelle (Übersicht)
              </button>
              <button
                type="button"
                class="sm-segmented-btn"
                :class="{ active: homeworkViewMode === 'cards' }"
                @click="homeworkViewMode = 'cards'"
              >
                Kartenliste
              </button>
            </div>
          </div>

          <HomeworkMatrixModule
            v-if="homeworkViewMode === 'matrix'"
            :course-id="selectedCourse.id"
            :refresh-key="matrixRefreshKey"
            @open-round="openRoundFromMatrix"
            @round-created="handleMatrixRoundCreated"
          />

          <template v-else>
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
      </template>
    </template>

    <!-- Course-/Schüler-Modals -->
    <CourseModal ref="courseModalRef" :groups="groups" @created="handleCourseCreated" />
    <GradeTypesModal ref="gradeTypesModalRef" @saved="handleGradeTypesSaved" />
    <CourseTeachersModal ref="courseTeachersModalRef" @saved="emit('courseUpdated', $event)" />
    <EditStudentsModal ref="editStudentsModalRef" :groups="groups" @saved="handleCourseStudentsSaved" />

    <!-- Create / Edit Round Modal -->
    <RoundModal
      ref="roundModalRef"
      :course="selectedCourse"
      :next-lessons="courseTimetable?.nextLessons"
      @saved="handleRoundSaved"
    />

    <!-- Teacher & Course AI Rules Modal -->
    <AiRulesModal ref="aiRulesModalRef" @saved="handleAiRulesSaved" />

    <!-- Student Info Modal -->
    <StudentInfoModal ref="studentInfoModalRef" :talk-enabled="talkEnabled" :bgbb-admin-enabled="bgbbAdminEnabled" />

    <!-- Course E-Mails Modal -->
    <CourseEmailsModal ref="courseEmailsModalRef" />
  </div>
</template>
