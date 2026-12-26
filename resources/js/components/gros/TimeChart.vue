<script setup lang="ts">
// Časový graf, ktorý sa číta kurzorom: `hover` je bod pod kurzorom, `span` úsek
// vybraný potiahnutím. Čísla okolo grafu si podľa nich mení rodič. K hlavnej krivke
// sa dajú pridať vedľajšie čiary (vklady), pás medzi dvoma scenármi a bodky (nákupy).
import { useGros } from '@/composables/useGros';
import { useElementSize } from '@vueuse/core';
import { computed, ref, watch } from 'vue';

interface Point {
    label: string;
    value: number;
}
interface Marker {
    index: number;
    label: string;
}

const props = withDefaults(
    defineProps<{
        points: Point[];
        markers?: Marker[];
        lines?: { values: number[]; color?: string }[];
        band?: { lo: number[]; hi: number[] } | null;
        dots?: { index: number; color: string }[];
        height?: number;
        /** Farba krivky; inak farba appky. */
        color?: string;
        /** Os začína nulou (napr. zostatok úveru). */
        fromZero?: boolean;
        name?: string;
        describe: (index: number) => string;
    }>(),
    { markers: () => [], lines: () => [], band: null, dots: () => [], height: 260, color: 'var(--g-accent)', fromZero: false, name: 'Vývoj v čase' },
);
const hover = defineModel<number | null>('hover', { default: null });
const span = defineModel<[number, number] | null>('span', { default: null });

const { eurS, num, settings } = useGros();

const uid = `nw-${Math.random().toString(36).slice(2, 9)}`;
const wrap = ref<HTMLElement | null>(null);
const { width } = useElementSize(wrap);

const PAD = { top: 16, bottom: 28, left: 2 };
const W = computed(() => Math.max(240, width.value));
const padRight = computed(() => (W.value < 480 ? 46 : 62));
const right = computed(() => W.value - padRight.value);
const floor = computed(() => props.height - PAD.bottom);
const lastIndex = computed(() => props.points.length - 1);

// ── os ───────────────────────────────────────────────────────────────────
const scale = computed(() => {
    const vals = [
        ...props.points.map((p) => p.value),
        ...props.lines.flatMap((l) => l.values),
        ...(props.band ? [...props.band.lo, ...props.band.hi] : []),
        ...(props.fromZero ? [0] : []),
    ];
    const lo0 = Math.min(...vals);
    const hi0 = Math.max(...vals);
    const range = hi0 - lo0 || Math.max(1, Math.abs(hi0) * 0.1);
    const rough = range / 3;
    const pow = Math.pow(10, Math.floor(Math.log10(rough)));
    const step = [1, 2, 2.5, 5, 10].map((m) => m * pow).find((s) => s >= rough) ?? pow * 10;
    const lo = props.fromZero && lo0 >= 0 ? 0 : lo0 - range * 0.12;
    const hi = hi0 + range * 0.08;
    const ticks: number[] = [];
    for (let t = Math.ceil(lo / step) * step; t <= hi; t += step) ticks.push(Math.round(t * 100) / 100 || 0); // || 0: bez „-0"
    return { lo, hi, step, ticks };
});
function tickLabel(v: number): string {
    if (settings.value.privacyMode) return '•••';
    const big = Math.max(...scale.value.ticks.map(Math.abs)) >= 10_000;
    if (!big || v === 0) return num(v, scale.value.step % 1 ? 2 : 0);
    return num(v / 1000, scale.value.step >= 1000 ? 0 : scale.value.step >= 100 ? 1 : 2) + ' tis.';
}

const x = (i: number) => (lastIndex.value > 0 ? PAD.left + (i / lastIndex.value) * (right.value - PAD.left) : right.value / 2);
const y = (v: number) => PAD.top + (1 - (v - scale.value.lo) / (scale.value.hi - scale.value.lo)) * (floor.value - PAD.top);

// Hladká krivka, ktorá medzi bodmi neprestrelí (monotónna kubika).
function smooth(values: number[]): string {
    const p = values.map((v, i) => [x(i), y(v)]);
    if (p.length < 2) return '';
    const d = p.slice(1).map((q, i) => (q[1] - p[i][1]) / (q[0] - p[i][0]));
    const m = p.map((_, i) => {
        if (i === 0) return d[0];
        if (i === p.length - 1) return d[i - 1];
        return d[i - 1] * d[i] <= 0 ? 0 : (2 * d[i - 1] * d[i]) / (d[i - 1] + d[i]);
    });
    return p.slice(1).reduce(
        (path, q, i) => {
            const [x0, y0] = p[i];
            const h = (q[0] - x0) / 3;
            return `${path} C${(x0 + h).toFixed(1)},${(y0 + m[i] * h).toFixed(1)} ${(q[0] - h).toFixed(1)},${(q[1] - m[i + 1] * h).toFixed(1)} ${q[0].toFixed(1)},${q[1].toFixed(1)}`;
        },
        `M${p[0][0].toFixed(1)},${p[0][1].toFixed(1)}`,
    );
}
const line = computed(() => smooth(props.points.map((p) => p.value)));
const extra = computed(() => props.lines.map((l) => ({ d: smooth(l.values), color: l.color ?? 'var(--g-silver)' })));
const bandPath = computed(() => {
    if (!props.band || props.band.hi.length < 2) return '';
    const back = props.band.lo.map((v, i) => `L${x(i).toFixed(1)},${y(v).toFixed(1)}`).reverse();
    return `${smooth(props.band.hi)} ${back.join(' ')} Z`;
});
const area = computed(() => (line.value ? `${line.value} L${x(lastIndex.value)},${floor.value} L${x(0)},${floor.value} Z` : ''));

