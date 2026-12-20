<script setup lang="ts">
// Admin: Zuordnung Nextcloud-Konto → Lehrerkürzel (für „Meine Unterrichte aus WebUntis“).
import { computed, ref } from 'vue';
import { api } from '../api/client';
import type { TeacherCodeRow } from '../types';

const loading = ref(false);
const saving = ref(false);
const error = ref<string | null>(null);
const message = ref<string | null>(null);
const rows = ref<TeacherCodeRow[]>([]);

const openSuggestions = computed(() => rows.value.filter((r) => r.code.trim() === '' && r.suggestion !== ''));

async function load() {
  loading.value = true;
  error.value = null;
  message.value = null;
  try {
    const res = await api.getTeacherCodes();
    rows.value = res.teachers;
    if (res.loadError) error.value = `Keine Vorschläge aus BGBB_Admin: ${res.loadError}`;
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Lehrkräfte konnten nicht geladen werden.';
  } finally {
    loading.value = false;
  }
}

function applySuggestions() {
  for (const row of openSuggestions.value) row.code = row.suggestion;
}

async function save() {
  saving.value = true;
  error.value = null;
  message.value = null;
  try {
    const res = await api.updateTeacherCodes(rows.value.map((r) => ({ uid: r.uid, code: r.code.trim() })));
    message.value = `${res.count} Kürzel gespeichert.`;
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Kürzel konnten nicht gespeichert werden.';
  } finally {
    saving.value = false;
  }
}
</script>

<template>
  <form style="margin-top: 24px; padding-top: 18px; border-top: 1px solid var(--sm-border)" @submit.prevent="save">
    <h3 style="margin: 0 0 8px; font-size: 16px">Lehrerkürzel</h3>
    <p class="sm-muted" style="margin: 0 0 12px">
      Mit dem Kürzel bekommen Lehrkräfte ihre Unterrichte aus WebUntis (über BGBB_Admin) vorgeschlagen. Vorschläge
      stammen aus der E-Mail-Adresse. Diese können Benutzer selbst ändern, deshalb bitte vor dem Speichern prüfen.
    </p>

    <div v-if="error" class="sm-alert sm-alert-error">{{ error }}</div>
    <div v-if="message" class="sm-alert sm-alert-success">{{ message }}</div>

    <button v-if="rows.length === 0" type="button" class="sm-btn" :disabled="loading" @click="load">
      {{ loading ? 'Lade …' : 'Lehrkräfte anzeigen' }}
    </button>

    <template v-else>
      <div class="sm-table-wrap" style="max-height: 420px; overflow: auto; margin-bottom: 12px">
        <table class="sm-table">
          <thead>
            <tr>
              <th>Lehrkraft</th>
              <th>E-Mail</th>
              <th>Kürzel</th>
              <th>Vorschlag</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="row in rows" :key="row.uid">
              <td>{{ row.displayName }}</td>
              <td class="sm-muted">{{ row.email }}</td>
              <td>
                <input
                  v-model="row.code"
                  type="text"
                  class="sm-input"
                  style="width: 110px"
                  maxlength="20"
                  :aria-label="`Kürzel für ${row.displayName}`"
                />
              </td>
              <td>
                <button
                  v-if="row.suggestion && row.suggestion.toLowerCase() !== row.code.trim().toLowerCase()"
                  type="button"
                  class="sm-btn sm-btn-sm"
                  @click="row.code = row.suggestion"
                >
                  {{ row.suggestion }}
                </button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <div class="sm-flex-gap">
        <button type="submit" class="sm-btn sm-btn-primary" :disabled="saving">
          {{ saving ? 'Speichern …' : 'Kürzel speichern' }}
        </button>
        <button v-if="openSuggestions.length > 0" type="button" class="sm-btn" @click="applySuggestions">
          Vorschläge übernehmen ({{ openSuggestions.length }})
        </button>
      </div>
    </template>
  </form>
</template>
