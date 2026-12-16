<script setup lang="ts">
// Kompakte Liste der hinterlegten Dateien einer Arbeit (Angabe A/B, Lösung …).
// Nur für Lehrkräfte – die Dateien werden Schülern nie angezeigt.
import { api } from '../../api/client';
import { formatFileSize } from '../../utils/hue';
import type { AssessmentFile } from '../../types';

defineProps<{
  files: AssessmentFile[];
  /** Mit Löschen-Knopf (im Bearbeiten-Dialog). */
  removable?: boolean;
}>();

const emit = defineEmits<{
  remove: [file: AssessmentFile];
}>();
</script>

<template>
  <div v-if="files.length > 0" class="sm-file-chips">
    <span v-for="file in files" :key="file.id" class="sm-file-chip">
      <a
        :href="api.assessmentFileUrl(file.id)"
        target="_blank"
        rel="noopener"
        :title="`${file.fileName} (${formatFileSize(file.fileSize)}) herunterladen`"
      >
        📎 <strong v-if="file.label">{{ file.label }}:</strong> {{ file.fileName }}
      </a>
      <button
        v-if="removable"
        type="button"
        class="sm-file-chip-remove"
        :aria-label="`${file.fileName} löschen`"
        title="Datei löschen"
        @click="emit('remove', file)"
      >
        ×
      </button>
    </span>
  </div>
</template>
