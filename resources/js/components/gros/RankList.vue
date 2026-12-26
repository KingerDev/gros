<script setup lang="ts">
// Poradie podľa sumy: názov, suma a pruh voči najväčšej.
import { useGros } from '@/composables/useGros';
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';

const props = defineProps<{ rows: { label: string; note?: string; amount: number; href?: string; color?: string }[] }>();
const { eur } = useGros();
const max = computed(() => Math.max(1, ...props.rows.map((r) => r.amount)));
</script>

<template>
    <div class="list">
        <component :is="r.href ? Link : 'div'" v-for="r in rows" :key="r.label" :href="r.href" class="rank">
            <span class="line">
                <span class="name"
                    >{{ r.label }} <small v-if="r.note">{{ r.note }}</small></span
                >
                <b>{{ eur(r.amount) }}</b>
            </span>
            <span class="bar"><i :style="{ width: (Math.max(0, r.amount) / max) * 100 + '%', background: r.color }"></i></span>
        </component>
    </div>
</template>

<style scoped>
.list {
    display: grid;
    gap: 13px;
    margin-top: 16px;
}
.rank,
.bar,
.bar i {
    display: block;
}
.line {
    display: flex;
    justify-content: space-between;
    gap: 12px;
}
.name {
    overflow: hidden;
    font-weight: 500;
    text-overflow: ellipsis;
    white-space: nowrap;
}
a:hover .name {
    text-decoration: underline;
    text-decoration-color: var(--g-line-2);
    text-underline-offset: 4px;
}
small {
    font-size: 12.5px;
    font-weight: 400;
    color: var(--g-ink-3);
}
b {
    font-weight: 600;
    font-variant-numeric: tabular-nums;
}
.bar {
    height: 5px;
    margin-top: 6px;
    border-radius: 3px;
    background: var(--g-track);
}
.bar i {
    height: 100%;
    border-radius: 3px;
    background: var(--g-accent);
}
</style>
