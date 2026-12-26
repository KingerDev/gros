<script setup lang="ts">
import { useGros } from '@/composables/useGros';
import { CHART_RANGES } from '@/lib/gros';

// Prepínač dĺžky časového grafu (1T … Celé).
defineProps<{ active: number }>();
const emit = defineEmits<{ select: [months: number] }>();

const { primary } = useGros();
</script>

<template>
    <div style="display: flex; gap: 6px; flex-wrap: wrap">
        <button
            v-for="r in CHART_RANGES"
            :key="r.months"
            type="button"
            style="padding: 5px 11px; border-radius: 9px; font-size: 12px; font-weight: 600; cursor: pointer"
            :style="active === r.months ? { color: '#fff', background: primary } : { color: 'var(--g-ink-2)', background: 'var(--g-track)' }"
            @click="emit('select', r.months)"
        >
            {{ r.label }}
        </button>
    </div>
</template>
