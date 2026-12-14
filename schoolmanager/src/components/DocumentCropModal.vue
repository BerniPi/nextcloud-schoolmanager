<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import {
  DEFAULT_QUAD,
  renderOrientedPreview,
  type NormalizedPoint,
  type QuadCorners,
  type RotationDeg,
} from '../utils/document-scanner';

const props = defineProps<{
  file: File;
  rotationDeg: RotationDeg;
  autoPortrait: boolean;
  initialCorners: QuadCorners | null;
}>();

const emit = defineEmits<{
  close: [];
  apply: [corners: QuadCorners | null];
}>();

const loading = ref(true);
const loadError = ref<string | null>(null);
const previewUrl = ref<string>('');
const suggestedCorners = ref<QuadCorners>([
  { ...DEFAULT_QUAD[0] },
  { ...DEFAULT_QUAD[1] },
  { ...DEFAULT_QUAD[2] },
  { ...DEFAULT_QUAD[3] },
]);
const corners = ref<QuadCorners>([
  { ...DEFAULT_QUAD[0] },
  { ...DEFAULT_QUAD[1] },
  { ...DEFAULT_QUAD[2] },
  { ...DEFAULT_QUAD[3] },
]);

const stageRef = ref<HTMLElement | null>(null);
const draggingIdx = ref<number | null>(null);

onMounted(async () => {
  try {
    const res = await renderOrientedPreview(props.file, props.rotationDeg, props.autoPortrait);
    previewUrl.value = res.dataUrl;
    suggestedCorners.value = res.suggestedCorners.map((p) => ({ ...p })) as QuadCorners;
    corners.value = (props.initialCorners ?? res.suggestedCorners).map((p) => ({ ...p })) as QuadCorners;
  } catch (e) {
    loadError.value = e instanceof Error ? e.message : 'Vorschau konnte nicht geladen werden.';
  } finally {
    loading.value = false;
  }
});

const cornerLabels = ['Oben links', 'Oben rechts', 'Unten rechts', 'Unten links'];

const polygonPoints = computed(() =>
  corners.value.map((p) => `${(p.x * 1000).toFixed(1)},${(p.y * 1000).toFixed(1)}`).join(' '),
);

const maskPath = computed(() => {
  const [tl, tr, br, bl] = corners.value;
  const toSvg = (p: NormalizedPoint) => `${(p.x * 1000).toFixed(1)} ${(p.y * 1000).toFixed(1)}`;
  return `M 0 0 H 1000 V 1000 H 0 Z M ${toSvg(tl)} L ${toSvg(tr)} L ${toSvg(br)} L ${toSvg(bl)} Z`;
});

function clamp01(val: number): number {
  if (val < 0.01) return 0.01;
  if (val > 0.99) return 0.99;
  return val;
}

function updateCornerFromPointer(idx: number, clientX: number, clientY: number) {
  const el = stageRef.value;
  if (!el) return;
  const rect = el.getBoundingClientRect();
  if (rect.width <= 0 || rect.height <= 0) return;

  const nx = clamp01((clientX - rect.left) / rect.width);
  const ny = clamp01((clientY - rect.top) / rect.height);
  const next = corners.value.map((p) => ({ ...p })) as QuadCorners;
  next[idx] = { x: nx, y: ny };
  corners.value = next;
}

function onHandlePointerDown(idx: number, event: PointerEvent) {
  event.preventDefault();
  draggingIdx.value = idx;
  (event.currentTarget as HTMLElement)?.setPointerCapture?.(event.pointerId);
  updateCornerFromPointer(idx, event.clientX, event.clientY);
}

function onHandlePointerMove(idx: number, event: PointerEvent) {
  if (draggingIdx.value !== idx) return;
  event.preventDefault();
  updateCornerFromPointer(idx, event.clientX, event.clientY);
}

function onHandlePointerUp(idx: number, event: PointerEvent) {
  if (draggingIdx.value !== idx) return;
  draggingIdx.value = null;
  (event.currentTarget as HTMLElement)?.releasePointerCapture?.(event.pointerId);
}

