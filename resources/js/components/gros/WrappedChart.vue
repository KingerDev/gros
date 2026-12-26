<script setup lang="ts">
// Malý graf k sekcii analýzy. Kreslí sa z čísel roka, nie z textu modelu.
import MonthlyBars from '@/components/gros/MonthlyBars.vue';
import RankList from '@/components/gros/RankList.vue';
import { useGros } from '@/composables/useGros';
import type { AnalysisChart, WrappedData, WrappedHistoryRow } from '@/lib/wrapped';
import { computed } from 'vue';

const props = defineProps<{ kind: AnalysisChart; data: WrappedData; history: WrappedHistoryRow[] }>();

const { eur } = useGros();

const pair = (income: number, expense: number) => [
    { value: income, color: 'var(--g-good-fill)', title: `Príjmy ${eur(income)}` },
    { value: expense, color: 'var(--g-silver)', title: `Výdavky ${eur(expense)}` },
];
const bars = computed(() => {
    if (props.kind === 'months') return props.data.months.list.map((m) => ({ label: m.label, name: m.name, bars: pair(m.income, m.expense) }));
    if (props.kind === 'history') return props.history.map((h) => ({ label: String(h.year), name: String(h.year), bars: pair(h.income, h.expense) }));
    if (props.kind === 'weekday')
        return (props.data.weekday?.list ?? []).map((w) => ({
            label: w.name.slice(0, 2),
            name: w.name,
            bars: [{ value: w.amount, color: 'var(--g-accent)', title: eur(w.amount) }],
        }));
    return [];
});
const categories = computed(() =>
    props.data.categories.top.map((c) => ({
        label: c.name,
        note: c.previous === null ? undefined : `predtým ${eur(c.previous)}`,
        amount: c.amount,
        color: c.color,
    })),
);
</script>

<template>
    <RankList v-if="kind === 'categories'" :rows="categories" />
    <MonthlyBars v-else-if="bars.length" :items="bars" :height="140" :bar-max="kind === 'weekday' ? 34 : 18" />
</template>