const labels = computed(() => {
    const n = props.points.length;
    const step = Math.max(1, Math.ceil(n / Math.max(3, Math.floor((right.value - PAD.left) / 74))));
    // posledný bod má popis vždy, susedia mu nechajú miesto
    return props.points.flatMap((p, i) => (i === n - 1 || (i % step === 0 && x(i) < right.value - 72) ? [{ i, text: p.label }] : []));
});

// ── čo je zvýraznené ─────────────────────────────────────────────────────
const lit = computed<[number, number]>(() => {
    if (span.value) return span.value;
    return [0, hover.value ?? lastIndex.value];
});

// ── ovládanie ────────────────────────────────────────────────────────────
let anchor: number | null = null;
function indexAt(e: PointerEvent): number {
    const box = wrap.value!.getBoundingClientRect();
    const t = (e.clientX - box.left - PAD.left) / (right.value - PAD.left);
    return Math.max(0, Math.min(lastIndex.value, Math.round(t * lastIndex.value)));
}
function onDown(e: PointerEvent) {
    if (e.button !== 0) return;
    span.value = null;
    hover.value = indexAt(e);
    if (e.pointerType === 'mouse') {
        anchor = hover.value;
        (e.currentTarget as HTMLElement).setPointerCapture(e.pointerId);
    }
}
function onMove(e: PointerEvent) {
    const i = indexAt(e);
    if (anchor !== null && i !== anchor) span.value = [Math.min(anchor, i), Math.max(anchor, i)];
    else if (anchor !== null) span.value = null;
    hover.value = i;
}
function onUp() {
    anchor = null;
    if (span.value) hover.value = null;
}
function onLeave() {
    if (anchor === null) hover.value = null;
}
function onKey(e: KeyboardEvent) {
    const step = { ArrowLeft: -1, ArrowRight: 1, PageDown: -6, PageUp: 6 }[e.key];
    if (e.key === 'Escape') {
        hover.value = null;
        span.value = null;
        return;
    }
    if (step === undefined && e.key !== 'Home' && e.key !== 'End') return;
    e.preventDefault();
    const from = hover.value ?? lastIndex.value;
    const to = e.key === 'Home' ? 0 : e.key === 'End' ? lastIndex.value : Math.max(0, Math.min(lastIndex.value, from + (step ?? 0)));
    if (e.shiftKey) {
        // Shift + šípky vyberajú úsek ako ťahanie myšou
        const other = span.value ? (span.value[0] === from ? span.value[1] : span.value[0]) : from;
        span.value = other === to ? null : [Math.min(other, to), Math.max(other, to)];
    } else span.value = null;
    hover.value = to;
}

// po zmene rozsahu sa krivka nakreslí nanovo a výber už neplatí
const drawKey = ref(0);
watch(
    () => props.points,
    () => {
        hover.value = null;
        span.value = null;
        drawKey.value++;
    },
);

const tip = computed(() => {
    const i = hover.value;
    if (i === null || span.value) return null;
    const px = x(i);
    const high = y(props.points[i].value) < props.height / 2;
    return {
        text: props.describe(i),
        style: {
            ...(px > W.value / 2 ? { right: `${W.value - px + 14}px` } : { left: `${px + 14}px` }),
            ...(high ? { bottom: `${PAD.bottom + 8}px` } : { top: `${PAD.top}px` }),
        },
    };
});
</script>