function resetAuto() {
  corners.value = suggestedCorners.value.map((p) => ({ ...p })) as QuadCorners;
}

function useFullImage() {
  emit('apply', null);
}

function applyCrop() {
  emit('apply', corners.value.map((p) => ({ ...p })) as QuadCorners);
}
</script>

<template>
  <div class="sm-modal-backdrop" style="z-index: 10050" @click.self="emit('close')">
    <div class="sm-modal" style="max-width: 680px; width: 96vw; max-height: 92vh; display: flex; flex-direction: column">
      <div class="sm-row-between" style="margin-bottom: 8px">
        <h2 style="margin: 0; font-size: 18px">Zuschneiden &amp; Trapezkorrektur</h2>
        <button type="button" class="sm-btn sm-btn-sm" @click="emit('close')">✕</button>
      </div>
      <p class="sm-muted" style="margin: 0 0 10px; font-size: 13px">
        Ziehe die 4 blauen Eckpunkte auf die Ecken des Blattes. Beim Erstellen des PDFs wird das Blatt automatisch gerade entzerrt.
      </p>

      <div v-if="loading" class="sm-muted" style="padding: 32px; text-align: center">
        Bildvorschau wird geladen …
      </div>
      <div v-else-if="loadError" class="sm-alert sm-alert-error">
        {{ loadError }}
      </div>
      <div
        v-else
        style="flex: 1; min-height: 0; display: flex; align-items: center; justify-content: center; overflow: hidden; background: #1e2228; border-radius: 8px; padding: 10px"
      >
        <div
          ref="stageRef"
          style="position: relative; display: inline-block; max-width: 100%; max-height: 60vh; user-select: none; touch-action: none"
        >
          <img
            :src="previewUrl"
            :alt="file.name"
            draggable="false"
            style="display: block; max-width: 100%; max-height: 60vh; width: auto; height: auto; pointer-events: none"
          />

          <svg
            viewBox="0 0 1000 1000"
            preserveAspectRatio="none"
            style="position: absolute; inset: 0; width: 100%; height: 100%; pointer-events: none"
          >
            <path :d="maskPath" fill="rgba(0, 0, 0, 0.48)" fill-rule="evenodd" />
            <polygon
              :points="polygonPoints"
              fill="none"
              stroke="#0082c9"
              stroke-width="3"
              vector-effect="non-scaling-stroke"
            />
          </svg>

          <button
            v-for="(pt, idx) in corners"
            :key="idx"
            type="button"
            :aria-label="cornerLabels[idx]"
            :style="{
              position: 'absolute',
              left: `${pt.x * 100}%`,
              top: `${pt.y * 100}%`,
              transform: 'translate(-50%, -50%)',
              width: '32px',
              height: '32px',
              borderRadius: '50%',
              border: '3px solid #ffffff',
              background: draggingIdx === idx ? '#005d91' : '#0082c9',
              boxShadow: '0 2px 6px rgba(0,0,0,0.45)',
              cursor: 'grab',
              touchAction: 'none',
              padding: 0,
            }"
            @pointerdown="onHandlePointerDown(idx, $event)"
            @pointermove="onHandlePointerMove(idx, $event)"
            @pointerup="onHandlePointerUp(idx, $event)"
            @pointercancel="onHandlePointerUp(idx, $event)"
          />
        </div>
      </div>

      <div class="sm-row-between" style="margin-top: 12px; gap: 8px; flex-wrap: wrap">
        <div class="sm-flex-gap">
          <button type="button" class="sm-btn sm-btn-sm" :disabled="loading" @click="resetAuto">
            Auto-Erkennung
          </button>
          <button type="button" class="sm-btn sm-btn-sm" :disabled="loading" @click="useFullImage">
            Vollbild
          </button>
        </div>
        <div class="sm-flex-gap">
          <button type="button" class="sm-btn" @click="emit('close')">Abbrechen</button>
          <button type="button" class="sm-btn sm-btn-primary" :disabled="loading || !!loadError" @click="applyCrop">
            Übernehmen
          </button>
        </div>
      </div>
    </div>
  </div>
</template>
