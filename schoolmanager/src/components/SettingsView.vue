<script setup lang="ts">
import { ref } from 'vue';
import { api } from '../api/client';

const loading = ref(true);
const saving = ref(false);
const error = ref<string | null>(null);
const successMsg = ref<string | null>(null);

const teacherGroup = ref('lehrer');
const maxUploadMb = ref(25);
const hasHueApiKey = ref(false);
const generatedKey = ref<string | null>(null);

async function load() {
  loading.value = true;
  error.value = null;
  try {
    const s = await api.getSettings();
    teacherGroup.value = s.teacherGroup;
    maxUploadMb.value = s.maxUploadMb;
    hasHueApiKey.value = s.hasHueApiKey;
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Einstellungen konnten nicht geladen werden.';
  } finally {
    loading.value = false;
  }
}

async function saveSettings() {
  saving.value = true;
  error.value = null;
  successMsg.value = null;
  try {
    const res = await api.updateSettings({
      teacherGroup: teacherGroup.value.trim(),
      maxUploadMb: maxUploadMb.value,
    });
    teacherGroup.value = res.teacherGroup;
    maxUploadMb.value = res.maxUploadMb;
    hasHueApiKey.value = res.hasHueApiKey;
    successMsg.value = 'Einstellungen gespeichert.';
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Speichern fehlgeschlagen.';
  } finally {
    saving.value = false;
  }
}

async function generateApiKey() {
  saving.value = true;
  error.value = null;
  try {
    const res = await api.updateSettings({ generateHueApiKey: true });
    hasHueApiKey.value = res.hasHueApiKey;
    generatedKey.value = res.generatedHueApiKey ?? null;
    successMsg.value = 'Neuer HÜ-KI-API-Key generiert. Bitte jetzt kopieren!';
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Key-Erstellung fehlgeschlagen.';
  } finally {
    saving.value = false;
  }
}

async function clearApiKey() {
  if (!confirm('HÜ-KI-API-Key wirklich entfernen?')) return;
  saving.value = true;
  try {
    const res = await api.updateSettings({ clearHueApiKey: true });
    hasHueApiKey.value = res.hasHueApiKey;
    generatedKey.value = null;
    successMsg.value = 'API-Key entfernt.';
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Entfernen fehlgeschlagen.';
  } finally {
    saving.value = false;
  }
}

load();
</script>

<template>
  <div class="sm-card">
    <h2 style="margin: 0 0 14px; font-size: 18px">Administrator-Einstellungen</h2>

    <div v-if="error" class="sm-alert sm-alert-error">{{ error }}</div>
    <div v-if="successMsg" class="sm-alert sm-alert-success">{{ successMsg }}</div>

    <div v-if="loading" class="sm-muted">Lade Einstellungen …</div>

    <form v-else @submit.prevent="saveSettings">
      <div class="sm-field" style="max-width: 340px">
        <label>Nextcloud-Lehrergruppe (Gruppen-ID)</label>
        <input v-model="teacherGroup" type="text" class="sm-input" required />
        <div class="sm-muted" style="margin-top: 4px">
          Mitglieder dieser Gruppe sowie Nextcloud-Admins gelten als Lehrkräfte. Alle übrigen Benutzer in Klassengruppen sind Schüler.
        </div>
      </div>

      <div class="sm-field" style="max-width: 220px">
        <label>Maximale Upload-Größe (MB)</label>
        <input v-model.number="maxUploadMb" type="number" min="1" max="100" class="sm-input" required />
      </div>

      <button type="submit" class="sm-btn sm-btn-primary" :disabled="saving">
        Speichern
      </button>
    </form>

    <hr style="border: 0; border-top: 1px solid var(--sm-border); margin: 20px 0" />

    <h3 style="margin: 0 0 8px; font-size: 16px">HÜ-KI-API (<code>x-hue-api-key</code>)</h3>
    <p class="sm-muted" style="margin: 0 0 12px">
      Status: <strong>{{ hasHueApiKey ? 'Aktiv (Key hinterlegt)' : 'Nicht konfiguriert' }}</strong>
    </p>

    <div v-if="generatedKey" class="sm-alert sm-alert-success" style="word-break: break-all">
      <strong>Neuer API-Key (wird nur einmal angezeigt):</strong><br />
      <code>{{ generatedKey }}</code>
    </div>

    <div class="sm-flex-gap">
      <button type="button" class="sm-btn" :disabled="saving" @click="generateApiKey">
        {{ hasHueApiKey ? 'Neuen API-Key generieren' : 'API-Key generieren' }}
      </button>
      <button v-if="hasHueApiKey" type="button" class="sm-btn sm-btn-danger" :disabled="saving" @click="clearApiKey">
        API-Key entfernen
      </button>
    </div>
  </div>
</template>
