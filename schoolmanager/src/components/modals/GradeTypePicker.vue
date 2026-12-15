<script setup lang="ts">
import type { GradeType } from '../../types';

const selected = defineModel<GradeType[]>({ required: true });

const OPTIONS: Array<{ id: GradeType; label: string }> = [
  { id: 'hausuebungen', label: 'Hausübungen' },
  { id: 'mitarbeit', label: 'Mitarbeit' },
  { id: 'tests', label: 'Tests' },
  { id: 'schularbeiten', label: 'Schularbeiten' },
  { id: 'muendliche_pruefungen', label: 'Mündliche Prüfungen' },
  { id: 'ueberpruefungen', label: 'Überprüfungen' },
];
</script>

<template>
  <div class="sm-field" role="group" aria-label="Notenarten">
    <label>Notenarten</label>
    <div class="sm-flex-gap" style="flex-wrap: wrap; gap: 6px 18px">
      <label
        v-for="option in OPTIONS"
        :key="option.id"
        style="display: inline-flex; align-items: center; gap: 6px; margin: 0; font-weight: normal; cursor: pointer"
      >
        <input v-model="selected" type="checkbox" :value="option.id" />
        {{ option.label }}
      </label>
    </div>
  </div>
</template>
