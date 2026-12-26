<script setup lang="ts">
// Stĺpcový graf po dňoch či mesiacoch. Prejdením sa ukážu čísla stĺpca, s `pickable`
// sa dá stĺpec aj zvoliť. Popisky sa nekrútia — ukáže sa ich toľko, koľko sa zmestí.
import { useElementSize } from '@vueuse/core';
import { computed, ref } from 'vue';

interface Bar {
    value: number;
    color: string;
    /** „Výdavky 1 690,00 €" — riadok v bubline. */
    title?: string;
    /** Spodná časť stĺpca inou farbou (napr. „z toho udalosti"). */
    part?: { value: number; color: string };
}
interface Item {
    label: string;
    /** Celý názov do bubliny (inak `label`). */
    name?: string;
    bars: Bar[];
    /** Bodka pod stĺpcom, napr. deň s príjmom. */
    mark?: string | null;
}

const props = withDefaults(
    defineProps<{ items: Item[]; height?: number; barMax?: number; pickable?: boolean; active?: number | null; tooltip?: boolean }>(),
    { height: 180, barMax: 20, pickable: false, active: null, tooltip: true },
);
const emit = defineEmits<{ pick: [index: number] }>();
const hover = defineModel<number | null>('hover', { default: null });

const wrap = ref<HTMLElement | null>(null);
const { width } = useElementSize(wrap);

const max = computed(() => Math.max(1, ...props.items.flatMap((i) => i.bars.map((b) => b.value))));
const step = computed(() => {
    const longest = Math.max(1, ...props.items.map((i) => i.label.length)) * 6.6 + 12;
    return Math.max(1, Math.ceil((longest * props.items.length) / Math.max(1, width.value)));
});
/** Popisky sa počítajú od konca, aby posledný (dnešný) mesiac mal vždy meno. */
const labelled = (i: number) => (props.items.length - 1 - i) % step.value === 0;

const current = computed(() => (hover.value === null ? null : (props.items[hover.value] ?? null)));
const tipStyle = computed(() => {
    const at = ((hover.value ?? 0) + 0.5) / props.items.length;
    return { left: at * 100 + '%', transform: `translateX(${at < 0.2 ? '-14px' : at > 0.8 ? 'calc(-100% + 14px)' : '-50%'})` };
});
</script>

<template>
    <div ref="wrap" class="chart" :style="{ height: height + 'px' }" @mouseleave="hover = null">
        <component
            :is="pickable ? 'button' : 'div'"
            v-for="(item, i) in items"
            :key="i"
            :type="pickable ? 'button' : undefined"
            class="col"
            :class="{ dim: hover !== null && hover !== i, off: hover === null && active !== null && active !== i, on: active === i }"
            :aria-label="[item.name ?? item.label, ...item.bars.map((b) => b.title)].filter(Boolean).join(', ')"
            @mouseenter="hover = i"
            @focus="hover = i"
            @blur="hover = null"
            @click="pickable && emit('pick', i)"
        >
            <span class="plot">
                <i
                    v-for="(bar, j) in item.bars"
                    :key="j"
                    :style="{
                        maxWidth: barMax + 'px',
                        height: bar.value > 0 ? `max(2px, ${(bar.value / max) * 100}%)` : '0',
                        background: bar.color,
                    }"
                >
                    <em
                        v-if="bar.part && bar.part.value > 0 && bar.value > 0"
                        :style="{ height: Math.min(100, (bar.part.value / bar.value) * 100) + '%', background: bar.part.color }"
                    ></em>
                </i>
            </span>
            <span class="mark" :style="{ background: item.mark ?? 'transparent' }"></span>
            <span class="label">{{ labelled(i) ? item.label : '' }}</span>
        </component>

        <div v-if="tooltip && current" class="tip" :style="tipStyle">
            <b>{{ current.name ?? current.label }}</b>
            <span v-for="(bar, j) in current.bars.filter((b) => b.title)" :key="j"><i :style="{ background: bar.color }"></i>{{ bar.title }}</span>
        </div>
    </div>
</template>

<style scoped>
.chart {
    position: relative;
    display: flex;
}
.col {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    align-items: stretch;
    transition: opacity 0.12s;
}
.col.dim {
    opacity: 0.42;
}
.col.off .plot {
    opacity: 0.6;
}
.plot {
    flex: 1;
    display: flex;
    align-items: flex-end;
    justify-content: center;
    gap: 2px;
    padding: 0 8%;
    border-bottom: 1px solid var(--g-line);
}
.plot i {
    position: relative;
    flex: 1;
    overflow: hidden;
    border-radius: 4px 4px 0 0;
    transition: height 0.45s cubic-bezier(0.3, 0.7, 0.2, 1);
}
.plot em {
    position: absolute;
    inset: auto 0 0;
}
.mark {
    width: 5px;
    height: 5px;
    margin: 5px auto 0;
    border-radius: 50%;
}
.label {
    position: relative;
    left: 50%;
    width: max-content;
    height: 17px;
    margin-top: 2px;
    transform: translateX(-50%);
    font-size: 11.5px;
    font-weight: 500;
    line-height: 17px;
    color: var(--g-ink-3);
    white-space: nowrap;
}
.col.on .label {
    color: var(--g-ink);
    font-weight: 600;
}
.tip {
    position: absolute;
    bottom: calc(100% + 6px);
    z-index: 5;
    display: grid;
    gap: 3px;
    padding: 9px 12px;
    border-radius: 11px;
    background: var(--g-pop);
    color: #fff;
    font-size: 12px;
    font-weight: 500;
    white-space: nowrap;
    pointer-events: none;
    box-shadow: 0 8px 20px rgba(20, 18, 30, 0.25);
}
.tip b {
    font-weight: 600;
}
.tip span {
    display: flex;
    align-items: center;
    gap: 7px;
}
.tip i {
    width: 7px;
    height: 7px;
    border-radius: 2px;
}
@media (prefers-reduced-motion: reduce) {
    .plot i {
        transition: none;
    }
}
</style>
