<script setup lang="ts">
// Najbližšie platby na osi dní: výška stopky = suma. Os a zoznam sa zvýrazňujú spolu.
import { useGros } from '@/composables/useGros';
import { useElementSize } from '@vueuse/core';
import { computed, ref } from 'vue';

interface Item {
    name: string;
    amount: number;
    date: string;
    color: string;
    kind: 'subscription' | 'loan';
    from_wage?: boolean;
}
const props = defineProps<{ items: Item[]; days: number }>();
const { eur } = useGros();

const wrap = ref<HTMLElement | null>(null);
const { width } = useElementSize(wrap);
const active = ref<number | null>(null);

const H = 128;
const BASE = H - 26;
const DAY = 86_400_000;
const today = new Date();
today.setHours(0, 0, 0, 0);

const x = (day: number) => 10 + (Math.max(0, Math.min(props.days, day)) / props.days) * Math.max(0, width.value - 20);
const dayOf = (iso: string) => Math.round((new Date(iso.slice(0, 10) + 'T00:00:00').getTime() - today.getTime()) / DAY);
const short = (d: Date) => `${d.getDate()}. ${d.getMonth() + 1}.`;

const max = computed(() => Math.max(1, ...props.items.map((i) => i.amount)));
const rows = computed(() => {
    const seen = new Map<number, number>();
    return props.items.map((item) => {
        const day = dayOf(item.date);
        // viac platieb v jeden deň stojí vedľa seba
        const nth = seen.get(day) ?? 0;
        seen.set(day, nth + 1);
        return {
            ...item,
            when: day <= 0 ? 'dnes' : day === 1 ? 'zajtra' : short(new Date(item.date.slice(0, 10) + 'T00:00:00')),
            x: x(day) + nth * 13,
            top: BASE - 10 - (item.amount / max.value) * (BASE - 24),
        };
    });
});
const ticks = computed(() => {
    const step = width.value < 420 ? 10 : 5;
    return Array.from({ length: Math.floor(props.days / step) + 1 }, (_, i) => {
        const day = i * step;
        return { day, x: x(day), text: day === 0 ? 'dnes' : short(new Date(today.getTime() + day * DAY + DAY / 2)) };
    });
});
</script>

<template>
    <div>
        <div ref="wrap" class="axis" aria-hidden="true">
            <svg v-if="width" :width="width" :height="H">
                <line x1="0" :x2="width" :y1="BASE" :y2="BASE" class="base" />
                <g v-for="t in ticks" :key="t.day">
                    <line :x1="t.x" :x2="t.x" :y1="BASE" :y2="BASE + 5" class="base" />
                    <text
                        :x="t.x"
                        :y="H - 4"
                        :text-anchor="t.day === 0 ? 'start' : t.day === days ? 'end' : 'middle'"
                        :dx="t.day === 0 ? -10 : t.day === days ? 10 : 0"
                    >
                        {{ t.text }}
                    </text>
                </g>
                <g
                    v-for="(r, i) in rows"
                    :key="i"
                    class="stem"
                    :class="{ dim: active !== null && active !== i }"
                    :style="{ '--c': r.color || 'var(--g-accent)' }"
                    @pointerenter="active = i"
                    @pointerleave="active = null"
                >
                    <rect :x="r.x - 12" y="0" width="24" :height="BASE" fill="transparent" />
                    <line :x1="r.x" :x2="r.x" :y1="r.top" :y2="BASE" />
                    <circle :cx="r.x" :cy="r.top" :r="active === i ? 7 : 5.5" />
                </g>
            </svg>
        </div>
        <ul>
            <li
                v-for="(r, i) in rows"
                :key="i"
                :class="{ dim: active !== null && active !== i }"
                @pointerenter="active = i"
                @pointerleave="active = null"
            >
                <span class="key" :style="{ background: r.color || 'var(--g-accent)' }"></span>
                <span class="name"
                    >{{ r.name }}<small v-if="r.kind === 'loan'">{{ r.from_wage ? ' z výplaty' : ' splátka' }}</small></span
                >
                <span class="when">{{ r.when }}</span>
                <strong>{{ eur(r.amount) }}</strong>
            </li>
        </ul>
    </div>
</template>

<style scoped>
.axis {
    margin-top: 8px;
    height: 128px;
}
svg {
    display: block;
    overflow: visible;
}
.base {
    stroke: var(--g-line);
}
text {
    fill: var(--g-ink-3);
    font-size: 11.5px;
    font-weight: 500;
}
.stem line {
    stroke: var(--c);
    stroke-width: 2;
    stroke-linecap: round;
}
.stem circle {
    fill: var(--c);
    stroke: var(--g-card);
    stroke-width: 2;
    transition: r 0.15s;
}
.stem,
li {
    transition: opacity 0.15s;
}
.dim {
    opacity: 0.35;
}
ul {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 250px), 1fr));
    column-gap: 30px;
    margin-top: 12px;
}
li {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 8px 0;
    border-top: 1px solid var(--g-line);
    font-size: 13.5px;
    font-weight: 500;
}
.key {
    width: 8px;
    height: 8px;
    border-radius: 50%;
    flex-shrink: 0;
}
.name {
    flex: 1;
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.name small,
.when {
    font-size: 12px;
    color: var(--g-ink-3);
}
.when {
    white-space: nowrap;
}
li strong {
    min-width: 76px;
    text-align: right;
    font-weight: 600;
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
}
</style>
