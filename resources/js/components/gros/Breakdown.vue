<script setup lang="ts">
// Rozklad sumy: pruh so všetkými časťami a pod ním riadky, ktoré sa dajú rozbaliť.
// Pruh a riadky sú previazané, prejdením jedného sa zvýrazní druhé.
import { useGros } from '@/composables/useGros';
import { ChevronDown } from 'lucide-vue-next';
import { computed, ref } from 'vue';

type Key = string | number;
interface Row {
    id: Key;
    label: string;
    amount: number;
    color?: string;
    /** Zmena oproti minulému obdobiu v %; pri útrate je rast zlý. */
    delta?: number | null;
    isNew?: boolean;
    children?: Row[];
}

const props = withDefaults(defineProps<{ rows: Row[]; picked?: Key | null; expandOnPick?: boolean; limit?: number }>(), {
    picked: null,
    expandOnPick: false,
    limit: 8,
});
const emit = defineEmits<{ pick: [row: Row, parent: Row | null] }>();

const { eur, num } = useGros();

const total = computed(() => props.rows.reduce((s, r) => s + Math.max(0, r.amount), 0) || 1);
const max = computed(() => Math.max(1, ...props.rows.map((r) => r.amount)));
const active = ref<Key | null>(null);
const open = ref<Key[]>([]);
const all = ref(false);
const visible = computed(() => (all.value ? props.rows : props.rows.slice(0, props.limit)));

function toggle(id: Key) {
    open.value = open.value.includes(id) ? open.value.filter((x) => x !== id) : [...open.value, id];
}
function pick(row: Row) {
    if (props.expandOnPick) open.value = open.value.includes(row.id) && props.picked === row.id ? [] : [row.id];
    emit('pick', row, null);
}
const change = (d: number) => (d >= 0 ? '+' : '−') + num(Math.abs(d), Math.abs(d) >= 10 ? 0 : 1) + ' %';
</script>

<template>
    <div @mouseleave="active = null">
        <div class="split" aria-hidden="true">
            <span
                v-for="r in rows.filter((x) => x.amount > 0)"
                :key="r.id"
                :class="{ dim: active !== null && active !== r.id }"
                :style="{ flexGrow: r.amount / total, background: r.color }"
                @mouseenter="active = r.id"
            ></span>
        </div>
        <div v-for="r in visible" :key="r.id" :class="{ dim: active !== null && active !== r.id }" class="part" @mouseenter="active = r.id">
            <div class="row" :class="{ on: picked === r.id }">
                <button type="button" class="main" @click="pick(r)">
                    <i :style="{ background: r.color }"></i>
                    <span class="name">{{ r.label }}</span>
                    <span v-if="r.isNew" class="delta">nové</span>
                    <span v-else-if="r.delta != null" class="delta" :class="r.delta > 0 ? 'g-bad' : 'g-good'">{{ change(r.delta) }}</span>
                    <b>{{ eur(r.amount) }}</b>
                    <span class="share">{{ num((r.amount / total) * 100) }} %</span>
                </button>
                <button
                    v-if="r.children?.length"
                    type="button"
                    class="more"
                    :aria-expanded="open.includes(r.id)"
                    :aria-label="`Rozbaliť ${r.label}`"
                    @click="toggle(r.id)"
                >
                    <ChevronDown :size="16" :stroke-width="2.2" />
                </button>
                <span v-else class="more"></span>
            </div>
            <span class="bar"><i :style="{ width: (Math.max(0, r.amount) / max) * 100 + '%', background: r.color }"></i></span>
            <div v-if="open.includes(r.id) && r.children?.length" class="children">
                <button v-for="c in r.children" :key="c.id" type="button" class="main" :class="{ on: picked === c.id }" @click="emit('pick', c, r)">
                    <span class="name">{{ c.label }}</span>
                    <span v-if="c.delta != null" class="delta" :class="c.delta > 0 ? 'g-bad' : 'g-good'">{{ change(c.delta) }}</span>
                    <b>{{ eur(c.amount) }}</b>
                </button>
            </div>
        </div>
        <button v-if="rows.length > limit && !all" type="button" class="g-note g-textlink rest" @click="all = true">
            Zobraziť aj zvyšných {{ rows.length - limit }}
        </button>
    </div>
</template>

<style scoped>
.split {
    display: flex;
    gap: 3px;
    height: 12px;
    margin: 18px 0 12px;
}
.split span {
    flex-basis: 0;
    min-width: 3px;
    border-radius: 3px;
}
.split span,
.part {
    transition: opacity 0.15s;
}
.dim {
    opacity: 0.4;
}
.row {
    display: flex;
    align-items: center;
}
.main {
    display: flex;
    min-width: 0;
    min-height: 38px;
    flex: 1;
    align-items: center;
    gap: 10px;
    text-align: left;
}
.main i {
    width: 9px;
    height: 9px;
    flex-shrink: 0;
    border-radius: 3px;
}
.name {
    overflow: hidden;
    flex: 1;
    font-weight: 500;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.on .name {
    color: var(--g-accent);
}
.main:hover .name {
    text-decoration: underline;
    text-decoration-color: var(--g-line-2);
    text-underline-offset: 4px;
}
b {
    font-weight: 600;
    font-variant-numeric: tabular-nums;
}
.delta {
    font-size: 12px;
    color: var(--g-ink-3);
}
.delta.g-bad {
    color: var(--g-bad);
}
.delta.g-good {
    color: var(--g-good);
}
.share {
    width: 40px;
    font-size: 12.5px;
    color: var(--g-ink-3);
    text-align: right;
}
.more {
    display: grid;
    width: 28px;
    height: 34px;
    flex-shrink: 0;
    margin-right: -8px;
    place-items: center;
    color: var(--g-ink-3);
}
.more svg {
    transition: transform 0.18s;
}
.more[aria-expanded='true'] svg {
    transform: rotate(180deg);
}
.bar {
    display: block;
    height: 4px;
    margin: 0 20px 7px 19px;
    border-radius: 2px;
    background: var(--g-track);
}
.bar i {
    display: block;
    height: 100%;
    border-radius: 2px;
}
.children {
    margin: 0 20px 10px 19px;
}
.children .main {
    width: 100%;
    min-height: 34px;
    font-size: 13.5px;
}
.children .name {
    font-weight: 400;
    color: var(--g-ink-2);
}
.rest {
    margin-top: 10px;
}
</style>
