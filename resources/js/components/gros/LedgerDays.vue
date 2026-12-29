<script setup lang="ts" generic="T extends { id: number; date: string }">
// Zoznam zoskupený po dňoch; riadok kreslí rodič cez slot. Dlhé zoznamy sa
// dokresľujú pri rolovaní.
import { dayName } from '@/lib/days';
import { useInfiniteScroll } from '@vueuse/core';
import { computed, ref, watch } from 'vue';

const props = defineProps<{
    items: T[];
    total?: (list: T[]) => string | null;
    /** Čo zoznam ukazuje (obdobie, filter). */
    scope?: string;
}>();
defineSlots<{ default(p: { item: T }): unknown }>();

const PAGE = 120;
const limit = ref(PAGE);
// len pri inom výbere; po úprave riadku ostáva zoznam rozbalený, nech stránka neodskočí
watch(
    () => props.scope,
    () => (limit.value = PAGE),
);
useInfiniteScroll(typeof window === 'undefined' ? null : window, () => void (limit.value += PAGE), {
    distance: 900,
    canLoadMore: () => limit.value < props.items.length,
});

const days = computed(() => {
    const out: { key: string; list: T[] }[] = [];
    for (const t of props.items.slice(0, limit.value)) {
        const key = t.date.slice(0, 10);
        if (out[out.length - 1]?.key !== key) out.push({ key, list: [] });
        out[out.length - 1].list.push(t);
    }
    return out;
});
</script>

<template>
    <section v-for="d in days" :key="d.key" class="day">
        <header>
            <h2>{{ dayName(d.key) }}</h2>
            <span v-if="total">{{ total(d.list) }}</span>
        </header>
        <div class="rows">
            <template v-for="t in d.list" :key="t.id"><slot :item="t" /></template>
        </div>
    </section>
</template>

<style scoped>
.day {
    margin-top: 18px;
}
header {
    display: flex;
    justify-content: space-between;
    gap: 12px;
    padding: 0 18px 7px 6px;
    font-size: 13px;
    color: var(--g-ink-3);
    font-variant-numeric: tabular-nums;
}
h2 {
    font-weight: 600;
    color: var(--g-ink-2);
}
.rows {
    padding: 6px;
    border-radius: 20px;
    background: var(--g-card);
    box-shadow: var(--g-shadow);
}
</style>