<template>
    <div
        ref="wrap"
        class="chart"
        role="slider"
        tabindex="0"
        :aria-label="name"
        :style="{ '--c': color }"
        aria-valuemin="0"
        :aria-valuemax="lastIndex"
        :aria-valuenow="hover ?? lastIndex"
        :aria-valuetext="`${points[hover ?? lastIndex]?.label}: ${eurS(points[hover ?? lastIndex]?.value ?? 0)}`"
        @pointerdown="onDown"
        @pointermove="onMove"
        @pointerup="onUp"
        @pointercancel="onUp"
        @pointerleave="onLeave"
        @keydown="onKey"
        @blur="hover = null"
    >
        <svg :width="W" :height="height" aria-hidden="true">
            <defs>
                <linearGradient :id="uid" x1="0" y1="0" x2="0" y2="1">
                    <stop offset="0%" stop-color="var(--c)" stop-opacity="0.3" />
                    <stop offset="100%" stop-color="var(--c)" stop-opacity="0" />
                </linearGradient>
                <clipPath :id="`${uid}-lit`">
                    <rect
                        :x="lit[0] === 0 ? 0 : x(lit[0])"
                        y="0"
                        :width="Math.max(0, x(lit[1]) - (lit[0] === 0 ? 0 : x(lit[0]))) + (lit[1] === lastIndex ? 3 : 0)"
                        :height="height"
                    />
                </clipPath>
            </defs>

            <g v-for="t in scale.ticks" :key="t">
                <line x1="0" :x2="right" :y1="y(t)" :y2="y(t)" class="grid" />
                <text :x="W" :y="y(t) + 4" text-anchor="end" class="tick">{{ tickLabel(t) }}</text>
            </g>
            <text
                v-for="l in labels"
                :key="l.i"
                :x="x(l.i)"
                :y="height - 6"
                class="tick"
                :text-anchor="l.i === 0 ? 'start' : l.i === lastIndex ? 'end' : 'middle'"
            >
                {{ l.text }}
            </text>

            <g v-for="m in markers" :key="m.label">
                <line :x1="x(m.index)" :x2="x(m.index)" :y1="PAD.top" :y2="floor" class="marker" />
                <text
                    :x="x(m.index) + (x(m.index) > W / 2 ? -7 : 7)"
                    :y="floor - 8"
                    class="marker-text"
                    :text-anchor="x(m.index) > W / 2 ? 'end' : 'start'"
                >
                    {{ m.label }}
                </text>
            </g>

            <path v-if="bandPath" :d="bandPath" class="band" />
            <path v-for="(l, i) in extra" :key="`l${i}`" :d="l.d" class="extra" :style="{ stroke: l.color }" />

            <g :key="drawKey" class="draw">
                <path :d="line" class="line rest" />
                <g :clip-path="`url(#${uid}-lit)`">
                    <path v-if="!band" :d="area" :fill="`url(#${uid})`" />
                    <path :d="line" class="line" />
                </g>
            </g>

            <circle v-for="d in dots" :key="`d${d.index}`" :cx="x(d.index)" :cy="y(points[d.index]?.value ?? 0)" r="3" :fill="d.color" class="ring" />

            <template v-if="span">
                <line v-for="i in span" :key="i" :x1="x(i)" :x2="x(i)" :y1="PAD.top" :y2="floor" class="cross" />
                <circle v-for="i in span" :key="`c${i}`" :cx="x(i)" :cy="y(points[i].value)" r="5" class="dot" />
            </template>
            <template v-else>
                <line v-if="hover !== null" :x1="x(hover)" :x2="x(hover)" :y1="PAD.top" :y2="floor" class="cross" />
                <circle v-if="points.length" :cx="x(hover ?? lastIndex)" :cy="y(points[hover ?? lastIndex].value)" r="5" class="dot" />
            </template>
        </svg>
        <div v-if="tip" class="tip" :style="tip.style">{{ tip.text }}</div>
    </div>
</template>

<style scoped>
.chart {
    position: relative;
    width: 100%;
    cursor: crosshair;
    touch-action: pan-y;
    user-select: none;
    border-radius: 8px;
}
.chart:focus-visible {
    outline: 2px solid var(--g-accent);
    outline-offset: 6px;
}
svg {
    display: block;
    overflow: visible;
}
.grid {
    stroke: var(--g-line);
}
.tick {
    fill: var(--g-ink-3);
    font-size: 11.5px;
    font-weight: 500;
    font-variant-numeric: tabular-nums;
}
.line {
    fill: none;
    stroke: var(--c);
    stroke-width: 2;
    stroke-linejoin: round;
    stroke-linecap: round;
}
.rest {
    stroke: var(--g-ink-3);
    opacity: 0.4;
}
.extra {
    fill: none;
    stroke-width: 1.5;
    stroke-linejoin: round;
}
.band {
    fill: var(--c);
    opacity: 0.16;
}
.ring {
    stroke: var(--g-card);
    stroke-width: 1.5;
}
.cross {
    stroke: var(--g-ink);
    stroke-opacity: 0.45;
}
.dot {
    fill: var(--c);
    stroke: var(--g-card);
    stroke-width: 2;
}
.marker {
    stroke: var(--g-ink-3);
    stroke-dasharray: 3 4;
}
.marker-text {
    fill: var(--g-ink-2);
    font-size: 11.5px;
    font-weight: 500;
    paint-order: stroke;
    stroke: var(--g-card);
    stroke-width: 4px;
}
.tip {
    position: absolute;
    max-width: 230px;
    padding: 9px 12px;
    border-radius: 11px;
    background: var(--g-raise);
    border: 1px solid var(--g-line);
    color: var(--g-ink-2);
    font-size: 12px;
    font-weight: 500;
    line-height: 1.55;
    white-space: pre-line;
    pointer-events: none;
    box-shadow: 0 10px 26px rgba(10, 10, 18, 0.22);
}
.draw {
    animation: nw-draw 0.9s cubic-bezier(0.3, 0.7, 0.2, 1) both;
}
@keyframes nw-draw {
    from {
        clip-path: inset(-20px 100% -20px 0);
    }
    to {
        clip-path: inset(-20px -20px -20px 0);
    }
}
@media (prefers-reduced-motion: reduce) {
    .draw {
        animation: none;
    }
}
</style>
