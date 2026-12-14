<script setup lang="ts">
import { computed } from 'vue';
import type { SaveQueue } from '../../utils/save-queue';

const props = defineProps<{ queue: SaveQueue }>();

const errors = computed(() => [...props.queue.state.errors.values()]);
const canRetry = computed(() => errors.value.some((e) => e.retry));
</script>

<template>
  <div style="margin-bottom: 8px" aria-live="polite">
    <div v-if="errors.length > 0" class="sm-alert sm-alert-error" style="margin-bottom: 0">
      <strong>Nicht gespeichert:</strong>
      <div v-for="(err, i) in errors" :key="i">{{ err.message }}</div>
      <button
        v-if="canRetry"
        type="button"
        class="sm-btn sm-btn-sm"
        style="margin-top: 6px"
        :disabled="queue.state.pending > 0"
        @click="queue.retryFailed()"
      >
        Erneut versuchen
      </button>
    </div>
    <div v-else class="sm-muted" style="font-size: 13px">
      <template v-if="queue.state.pending > 0">Speichert …</template>
      <template v-else-if="queue.state.saved">✓ Gespeichert</template>
      <template v-else>Änderungen werden beim Verlassen eines Feldes automatisch gespeichert.</template>
    </div>
  </div>
</template>
