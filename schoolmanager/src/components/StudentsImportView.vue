<script setup lang="ts">
import { computed, ref } from 'vue';
import { api } from '../api/client';
import type { CsvImportResult, ImportedStudent, SchoolYearSummary } from '../types';

const loading = ref(true);
const importing = ref(false);
const dragging = ref(false);
const error = ref<string | null>(null);
const importResult = ref<CsvImportResult | null>(null);

const students = ref<ImportedStudent[]>([]);
const classes = ref<string[]>([]);
const linkedCount = ref(0);
const classFilter = ref('all');
const search = ref('');
const schoolYears = ref<SchoolYearSummary[]>([]);
const privacyMsg = ref<string | null>(null);
const busyPurge = ref(false);

async function loadStudents() {
  loading.value = true;
  error.value = null;
  try {
    const [res, syRes] = await Promise.all([
      api.getStudents(),
      api.getAdminSchoolYears().catch(() => ({ schoolYears: [] as SchoolYearSummary[] })),
    ]);
    students.value = res.students;
    classes.value = res.classes;
    linkedCount.value = res.linkedCount;
    schoolYears.value = syRes.schoolYears;
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Schülerliste konnte nicht geladen werden.';
  } finally {
    loading.value = false;
  }
}

async function purgeStudent(st: ImportedStudent) {
  if (!confirm(`Alle Daten und Abgabe-Dateien von „${st.displayName}“ (${st.className}) endgültig und unwiderruflich löschen?`)) {
    return;
  }
  busyPurge.value = true;
  error.value = null;
  privacyMsg.value = null;
  try {
    const res = await api.purgeStudent(st.id);
    privacyMsg.value = `Daten von „${st.displayName}“ gelöscht (${res.deletedRows} Datensätze, ${res.deletedFiles} Dateien).`;
    await loadStudents();
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Schülerdaten konnten nicht gelöscht werden.';
  } finally {
    busyPurge.value = false;
  }
}

async function purgeSchoolYear(sy: SchoolYearSummary) {
  if (!confirm(`Alle ${sy.courseCount} Unterrichte des Schuljahres „${sy.schoolYear}“ inkl. aller Noten, HÜs und Dateien endgültig löschen?`)) {
    return;
  }
  busyPurge.value = true;
  error.value = null;
  privacyMsg.value = null;
  try {
    const res = await api.purgeSchoolYear(sy.schoolYear);
    privacyMsg.value = `Schuljahr „${sy.schoolYear}“ bereinigt (${res.deletedCourses} Unterrichte gelöscht).`;
    await loadStudents();
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Schuljahr konnte nicht bereinigt werden.';
  } finally {
    busyPurge.value = false;
  }
}

const filteredStudents = computed(() => {
  return students.value.filter((s) => {
    if (classFilter.value !== 'all' && s.className !== classFilter.value) {
      return false;
    }
    const q = search.value.trim().toLowerCase();
    if (q !== '') {
      return (
        s.displayName.toLowerCase().includes(q) ||
        s.email.toLowerCase().includes(q) ||
        (s.schkz?.toLowerCase().includes(q) ?? false)
      );
    }
    return true;
  });
});

async function handleCsvFile(file: File | undefined) {
  if (!file) return;
  importing.value = true;
  error.value = null;
  importResult.value = null;
  try {
    const res = await api.importStudentsCsv(file);
    importResult.value = res;
    await loadStudents();
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'CSV-Import fehlgeschlagen.';
  } finally {
    importing.value = false;
    dragging.value = false;
  }
}

function onFileChange(event: Event) {
  const input = event.target as HTMLInputElement;
  const file = input.files?.[0];
  input.value = '';
  void handleCsvFile(file);
}

function onDrop(event: DragEvent) {
  event.preventDefault();
  dragging.value = false;
  const file = event.dataTransfer?.files?.[0];
  void handleCsvFile(file);
}

function downloadSampleCsv() {
  const sample = [
    'Vorname;Nachname;Klasse;E-Mail;SchKz',
    'Max;Mustermann;3B;max.mustermann@schule.at;100234',
    'Anna;Beispiel;3B;anna.beispiel@schule.at;100235',
  ].join('\n');
  const blob = new Blob(['\uFEFF' + sample], { type: 'text/csv;charset=utf-8;' });
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = 'schuelerliste-beispiel.csv';
  a.click();
  URL.revokeObjectURL(url);
}

loadStudents();
</script>

