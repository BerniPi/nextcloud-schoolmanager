<script setup lang="ts">
import { computed, ref } from 'vue';
import { api } from '../../api/client';
import type {
  Course,
  ImportColumnPlan,
  ImportExecuteResult,
  ImportPreviewResponse,
  ImportPreviewRow,
  ImportTargetType,
} from '../../types';

const props = defineProps<{
  course: Course;
}>();

const emit = defineEmits<{
  close: [];
  imported: [result: ImportExecuteResult];
}>();

const step = ref<'input' | 'preview'>('input');
const targetType = ref<ImportTargetType>('homework');
const rawText = ref('');
const selectedFile = ref<File | null>(null);
const selectedSheetIndex = ref<number | null>(null);
const returnImmediately = ref(false);

const analyzing = ref(false);
const executing = ref(false);
const error = ref<string | null>(null);

const preview = ref<ImportPreviewResponse | null>(null);
const columnsDraft = ref<ImportColumnPlan[]>([]);
const rowsDraft = ref<ImportPreviewRow[]>([]);

const assessmentTypeOptions = computed(() => [
  { value: 'schularbeit', label: 'Schularbeit' },
  { value: 'test', label: 'Test' },
  { value: 'muendlich', label: 'Mündliche Prüfung' },
  ...props.course.customGradeTypes.map((ct) => ({
    value: ct.typeKey,
    label: ct.label,
  })),
]);

const activeColumns = computed(() => columnsDraft.value.filter((c) => c.include));
const matchedCount = computed(() => rowsDraft.value.filter((r) => Boolean(r.studentUid)).length);
const unmatchedCount = computed(() => rowsDraft.value.length - matchedCount.value);

function onFileChange(event: Event) {
  const input = event.target as HTMLInputElement;
  selectedFile.value = input.files?.[0] ?? null;
}

function clearFile() {
  selectedFile.value = null;
}

async function analyzeInput(sheetOverride?: number) {
  if (!selectedFile.value && rawText.value.trim() === '') {
    error.value = 'Bitte Text einfügen oder eine .xlsx/.csv-Datei auswählen.';
    return;
  }
  analyzing.value = true;
  error.value = null;
  try {
    const res = await api.previewCourseImport(props.course.id, {
      targetType: targetType.value,
      rawText: rawText.value,
      file: selectedFile.value,
      sheetIndex: sheetOverride ?? selectedSheetIndex.value,
    });
    preview.value = res;
    selectedSheetIndex.value = res.selectedSheetIndex;
    columnsDraft.value = res.columns.map((c) => ({ ...c }));
    rowsDraft.value = res.previewRows.map((r) => ({ ...r, values: { ...r.values } }));
    step.value = 'preview';
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Vorschau konnte nicht erstellt werden.';
  } finally {
    analyzing.value = false;
  }
}

async function runImport() {
  if (activeColumns.value.length === 0) {
    error.value = 'Bitte mindestens eine Spalte für den Import anhaken.';
    return;
  }
  if (matchedCount.value === 0) {
    error.value = 'Keine Zeile ist einem Schüler dieses Unterrichts zugeordnet.';
    return;
  }
  executing.value = true;
  error.value = null;
  try {
    const res = await api.executeCourseImport(props.course.id, {
      targetType: targetType.value,
      columns: columnsDraft.value,
      rows: rowsDraft.value.map((r) => ({
        studentUid: r.studentUid,
        values: r.values,
      })),
      returnImmediately: targetType.value === 'homework' ? returnImmediately.value : false,
    });
    emit('imported', res);
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Import fehlgeschlagen.';
  } finally {
    executing.value = false;
  }
}
</script>

