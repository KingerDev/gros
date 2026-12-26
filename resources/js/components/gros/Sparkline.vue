<script setup lang="ts">
// Malá krivka bez osí: len tvar, čísla sú vedľa nej.
import { computed } from 'vue';

const props = withDefaults(defineProps<{ values: number[]; color?: string; height?: number }>(), { color: 'var(--g-accent)', height: 38 });

const path = computed(() => {
    const lo = Math.min(...props.values);
    const range = Math.max(...props.values) - lo;
    const n = Math.max(1, props.values.length - 1);
    return props.values
        .map((v, i) => `${i ? 'L' : 'M'}${((i / n) * 100).toFixed(2)},${(range ? 36 - ((v - lo) / range) * 32 : 20).toFixed(2)}`)
        .join(' ');
});
</script>

<template>
    <svg viewBox="0 0 100 40" preserveAspectRatio="none" :height="height" aria-hidden="true">
        <path :d="path" :stroke="color" vector-effect="non-scaling-stroke" />
    </svg>
</template>

<style scoped>
svg {
    display: block;
    width: 100%;
    overflow: visible;
}
path {
    fill: none;
    stroke-width: 2;
    stroke-linejoin: round;
    stroke-linecap: round;
}
</style>