<template>
  <div>
    <div v-if="error" class="sm-alert sm-alert-error">{{ error }}</div>

    <div class="sm-card">
      <div class="sm-row-between" style="margin-bottom: 10px">
        <div>
          <h2 style="margin: 0 0 4px; font-size: 18px">Schülerliste (CSV-Import für M365)</h2>
          <p class="sm-muted" style="margin: 0">
            Schüler werden beim ersten Microsoft-365-Login automatisch über ihre E-Mail-Adresse verknüpft.
          </p>
        </div>
        <button type="button" class="sm-btn sm-btn-sm" @click="downloadSampleCsv">
          Beispiel-CSV herunterladen
        </button>
      </div>

      <div
        class="sm-dropzone"
        :class="{ dragging }"
        @dragover.prevent="dragging = true"
        @dragleave="dragging = false"
        @drop="onDrop"
      >
        <div style="margin-bottom: 8px; font-size: 14px">
          CSV-Datei aus BGBB_Admin hierher ziehen oder auswählen
        </div>
        <label class="sm-btn sm-btn-primary sm-btn-sm">
          <span>{{ importing ? 'Importiere …' : 'CSV-Datei auswählen' }}</span>
          <input
            type="file"
            accept=".csv,.txt,text/csv"
            :disabled="importing"
            style="display: none"
            @change="onFileChange"
          />
        </label>
        <div class="sm-muted" style="margin-top: 6px">
          Pflichtspalten: <code>Vorname</code>, <code>Nachname</code>/<code>Familienname</code>, <code>Klasse</code>/<code>Kl</code>, <code>E-Mail</code>/<code>Benutzername</code> · optional: <code>SchKz</code> (Trennzeichen <code>;</code>, <code>,</code> oder Tab)
        </div>
      </div>

      <div v-if="importResult" class="sm-alert sm-alert-success" style="margin-top: 12px; margin-bottom: 0">
        <strong>Import abgeschlossen:</strong>
        {{ importResult.imported }} neu, {{ importResult.updated }} aktualisiert,
        {{ importResult.linked }} direkt mit M365 verknüpft, {{ importResult.skipped }} übersprungen<template v-if="importResult.migrated">,
        bei {{ importResult.migrated }} Schülern bisherigen Unterricht, Abgaben und Noten übernommen</template>
        (gesamt {{ importResult.totalActive }} aktiv).
        <ul v-if="importResult.errors.length > 0" style="margin: 6px 0 0 18px">
          <li v-for="(err, idx) in importResult.errors" :key="idx">{{ err }}</li>
        </ul>
      </div>
    </div>

    <div class="sm-card">
      <div class="sm-row-between" style="margin-bottom: 12px">
        <div class="sm-flex-gap">
          <strong>{{ students.length }} Schüler</strong>
          <span class="sm-muted">({{ linkedCount }} bereits mit M365 verknüpft)</span>
        </div>

        <div class="sm-flex-gap">
          <select v-model="classFilter" class="sm-select" style="width: 160px">
            <option value="all">Alle Klassen</option>
            <option v-for="cls in classes" :key="cls" :value="cls">{{ cls }}</option>
          </select>
          <input
            v-model="search"
            type="search"
            class="sm-input"
            style="width: 220px"
            placeholder="Name / E-Mail / SchKz …"
          />
        </div>
      </div>

      <div v-if="privacyMsg" class="sm-alert sm-alert-success" style="margin-bottom: 12px">{{ privacyMsg }}</div>

      <div v-if="loading" class="sm-muted">Lade Schülerliste …</div>
      <div v-else-if="filteredStudents.length === 0" class="sm-muted">
        Noch keine Schüler importiert.
      </div>
      <div v-else class="sm-table-wrap">
        <table class="sm-table">
          <thead>
            <tr>
              <th>Klasse</th>
              <th>Name</th>
              <th>E-Mail (M365)</th>
              <th>SchKz</th>
              <th>Status</th>
              <th style="width: 220px">Datenschutz</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="st in filteredStudents" :key="st.id">
              <td><strong>{{ st.className }}</strong></td>
              <td>{{ st.displayName }}</td>
              <td>{{ st.email }}</td>
              <td class="sm-muted">{{ st.schkz || '–' }}</td>
              <td>
                <span v-if="st.linked" class="sm-badge sm-badge-submitted">M365 verknüpft</span>
                <span v-else class="sm-badge sm-badge-open">Wartet auf 1. Login</span>
              </td>
              <td>
                <div class="sm-flex-gap" style="flex-wrap: nowrap">
                  <a
                    class="sm-btn sm-btn-sm"
                    :href="api.studentExportUrl(st.id)"
                    target="_blank"
                    rel="noopener"
                  >
                    DSGVO-Export
                  </a>
                  <button
                    type="button"
                    class="sm-btn sm-btn-danger sm-btn-sm"
                    :disabled="busyPurge"
                    @click="purgeStudent(st)"
                  >
                    Löschen
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <div class="sm-card">
      <h3 style="margin: 0 0 6px; font-size: 16px">Datenschutz &amp; Aufbewahrung (Schuljahre)</h3>
      <p class="sm-muted" style="margin: 0 0 12px; font-size: 13px">
        Abgeschlossene Schuljahre können hier vollständig (inkl. aller Unterrichte, Noten, Abgaben und Dateien) bereinigt werden.
      </p>
      <div v-if="schoolYears.length === 0" class="sm-muted" style="font-size: 13px">
        Noch keine Unterrichte nach Schuljahren vorhanden.
      </div>
      <div v-else class="sm-table-wrap">
        <table class="sm-table">
          <thead>
            <tr>
              <th>Schuljahr</th>
              <th>Unterrichte</th>
              <th style="width: 180px"></th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="sy in schoolYears" :key="sy.schoolYear">
              <td><strong>{{ sy.schoolYear }}</strong></td>
              <td>{{ sy.courseCount }}</td>
              <td>
                <button
                  type="button"
                  class="sm-btn sm-btn-danger sm-btn-sm"
                  :disabled="busyPurge"
                  @click="purgeSchoolYear(sy)"
                >
                  Schuljahr bereinigen
                </button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</template>
