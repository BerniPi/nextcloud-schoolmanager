<script setup lang="ts">
import { ref } from 'vue';
import { api } from '../api/client';
import TeacherCodesForm from './TeacherCodesForm.vue';

const loading = ref(true);
const saving = ref(false);
const error = ref<string | null>(null);
const successMsg = ref<string | null>(null);

const appLabel = ref('Unterricht');
const savedAppLabel = ref('Unterricht');
const teacherGroup = ref('lehrer');
const maxUploadMb = ref(25);
const hasHueApiKey = ref(false);
const generatedKey = ref<string | null>(null);

const aiEnabled = ref(false);
const aiBaseUrl = ref('');
const aiApiKey = ref('');
const hasAiApiKey = ref(false);
const aiModel = ref('');
const aiSystemPrompt = ref('');
const testingAi = ref(false);
const aiTestModels = ref<string[]>([]);
const aiTestMessage = ref<string | null>(null);

const bgbbAdminUrl = ref('');
const bgbbAdminApiKey = ref('');
const hasBgbbAdminApiKey = ref(false);
const testingBgbb = ref(false);
const bgbbTestMessage = ref<string | null>(null);
const bgbbTestComplete = ref(true);

async function load() {
  loading.value = true;
  error.value = null;
  try {
    const s = await api.getSettings();
    appLabel.value = s.appLabel;
    savedAppLabel.value = s.appLabel;
    teacherGroup.value = s.teacherGroup;
    maxUploadMb.value = s.maxUploadMb;
    hasHueApiKey.value = s.hasHueApiKey;
    aiEnabled.value = s.aiEnabled;
    aiBaseUrl.value = s.aiBaseUrl;
    aiModel.value = s.aiModel;
    aiSystemPrompt.value = s.aiSystemPrompt;
    hasAiApiKey.value = s.hasAiApiKey;
    bgbbAdminUrl.value = s.bgbbAdminUrl ?? '';
    hasBgbbAdminApiKey.value = !!s.hasBgbbAdminApiKey;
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
    const labelChanged = appLabel.value.trim() !== savedAppLabel.value;
    const res = await api.updateSettings({
      appLabel: appLabel.value.trim(),
      teacherGroup: teacherGroup.value.trim(),
      maxUploadMb: maxUploadMb.value,
    });
    appLabel.value = res.appLabel;
    savedAppLabel.value = res.appLabel;
    teacherGroup.value = res.teacherGroup;
    maxUploadMb.value = res.maxUploadMb;
    hasHueApiKey.value = res.hasHueApiKey;
    successMsg.value = labelChanged
      ? 'Einstellungen gespeichert. Der neue Name erscheint im Nextcloud-Menü nach dem Neuladen der Seite.'
      : 'Einstellungen gespeichert.';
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

async function saveAiSettings() {
  saving.value = true;
  error.value = null;
  successMsg.value = null;
  try {
    const res = await api.updateSettings({
      aiEnabled: aiEnabled.value,
      aiBaseUrl: aiBaseUrl.value.trim(),
      aiModel: aiModel.value.trim(),
      aiSystemPrompt: aiSystemPrompt.value.trim(),
      aiApiKey: aiApiKey.value.trim() || undefined,
    });
    aiEnabled.value = res.aiEnabled;
    aiBaseUrl.value = res.aiBaseUrl;
    aiModel.value = res.aiModel;
    aiSystemPrompt.value = res.aiSystemPrompt;
    hasAiApiKey.value = res.hasAiApiKey;
    aiApiKey.value = '';
    successMsg.value = 'KI-Einstellungen gespeichert.';
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'KI-Einstellungen konnten nicht gespeichert werden.';
  } finally {
    saving.value = false;
  }
}

async function clearAiKey() {
  if (!confirm('Gespeicherten KI-API-Key wirklich entfernen?')) return;
  saving.value = true;
  error.value = null;
  try {
    const res = await api.updateSettings({ clearAiApiKey: true });
    hasAiApiKey.value = res.hasAiApiKey;
    aiApiKey.value = '';
    successMsg.value = 'KI-API-Key entfernt.';
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Entfernen fehlgeschlagen.';
  } finally {
    saving.value = false;
  }
}

async function testAi() {
  testingAi.value = true;
  error.value = null;
  aiTestMessage.value = null;
  try {
    const res = await api.testAiConnection({
      aiBaseUrl: aiBaseUrl.value.trim(),
      aiApiKey: aiApiKey.value.trim() || undefined,
    });
    aiTestModels.value = res.models;
    aiTestMessage.value =
      res.models.length > 0
        ? `Verbindung erfolgreich (${res.models.length} Modelle gefunden).`
        : 'Verbindung erfolgreich, aber keine Modelle gemeldet.';
  } catch (e) {
    aiTestModels.value = [];
    error.value = e instanceof Error ? e.message : 'Verbindungstest fehlgeschlagen.';
  } finally {
    testingAi.value = false;
  }
}

async function saveBgbbSettings() {
  saving.value = true;
  error.value = null;
  successMsg.value = null;
  try {
    const res = await api.updateSettings({
      bgbbAdminUrl: bgbbAdminUrl.value.trim(),
      bgbbAdminApiKey: bgbbAdminApiKey.value.trim() || undefined,
    });
    bgbbAdminUrl.value = res.bgbbAdminUrl ?? '';
    hasBgbbAdminApiKey.value = !!res.hasBgbbAdminApiKey;
    bgbbAdminApiKey.value = '';
    successMsg.value = 'BGBB_Admin-Einstellungen gespeichert.';
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'BGBB_Admin-Einstellungen konnten nicht gespeichert werden.';
  } finally {
    saving.value = false;
  }
}

async function clearBgbbKey() {
  if (!confirm('Gespeicherten BGBB_Admin-API-Key wirklich entfernen?')) return;
  saving.value = true;
  error.value = null;
  try {
    const res = await api.updateSettings({ clearBgbbAdminApiKey: true });
    hasBgbbAdminApiKey.value = !!res.hasBgbbAdminApiKey;
    bgbbAdminApiKey.value = '';
    successMsg.value = 'BGBB_Admin-API-Key entfernt.';
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Entfernen fehlgeschlagen.';
  } finally {
    saving.value = false;
  }
}

async function testBgbb() {
  testingBgbb.value = true;
  error.value = null;
  bgbbTestMessage.value = null;
  try {
    const res = await api.testBgbbAdminConnection({
      bgbbAdminUrl: bgbbAdminUrl.value.trim(),
      bgbbAdminApiKey: bgbbAdminApiKey.value.trim() || undefined,
    });
    bgbbTestMessage.value = res.message;
    bgbbTestComplete.value = res.hasContactsPermission;
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'BGBB_Admin-Verbindungstest fehlgeschlagen.';
  } finally {
    testingBgbb.value = false;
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
        <label>Name der App in Nextcloud</label>
        <input v-model="appLabel" type="text" class="sm-input" maxlength="40" list="sm-app-label-options" required />
        <datalist id="sm-app-label-options">
          <option value="Unterricht" />
          <option value="Kurse" />
        </datalist>
        <div class="sm-muted" style="margin-top: 4px">
          So heißt die App im Nextcloud-Menü, im Seitentitel und bei Benachrichtigungen (z. B. „Unterricht“ oder „Kurse“).
        </div>
      </div>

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

    <hr style="border: 0; border-top: 1px solid var(--sm-border); margin: 24px 0" />

    <h3 style="margin: 0 0 8px; font-size: 16px">KI-Vorkontrolle (Open WebUI / OpenAI-kompatibel)</h3>
    <p class="sm-muted" style="margin: 0 0 12px">
      Ermöglicht Lehrkräften, Abgaben direkt in der Kontrollansicht per Klick vorkontrollieren zu lassen. Ergebnisse werden immer nur als <strong>Entwurf</strong> gespeichert.
    </p>

    <form v-if="!loading" @submit.prevent="saveAiSettings">
      <div class="sm-field">
        <label style="display: flex; align-items: center; gap: 8px; cursor: pointer">
          <input v-model="aiEnabled" type="checkbox" />
          <span>KI-Vorkontrolle aktivieren</span>
        </label>
      </div>

      <div class="sm-field" style="max-width: 480px">
        <label>Server-URL (Open WebUI oder OpenAI-kompatibel)</label>
        <input
          v-model="aiBaseUrl"
          type="url"
          class="sm-input"
          placeholder="https://chat.bgblumenstrasse.at"
        />
        <div class="sm-muted" style="margin-top: 4px">
          z. B. <code>https://chat.bgblumenstrasse.at</code> oder interne IP wie <code>http://10.10.0.X:3000</code>
        </div>
      </div>

      <div class="sm-field" style="max-width: 480px">
        <label>
          API-Key / Bearer Token
          <span class="sm-muted" style="font-weight: 400">
            ({{ hasAiApiKey ? 'Key hinterlegt – leer lassen zum Behalten' : 'kein Key hinterlegt' }})
          </span>
        </label>
        <div class="sm-flex-gap">
          <input
            v-model="aiApiKey"
            type="password"
            class="sm-input"
            style="flex: 1"
            placeholder="sk-..."
            autocomplete="new-password"
          />
          <button
            v-if="hasAiApiKey"
            type="button"
            class="sm-btn sm-btn-danger sm-btn-sm"
            :disabled="saving"
            @click="clearAiKey"
          >
            Key entfernen
          </button>
        </div>
      </div>

      <div class="sm-field" style="max-width: 480px">
        <label>Modell-ID (z. B. Vision-Modell wie Qwen)</label>
        <div class="sm-flex-gap">
          <input
            v-model="aiModel"
            type="text"
            class="sm-input"
            style="flex: 1"
            placeholder="z. B. qwen3.5:35b oder qwen2.5vl:latest"
          />
          <button type="button" class="sm-btn sm-btn-sm" :disabled="testingAi" @click="testAi">
            {{ testingAi ? 'Teste …' : 'Verbindung testen & Modelle laden' }}
          </button>
        </div>
        <div v-if="aiTestMessage" class="sm-alert sm-alert-success" style="margin-top: 8px; margin-bottom: 0">
          {{ aiTestMessage }}
        </div>
        <div v-if="aiTestModels.length > 0" class="sm-flex-gap" style="margin-top: 8px; flex-wrap: wrap">
          <button
            v-for="m in aiTestModels"
            :key="m"
            type="button"
            class="sm-tab"
            :class="{ active: aiModel === m }"
            @click="aiModel = m"
          >
            {{ m }}
          </button>
        </div>
      </div>

      <div class="sm-field" style="max-width: 640px">
        <label>System-Prompt</label>
        <textarea v-model="aiSystemPrompt" class="sm-textarea" rows="4"></textarea>
      </div>

      <button type="submit" class="sm-btn sm-btn-primary" :disabled="saving">
        KI-Einstellungen speichern
      </button>
    </form>

    <form v-if="!loading" style="margin-top: 24px; padding-top: 18px; border-top: 1px solid var(--sm-border)" @submit.prevent="saveBgbbSettings">
      <h3 style="margin: 0 0 8px; font-size: 16px">BGBB_Admin (Schülerdaten &amp; Elternkontakte)</h3>
      <p class="sm-muted" style="margin: 0 0 12px">
        Verbindet den SchoolManager über die Bot-API (<code>/api/v1/bot</code>) mit BGBB_Admin, um Elternkontakte,
        Telefonnummern und Adressen im Schüler-Infofenster sowie beim E-Mail-Versand anzuzeigen (erfordert Key mit Rechten
        <code>read</code> und <code>contacts</code>).
      </p>

      <div class="sm-field" style="max-width: 480px">
        <label>BGBB_Admin-URL</label>
        <input
          v-model="bgbbAdminUrl"
          type="url"
          class="sm-input"
          placeholder="http://10.10.0.X:3002"
        />
      </div>

      <div class="sm-field" style="max-width: 480px">
        <label>
          Bot-API-Key
          <span class="sm-muted" style="font-weight: 400">
            ({{ hasBgbbAdminApiKey ? 'Key hinterlegt – leer lassen zum Behalten' : 'kein Key hinterlegt' }})
          </span>
        </label>
        <div class="sm-flex-gap">
          <input
            v-model="bgbbAdminApiKey"
            type="password"
            class="sm-input"
            style="flex: 1"
            placeholder="API-Key aus BGBB_Admin"
            autocomplete="new-password"
          />
          <button
            v-if="hasBgbbAdminApiKey"
            type="button"
            class="sm-btn sm-btn-danger sm-btn-sm"
            :disabled="saving"
            @click="clearBgbbKey"
          >
            Key entfernen
          </button>
        </div>
      </div>

      <div v-if="bgbbTestMessage" class="sm-alert" :class="bgbbTestComplete ? 'sm-alert-success' : 'sm-alert-error'" style="max-width: 480px; margin-bottom: 10px">
        {{ bgbbTestMessage }}
      </div>

      <div class="sm-flex-gap">
        <button type="submit" class="sm-btn sm-btn-primary" :disabled="saving">
          BGBB_Admin speichern
        </button>
        <button type="button" class="sm-btn" :disabled="testingBgbb" @click="testBgbb">
          {{ testingBgbb ? 'Teste …' : 'Verbindung testen' }}
        </button>
      </div>
    </form>

    <TeacherCodesForm v-if="!loading" />
  </div>
</template>
