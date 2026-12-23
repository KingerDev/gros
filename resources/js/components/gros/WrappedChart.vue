<script setup lang="ts">
// Malý graf k sekcii analýzy — kreslí sa z čísel roka, nie z textu modelu.
import { useGros } from '@/composables/useGros';
import type { AnalysisChart, WrappedData, WrappedHistoryRow } from '@/lib/wrapped';
import { computed } from 'vue';

const props = defineProps<{ kind: AnalysisChart; data: WrappedData; history: WrappedHistoryRow[] }>();
const { eur, primary } = useGros();

const maxMonth = computed(() => Math.max(1, ...props.data.months.list.map((m) => Math.max(m.income, m.expense))));
const cats = computed(() => props.data.categories.top);
const maxCat = computed(() => Math.max(1, ...cats.value.map((c) => Math.max(c.amount, c.previous ?? 0))));
const maxHistory = computed(() => Math.max(1, ...props.history.map((h) => Math.max(h.income, h.expense))));
const weekdays = computed(() => props.data.weekday?.list ?? []);
const maxWeekday = computed(() => Math.max(1, ...weekdays.value.map((w) => w.amount)));
</script>

<template>
    <div v-if="kind === 'months'" style="display: flex; align-items: flex-end; gap: 5px; height: 130px">
        <div
            v-for="m in data.months.list"
            :key="m.month"
            style="flex: 1; height: 100%; display: flex; flex-direction: column; justify-content: flex-end; align-items: center; gap: 4px"
            :title="m.name + ': príjmy ' + eur(m.income) + ', výdavky ' + eur(m.expense)"
        >
            <div style="display: flex; align-items: flex-end; gap: 2px; width: 100%; height: 100%">
                <div style="flex: 1; border-radius: 3px 3px 0 0; background: #2ba35a; opacity: 0.35" :style="{ height: (m.income / maxMonth) * 100 + '%' }" />
                <div style="flex: 1; border-radius: 3px 3px 0 0" :style="{ height: (m.expense / maxMonth) * 100 + '%', background: primary }" />
            </div>
            <span style="font-size: 10px; color: #9a9cab; font-weight: 600">{{ m.label }}</span>
        </div>
    </div>

    <div v-else-if="kind === 'categories'" style="display: flex; flex-direction: column; gap: 9px">
        <div v-for="c in cats" :key="c.id">
            <div style="display: flex; justify-content: space-between; font-size: 12px; margin-bottom: 3px">
                <span style="font-weight: 600">{{ c.name }}</span>
                <span><b>{{ eur(c.amount) }}</b><template v-if="c.previous !== null"> · predtým {{ eur(c.previous) }}</template></span>
            </div>
            <div style="height: 6px; border-radius: 6px; background: #f1f0ec; overflow: hidden">
                <div style="height: 100%; border-radius: 6px" :style="{ width: (c.amount / maxCat) * 100 + '%', background: c.color }" />
            </div>
            <div v-if="c.previous !== null" style="height: 3px; border-radius: 3px; background: #f1f0ec; overflow: hidden; margin-top: 2px">
                <div style="height: 100%; border-radius: 3px; background: #9a9cab" :style="{ width: (c.previous / maxCat) * 100 + '%' }" />
            </div>
        </div>
    </div>

    <div v-else-if="kind === 'history' && history.length" style="display: flex; align-items: flex-end; gap: 14px; height: 130px">
        <div v-for="h in history" :key="h.year" style="flex: 1; height: 100%; display: flex; flex-direction: column; justify-content: flex-end; align-items: center; gap: 4px">
            <div style="display: flex; align-items: flex-end; gap: 3px; width: 100%; height: 100%; max-width: 70px">
                <div style="flex: 1; border-radius: 4px 4px 0 0; background: #2ba35a" :style="{ height: (h.income / maxHistory) * 100 + '%' }" :title="'Príjmy ' + eur(h.income)" />
                <div style="flex: 1; border-radius: 4px 4px 0 0" :style="{ height: (h.expense / maxHistory) * 100 + '%', background: primary }" :title="'Výdavky ' + eur(h.expense)" />
            </div>
            <span style="font-size: 11px; color: #9a9cab; font-weight: 700">{{ h.year }}</span>
        </div>
    </div>

    <div v-else-if="kind === 'weekday' && weekdays.length" style="display: flex; align-items: flex-end; gap: 6px; height: 110px">
        <div v-for="w in weekdays" :key="w.day" style="flex: 1; height: 100%; display: flex; flex-direction: column; justify-content: flex-end; align-items: center; gap: 4px" :title="w.name + ': ' + eur(w.amount)">
            <div style="width: 100%; border-radius: 4px 4px 0 0" :style="{ height: (w.amount / maxWeekday) * 100 + '%', background: w.day === data.weekday?.top.day ? '#e8544e' : primary }" />
            <span style="font-size: 10px; color: #9a9cab; font-weight: 700">{{ w.name.slice(0, 2) }}</span>
        </div>
    </div>
</template>
