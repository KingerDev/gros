<script setup lang="ts">
// Mesiac po týždňoch s platbami v ich dňoch. Zvýrazňuje sa spolu so zoznamom cez `active`.
import { useGros } from '@/composables/useGros';
import { addDays, parseDay, today } from '@/lib/days';
import { computed } from 'vue';

interface Payment {
    id: number;
    name: string;
    amount: number;
    date: string;
    color: string;
}
const props = defineProps<{ month: string; items: Payment[] }>();
const active = defineModel<number | null>('active', { default: null });
const { eur, inkOf, tintOf } = useGros();

const now = today();
const cells = computed(() => {
    const first = props.month + '-01';
    const lead = (parseDay(first).getDay() + 6) % 7; // pondelok = 0
    const start = addDays(first, -lead);
    const out: { date: string; day: number; inside: boolean; list: Payment[] }[] = [];
    for (let i = 0; i < 42; i++) {
        const date = addDays(start, i);
        if (i % 7 === 0 && i > 0 && date.slice(0, 7) > props.month) break;
        const inside = date.slice(0, 7) === props.month;
        out.push({ date, day: Number(date.slice(8)), inside, list: inside ? props.items.filter((p) => p.date === date) : [] });
    }
    return out;
});
</script>

<template>
    <div class="cal">
        <span v-for="d in ['po', 'ut', 'st', 'št', 'pi', 'so', 'ne']" :key="d" class="dow">{{ d }}</span>
        <div v-for="c in cells" :key="c.date" class="cell" :class="{ out: !c.inside, now: c.date === now, past: c.date < now }">
            <span class="n">{{ c.day }}</span>
            <span
                v-for="p in c.list"
                :key="p.id"
                class="pay"
                :class="{ dim: active !== null && active !== p.id }"
                :style="{ background: tintOf(p.color), color: inkOf(p.color) }"
                :title="`${p.name}: ${eur(p.amount)}`"
                @mouseenter="active = p.id"
                @mouseleave="active = null"
                ><b>{{ p.name[0] }}</b
                ><span>{{ p.name }}</span></span
            >
        </div>
    </div>
</template>

<style scoped>
.cal {
    display: grid;
    grid-template-columns: repeat(7, minmax(0, 1fr));
    gap: 4px;
    container-type: inline-size;
}
.dow {
    padding-bottom: 2px;
    text-align: center;
    font-size: 11.5px;
    color: var(--g-ink-3);
}
.cell {
    display: flex;
    flex-direction: column;
    gap: 3px;
    min-height: 58px;
    padding: 5px;
    border-radius: 10px;
    background: var(--g-raise);
}
.cell.out {
    background: none;
}
.cell.out .n {
    opacity: 0.4;
}
.n {
    font-size: 11.5px;
    color: var(--g-ink-3);
    font-variant-numeric: tabular-nums;
}
.now {
    box-shadow: inset 0 0 0 1.5px var(--g-accent);
}
.now .n {
    color: var(--g-ink);
    font-weight: 600;
}
.pay {
    overflow: hidden;
    padding: 3px 5px;
    border-radius: 6px;
    font-size: 11px;
    font-weight: 600;
    line-height: 1.25;
    text-overflow: ellipsis;
    white-space: nowrap;
    transition: opacity 0.15s;
}
.pay b {
    display: none;
    font-weight: 600;
}
.dim {
    opacity: 0.35;
}
@container (max-width: 460px) {
    .pay {
        text-align: center;
    }
    .pay b {
        display: inline;
    }
    .pay span {
        display: none;
    }
}
</style>
