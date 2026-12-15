<script setup lang="ts">
// ---------------------------------------------------------------------------
// Modal "Eigene Notenarten": Lehrkraft-Vorlagen (freies Label + Default-
// Gewichtung in %), gespeichert in den Benutzereinstellungen. Die Zuweisung zu
// einem Kurs erfolgt im Kurs-Dialog bzw. Notenarten-Modal; bestehende Arbeiten
// behalten ihren Snapshot (Label + Gewichtung zum Zuweisungszeitpunkt).
// ---------------------------------------------------------------------------
import { reactive, ref } from 'vue';
import { api } from '../../api/client';
import { formatNumber } from '../../utils/grades';
import type { CustomGradeTypeTemplate } from '../../types';

const emit = defineEmits<{
  (e: 'changed', templates: CustomGradeTypeTemplate[]): void;
}>();

const show = ref(false);
const loading = ref(false);
const saving = ref(false);
const error = ref<string | null>(null);
const templates = ref<CustomGradeTypeTemplate[]>([]);
const form = reactive({ typeKey: '', label: '', weight: '10' });

async function open() {
  show.value = true;
  error.value = null;
  resetForm();
  await loadTemplates();
}

async function loadTemplates() {
  loading.value = true;
  try {
    const res = await api.getCustomGradeTypes();
    templates.value = res.templates;
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Eigene Notenarten konnten nicht geladen werden.';
  } finally {
    loading.value = false;
  }
}

function resetForm() {
  form.typeKey = '';
  form.label = '';
  form.weight = '10';
}

function editTemplate(template: CustomGradeTypeTemplate) {
  form.typeKey = template.id;
  form.label = template.label;
  form.weight = String(template.weight);
}

async function save() {
  const label = form.label.trim();
  const weight = Number(form.weight);
  if (!label) {
    error.value = 'Bitte einen Namen für die Notenart angeben.';
    return;
  }
  if (!Number.isFinite(weight) || weight < 0 || weight > 100) {
    error.value = 'Die Gewichtung muss zwischen 0 und 100 liegen.';
    return;
  }
  saving.value = true;
  error.value = null;
  try {
    const res = await api.saveCustomGradeType({ label, weight, typeKey: form.typeKey || undefined });
    templates.value = res.templates;
    emit('changed', res.templates);
    resetForm();
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Notenart konnte nicht gespeichert werden.';
  } finally {
    saving.value = false;
  }
}

async function remove(template: CustomGradeTypeTemplate) {
  if (!confirm(`Notenart „${template.label}“ wirklich löschen? Bereits zugewiesener Unterricht behält seine Zuweisung.`)) {
    return;
  }
  try {
    const res = await api.deleteCustomGradeType(template.id);
    templates.value = res.templates;
    emit('changed', res.templates);
    if (form.typeKey === template.id) {
      resetForm();
    }
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Löschen fehlgeschlagen.';
  }
}

defineExpose({ open });
</script>

<template>
  <div v-if="show" class="sm-modal-backdrop" @click.self="show = false">
    <div class="sm-modal" style="max-width: 560px">
      <h2>Eigene Notenarten</h2>
      <p class="sm-muted" style="font-size: 13px; margin-top: 0">
        Vorlagen mit freiem Namen und Default-Gewichtung (in %). Bei der Zuweisung zu einem Unterricht wird die Vorlage
        kopiert – spätere Änderungen an einer Vorlage wirken nicht mehr auf bestehenden Unterricht.
      </p>
      <div v-if="error" class="sm-alert sm-alert-error" style="margin-bottom: 12px; padding: 8px 10px; font-size: 13px">
        {{ error }}
      </div>

      <div v-if="loading" class="sm-muted" style="font-size: 13px">Lade Vorlagen …</div>
      <div v-else-if="templates.length === 0" class="sm-muted" style="font-size: 13px">
        Noch keine eigenen Notenarten. Unten anlegen und danach im Unterrichts-Dialog („Notenarten“) zuweisen.
      </div>
      <ul v-else style="margin: 0 0 16px; padding-left: 18px; font-size: 13px">
        <li v-for="template in templates" :key="template.id" style="margin-bottom: 6px">
          <strong>{{ template.label }}</strong> · {{ formatNumber(template.weight, 0) }} %
          <button type="button" class="sm-btn sm-btn-sm" style="margin-left: 8px" @click="editTemplate(template)">
            Bearbeiten
          </button>
          <button type="button" class="sm-btn sm-btn-sm" style="margin-left: 6px" @click="remove(template)">
            Löschen
          </button>
        </li>
      </ul>

      <form @submit.prevent="save">
        <div class="sm-flex-gap">
          <div class="sm-field" style="flex: 1">
            <label>Name der Notenart</label>
            <input
              v-model="form.label"
              type="text"
              class="sm-input"
              placeholder="z. B. Projektarbeit, Referat"
              maxlength="100"
              required
            />
          </div>
          <div class="sm-field" style="width: 110px">
            <label>Gewichtung (%)</label>
            <input v-model="form.weight" type="number" min="0" max="100" step="1" class="sm-input" required />
          </div>
        </div>
        <div class="sm-flex-gap" style="justify-content: flex-end; margin-top: 16px">
          <button type="button" class="sm-btn" @click="show = false">Schließen</button>
          <button type="button" class="sm-btn" :disabled="!form.label && !form.typeKey" @click="resetForm">
            Formular zurücksetzen
          </button>
          <button type="submit" class="sm-btn sm-btn-primary" :disabled="saving">
            {{ saving ? 'Speichern …' : form.typeKey ? 'Vorlage aktualisieren' : 'Notenart anlegen' }}
          </button>
        </div>
      </form>
    </div>
  </div>
</template>