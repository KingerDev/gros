<script setup lang="ts">
import { useGros } from '@/composables/useGros';
import { computed } from 'vue';

// Medziobdobná zmena ▲/▼ X %. `invert` = rast je zlý (výdavky).
// `eur` = `pct` je rozdiel v € (napr. ušetrené, kde % pri zmene znamienka nedáva zmysel).
const props = defineProps<{ pct: number | null; invert?: boolean; label?: string; eur?: boolean }>();

const { num, eur: fmtEur } = useGros();

const good = computed(() => (props.pct === null ? true : props.invert ? props.pct <= 0 : props.pct >= 0));

// od 10 % bez desatinného miesta — „100,0 %" je zbytočná presnosť
const value = computed(() => {
    const a = Math.abs(props.pct ?? 0);
    return props.eur ? fmtEur(a) : num(a, a >= 10 ? 0 : 1) + ' %';
});
</script>

<template>
    <div v-if="pct !== null" style="display: flex; flex-wrap: wrap; align-items: center; gap: 4px 6px; margin-top: 8px; font-size: 12px">
        <span
            style="font-weight: 700; padding: 3px 8px; border-radius: 20px; white-space: nowrap"
            :style="{ color: good ? '#2ba35a' : '#e8544e', background: good ? '#e6f7ec' : '#fdeaea' }"
            >{{ pct >= 0 ? '▲' : '▼' }}&nbsp;{{ value }}</span
        >
        <span v-if="label" style="color: #9a9cab; font-weight: 600; white-space: nowrap">{{ label }}</span>
    </div>
</template>