<template>
  <div class="sm-modal-backdrop" @click.self="emit('close')">
    <div class="sm-modal" style="max-width: 960px; width: 95vw; max-height: 90vh; overflow-y: auto">
      <div class="sm-modal-header">
        <h3 style="margin: 0">Import (Text einfügen oder Excel/CSV)</h3>
        <button type="button" class="sm-btn sm-btn-sm" @click="emit('close')">✕</button>
      </div>

      <div v-if="error" class="sm-alert sm-alert-error" style="margin-bottom: 12px">{{ error }}</div>

      <template v-if="step === 'input'">
        <div class="sm-field" style="margin-bottom: 12px">
          <label>Was soll importiert werden?</label>
          <select v-model="targetType" class="sm-select" style="max-width: 360px">
            <option value="homework">Hausübungen (einzeln oder mehrere Spalten)</option>
            <option value="observations">Überprüfungen (einzeln oder mehrere Spalten)</option>
            <option value="assessments">Arbeiten (Schularbeiten, Tests, Mündl. Prüfungen)</option>
          </select>
        </div>

        <div class="sm-field" style="margin-bottom: 12px">
          <label>Text direkt einfügen (z. B. aus Excel, LibreOffice, WebUntis oder eigener Liste)</label>
          <textarea
            v-model="rawText"
            class="sm-textarea"
            rows="9"
            placeholder="Beispiele (Struktur wird automatisch erkannt – mit oder ohne Kopfzeile):&#10;&#10;Schüler	HÜ 1	HÜ 2&#10;Max Mustermann	2	x&#10;Anna Beispiel	1,5	2&#10;&#10;Oder einfach:&#10;Max Mustermann 18&#10;Anna Beispiel: 15,5"
          ></textarea>
          <p class="sm-muted" style="margin: 4px 0 0; font-size: 12px">
            Erkennt Tabs, Semikolon, Komma, Doppelpunkt oder Leerzeichen sowie Werte wie Punkte, Noten, <code>x</code> (nicht gemacht) und <code>abwesend</code>.
          </p>
        </div>

        <div class="sm-field" style="margin-bottom: 16px">
          <label>Optional: Excel- oder CSV-Datei hochladen (.xlsx / .csv)</label>
          <div class="sm-flex-gap" style="align-items: center; flex-wrap: wrap">
            <input type="file" accept=".xlsx,.csv,.txt" @change="onFileChange" />
            <button v-if="selectedFile" type="button" class="sm-btn sm-btn-sm" @click="clearFile">
              Datei entfernen ({{ selectedFile.name }})
            </button>
          </div>
        </div>

        <div class="sm-flex-gap" style="justify-content: flex-end">
          <button type="button" class="sm-btn" @click="emit('close')">Abbrechen</button>
          <button type="button" class="sm-btn sm-btn-primary" :disabled="analyzing" @click="analyzeInput()">
            {{ analyzing ? 'Analysiere …' : 'Struktur erkennen & Vorschau zeigen' }}
          </button>
        </div>
      </template>

      <template v-else-if="preview">
        <div class="sm-row-between" style="flex-wrap: wrap; gap: 10px; margin-bottom: 12px">
          <div class="sm-flex-gap" style="align-items: center; flex-wrap: wrap">
            <span class="sm-badge sm-badge-graded">{{ matchedCount }} von {{ rowsDraft.length }} Zeilen zugeordnet</span>
            <span v-if="unmatchedCount > 0" class="sm-badge sm-badge-missing">
              {{ unmatchedCount }} nicht zugeordnet (unten wählbar)
            </span>
            <span class="sm-muted" style="font-size: 12px">
              {{ preview.hasHeaderRow ? 'Kopfzeile erkannt' : 'Ohne Kopfzeile erkannt' }}
            </span>
          </div>

          <div v-if="preview.sheets.length > 1" class="sm-flex-gap" style="align-items: center">
            <label style="margin: 0; font-size: 13px">Tabellenblatt:</label>
            <select
              v-model.number="selectedSheetIndex"
              class="sm-select"
              style="width: auto"
              @change="analyzeInput(selectedSheetIndex ?? 0)"
            >
              <option v-for="sh in preview.sheets" :key="sh.index" :value="sh.index">
                {{ sh.name }} ({{ sh.rowCount }} Z.)
              </option>
            </select>
          </div>
        </div>

        <!-- Erkannte Spalten -->
        <h4 style="margin: 0 0 6px; font-size: 14px">Erkannte Spalten (Titel, Datum &amp; Max. Punkte anpassbar)</h4>
        <div class="sm-table-wrap" style="margin-bottom: 14px">
          <table class="sm-table">
            <thead>
              <tr>
                <th style="width: 60px">Import</th>
                <th>Erkannte Spalte</th>
                <th>Titel</th>
                <th style="width: 145px">Datum / Frist</th>
                <th style="width: 100px">Max. P.</th>
                <th v-if="targetType === 'assessments'" style="width: 160px">Art</th>
                <th v-if="targetType === 'assessments'" style="width: 130px">Werte</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="col in columnsDraft" :key="col.index">
                <td><input v-model="col.include" type="checkbox" /></td>
                <td class="sm-muted" style="font-size: 12px">
                  {{ col.header }} ({{ col.nonEmptyCount }})
                </td>
                <td><input v-model="col.title" type="text" class="sm-input" :disabled="!col.include" /></td>
                <td><input v-model="col.date" type="date" class="sm-input" :disabled="!col.include" /></td>
                <td>
                  <input
                    v-model.number="col.maxPoints"
                    type="number"
                    min="0"
                    step="0.5"
                    class="sm-input"
                    :disabled="!col.include"
                  />
                </td>
                <td v-if="targetType === 'assessments'">
                  <select v-model="col.assessmentType" class="sm-select" :disabled="!col.include">
                    <option v-for="opt in assessmentTypeOptions" :key="opt.value" :value="opt.value">
                      {{ opt.label }}
                    </option>
                  </select>
                </td>
                <td v-if="targetType === 'assessments'">
                  <select v-model="col.valueMode" class="sm-select" :disabled="!col.include">
                    <option value="points">Punkte</option>
                    <option value="grade">Note (1–5)</option>
                  </select>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <label
          v-if="targetType === 'homework'"
          style="display: flex; align-items: center; gap: 8px; margin-bottom: 12px; font-weight: normal; cursor: pointer; font-size: 13px"
        >
          <input v-model="returnImmediately" type="checkbox" />
          Importierte HÜ-Bewertungen sofort für Schüler sichtbar machen (zurückgeben)
        </label>

        <!-- Datenvorschau -->
        <h4 style="margin: 0 0 6px; font-size: 14px">Datenvorschau ({{ rowsDraft.length }} Zeilen)</h4>
        <div class="sm-table-wrap" style="max-height: 280px; overflow-y: auto; margin-bottom: 16px">
          <table class="sm-table">
            <thead>
              <tr>
                <th>Eingabe</th>
                <th>Zugeordneter Schüler</th>
                <th v-for="col in activeColumns" :key="col.index">{{ col.title }}</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="row in rowsDraft" :key="row.rowNumber">
                <td class="sm-muted" style="font-size: 12px">{{ row.rawLabel }}</td>
                <td>
                  <select
                    v-model="row.studentUid"
                    class="sm-select"
                    :style="!row.studentUid ? 'border-color: #d97706' : ''"
                  >
                    <option :value="null">– Überspringen –</option>
                    <option v-for="st in preview.roster" :key="st.uid" :value="st.uid">
                      {{ st.displayName }}
                    </option>
                  </select>
                </td>
                <td v-for="col in activeColumns" :key="col.index">
                  {{ row.values[String(col.index)] || '–' }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <div class="sm-flex-gap" style="justify-content: space-between">
          <button type="button" class="sm-btn" @click="step = 'input'">← Zurück</button>
          <div class="sm-flex-gap">
            <button type="button" class="sm-btn" @click="emit('close')">Abbrechen</button>
            <button type="button" class="sm-btn sm-btn-primary" :disabled="executing" @click="runImport">
              {{ executing ? 'Importiere …' : 'Jetzt importieren' }}
            </button>
          </div>
        </div>
      </template>
    </div>
  </div>
</template>
