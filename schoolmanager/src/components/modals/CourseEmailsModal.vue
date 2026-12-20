<script setup lang="ts">
import { computed, ref } from 'vue';
import { api } from '../../api/client';
import type { Course, CourseEmailsResponse } from '../../types';

const show = ref(false);
const loading = ref(false);
const loadingParents = ref(false);
const error = ref<string | null>(null);
const copyMsg = ref<string | null>(null);
const courseRef = ref<Course | null>(null);
const data = ref<CourseEmailsResponse | null>(null);

const studentEmailList = computed(() => {
  const seen = new Set<string>();
  const out: string[] = [];
  for (const row of data.value?.studentEmails ?? []) {
    const key = row.email.toLowerCase();
    if (!seen.has(key)) {
      seen.add(key);
      out.push(row.email);
    }
  }
  return out;
});

const parentEmailList = computed(() => {
  const seen = new Set<string>();
  const out: string[] = [];
  for (const row of data.value?.parentEmails ?? []) {
    const key = row.email.toLowerCase();
    if (!seen.has(key)) {
      seen.add(key);
      out.push(row.email);
    }
  }
  return out;
});

let openRequest = 0;

async function open(course: Course) {
  courseRef.value = course;
  show.value = true;
  loading.value = true;
  loadingParents.value = false;
  error.value = null;
  copyMsg.value = null;
  data.value = null;

  // Schüleradressen sofort zeigen; die Elternadressen aus BGBB_Admin kommen nach.
  const request = ++openRequest;
  try {
    const res = await api.getCourseEmails(course.id, false);
    if (request !== openRequest) return;
    data.value = res;
  } catch (e) {
    if (request !== openRequest) return;
    error.value = e instanceof Error ? e.message : 'E-Mail-Adressen konnten nicht geladen werden.';
  } finally {
    if (request === openRequest) loading.value = false;
  }

  if (!data.value?.bgbbAdminEnabled) return;
  loadingParents.value = true;
  try {
    const res = await api.getCourseEmails(course.id, true);
    if (request === openRequest) data.value = res;
  } catch (e) {
    if (request === openRequest && data.value) {
      data.value.bgbbAdminError = e instanceof Error ? e.message : 'Elternkontakte konnten nicht geladen werden.';
    }
  } finally {
    if (request === openRequest) loadingParents.value = false;
  }
}

async function copyEmails(list: string[], separator: '; ' | ', ', label: string) {
  if (list.length === 0) return;
  try {
    await navigator.clipboard.writeText(list.join(separator));
    copyMsg.value = `${list.length} ${label}-Adresse(n) kopiert.`;
  } catch {
    copyMsg.value = 'Kopieren in die Zwischenablage nicht möglich – bitte manuell markieren.';
  }
}

function mailtoBccUrl(list: string[]): string {
  return `mailto:?bcc=${encodeURIComponent(list.join(','))}`;
}

defineExpose({ open });
</script>

<template>
  <div v-if="show" class="sm-modal-backdrop" @click.self="show = false">
    <div class="sm-modal" style="max-width: 620px">
      <h2>E-Mail-Adressen · {{ courseRef?.groupDisplayName }} · {{ courseRef?.subject }}</h2>

      <div v-if="error" class="sm-alert sm-alert-error">{{ error }}</div>
      <div v-if="copyMsg" class="sm-alert sm-alert-success">{{ copyMsg }}</div>

      <div v-if="loading" class="sm-muted">Lade E-Mail-Adressen …</div>

      <template v-else-if="data">
        <!-- Schüler-E-Mails -->
        <div style="margin-bottom: 16px">
          <div class="sm-row-between" style="flex-wrap: wrap; gap: 8px; margin-bottom: 8px">
            <h3 style="margin: 0; font-size: 15px">Schüler-E-Mails ({{ studentEmailList.length }})</h3>
            <div v-if="studentEmailList.length > 0" class="sm-flex-gap">
              <button type="button" class="sm-btn sm-btn-sm" @click="copyEmails(studentEmailList, '; ', 'Schüler')">
                Kopieren (;)
              </button>
              <button type="button" class="sm-btn sm-btn-sm" @click="copyEmails(studentEmailList, ', ', 'Schüler')">
                Kopieren (,)
              </button>
              <a class="sm-btn sm-btn-primary sm-btn-sm" :href="mailtoBccUrl(studentEmailList)">
                Mail öffnen (BCC)
              </a>
            </div>
          </div>

          <div v-if="studentEmailList.length === 0" class="sm-muted" style="font-size: 13px">
            Keine Schüler-E-Mail-Adressen hinterlegt.
          </div>
          <textarea
            v-else
            class="sm-textarea"
            rows="3"
            readonly
            :value="studentEmailList.join('; ')"
            style="font-size: 12px"
          ></textarea>
          <div v-if="data.missingStudentEmails.length > 0" class="sm-muted" style="font-size: 12px; margin-top: 4px">
            Ohne E-Mail ({{ data.missingStudentEmails.length }}):
            {{ data.missingStudentEmails.map((m) => m.displayName).join(', ') }}
          </div>
        </div>

        <!-- Eltern-E-Mails (BGBB_Admin) -->
        <div v-if="data.bgbbAdminEnabled" style="padding-top: 12px; border-top: 1px solid var(--sm-border)">
          <div class="sm-row-between" style="flex-wrap: wrap; gap: 8px; margin-bottom: 8px">
            <h3 style="margin: 0; font-size: 15px">
              Eltern-E-Mails (BGBB_Admin)
              <span v-if="!loadingParents">({{ parentEmailList.length }})</span>
            </h3>
            <div v-if="!loadingParents && parentEmailList.length > 0" class="sm-flex-gap">
              <button type="button" class="sm-btn sm-btn-sm" @click="copyEmails(parentEmailList, '; ', 'Eltern')">
                Kopieren (;)
              </button>
              <button type="button" class="sm-btn sm-btn-sm" @click="copyEmails(parentEmailList, ', ', 'Eltern')">
                Kopieren (,)
              </button>
              <a class="sm-btn sm-btn-primary sm-btn-sm" :href="mailtoBccUrl(parentEmailList)">
                Mail öffnen (BCC)
              </a>
            </div>
          </div>

          <div v-if="loadingParents" class="sm-muted" style="font-size: 13px">
            Lade Elternkontakte aus BGBB_Admin …
          </div>
          <div v-else-if="data.bgbbAdminError" class="sm-alert sm-alert-error" style="font-size: 13px">
            {{ data.bgbbAdminError }}
          </div>
          <template v-else>
            <div v-if="parentEmailList.length === 0" class="sm-muted" style="font-size: 13px">
              Keine Eltern-E-Mail-Adressen gefunden.
            </div>
            <textarea
              v-else
              class="sm-textarea"
              rows="3"
              readonly
              :value="parentEmailList.join('; ')"
              style="font-size: 12px"
            ></textarea>
            <div v-if="data.missingParentEmails.length > 0" class="sm-muted" style="font-size: 12px; margin-top: 4px">
              Ohne Eltern-E-Mail ({{ data.missingParentEmails.length }}):
              {{ data.missingParentEmails.map((m) => m.displayName).join(', ') }}
            </div>
          </template>
        </div>
      </template>

      <div class="sm-flex-gap" style="justify-content: flex-end; margin-top: 16px">
        <button type="button" class="sm-btn" @click="show = false">Schließen</button>
      </div>
    </div>
  </div>
</template>
