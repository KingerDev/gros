<script setup lang="ts">
// Posuvník v štýle Groša: vyplnená časť dráhy ukazuje hodnotu.
import { computed } from 'vue';

const props = withDefaults(defineProps<{ min?: number; max: number; step?: number; label: string }>(), { min: 0, step: 1 });
const value = defineModel<number>({ required: true });
const fill = computed(() => Math.max(0, Math.min(100, ((Number(value.value) - props.min) / Math.max(1e-9, props.max - props.min)) * 100)));
</script>

<template>
    <input v-model.number="value" type="range" :min="min" :max="max" :step="step" :aria-label="label" :style="{ '--p': fill + '%' }" />
</template>

<style scoped>
input {
    --track: linear-gradient(90deg, var(--g-accent) var(--p), var(--g-track) var(--p));
    display: block;
    width: 100%;
    height: 28px;
    appearance: none;
    background: none;
    cursor: pointer;
}
input::-webkit-slider-runnable-track {
    height: 6px;
    border-radius: 3px;
    background: var(--track);
}
input::-moz-range-track {
    height: 6px;
    border-radius: 3px;
    background: var(--track);
}
input::-webkit-slider-thumb {
    appearance: none;
    width: 22px;
    height: 22px;
    margin-top: -8px;
    border-radius: 50%;
    border: 3px solid var(--g-card);
    background: var(--g-accent);
    box-shadow: 0 1px 5px rgba(0, 0, 0, 0.3);
}
input::-moz-range-thumb {
    width: 16px;
    height: 16px;
    border-radius: 50%;
    border: 3px solid var(--g-card);
    background: var(--g-accent);
}
</style>
