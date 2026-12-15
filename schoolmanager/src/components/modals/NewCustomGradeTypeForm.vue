<script setup lang="ts">
// Kleines Formular "Neue eigene Notenart" für die Kurs-Dialoge. Legt eine
// Lehrkraft-Vorlage an und meldet sie per 'created', damit der Dialog sie
// sofort für den Unterricht anhaken kann. Bewusst kein <form>: das Formular
// steckt im Kurs-Dialog schon in einem <form>.
import { reactive, ref } from 'vue';
import { api } from '../../api/client';
import type { CustomGradeTypeTemplate } from '../../types';
import { parseThreshold } from '../../utils/assessment-grade';

const emit = defineEmits<{
  (e: 'created', template: CustomGradeTypeTemplate, templates: CustomGradeTypeTemplate[]): void;
}>();

const form = reactive<{ label: string; weight: string | number }>({ label: '', weight: '10' });
const saving = ref(false);
const error = ref<string | null>(null);

async function create() {
  const label = form.label.trim();
  const weight = parseThreshold(form.weight);
  if (!label) {
    error.value = 'Bitte einen Namen für die Notenart angeben.';
    return;
  }
  if (weight === null || weight < 0 || weight > 100) {
    error.value = 'Die Gewichtung muss zwischen 0 und 100 liegen.';
    return;
  }
  saving.value = true;
  error.value = null;
  try {
    const res = await api.saveCustomGradeType({ label, weight });
    form.label = '';
    form.weight = '10';
    emit('created', res.template, res.templates);
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Notenart konnte nicht angelegt werden.';
  } finally {
    saving.value = false;
  }
}
</script>

<template>
  <div>
    <div class="sm-flex-gap" style="align-items: flex-end">
      <div class="sm-field" style="flex: 1; margin-bottom: 0">
        <label>Neue Notenart</label>
        <input
          v-model="form.label"
          type="text"
          class="sm-input"
          placeholder="z. B. Projektarbeit, Referat"
          maxlength="100"
          @keydown.enter.prevent="create"
        />
      </div>
      <div class="sm-field" style="width: 110px; margin-bottom: 0">
        <label>Gewichtung (%)</label>
        <input
          v-model="form.weight"
          type="number"
          min="0"
          max="100"
          step="1"
          class="sm-input"
          @keydown.enter.prevent="create"
        />
      </div>
      <button type="button" class="sm-btn" :disabled="saving || !form.label.trim()" @click="create">
        {{ saving ? 'Anlegen …' : 'Anlegen' }}
      </button>
    </div>
    <div v-if="error" class="sm-alert sm-alert-error" style="margin-top: 6px; padding: 6px 10px; font-size: 13px">
      {{ error }}
    </div>
  </div>
</template>
