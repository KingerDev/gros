<script setup lang="ts">
import ConfirmDelete from '@/components/gros/ConfirmDelete.vue';
import Modal from '@/components/gros/Modal.vue';
import RangeChips from '@/components/gros/RangeChips.vue';
import TimeChart from '@/components/gros/TimeChart.vue';
import { useGros } from '@/composables/useGros';
import { rangeChangeLabel } from '@/lib/gros';
import { router } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';

interface Lot {
    id: number;
    type: string;
    units: number;
    price: number;
    date: string;
    note: string | null;
}
interface Investment {
    id: number;
    ticker: string;
    name: string;
    kind: string;
    quote_symbol: string | null;
    quote_source: string;
    units: number;
    buy_price: number;
    current_price: number;
    last_price_at: string | null;
    color: string;
    value: number;
    cost: number;
    gain: number;
    realized: number;
    lots: Lot[];
}

const props = defineProps<{ investment: Investment }>();
const emit = defineEmits<{ close: []; buy: []; sell: []; edit: [] }>();

const { eur, num, fmtUnits, kindLabel, formatDate, inkOf, tintOf } = useGros();

function ago(iso: string | null): string {
    if (!iso) return 'nikdy';
    const s = Math.floor((Date.now() - new Date(iso).getTime()) / 1000);
    if (s < 90) return 'pred chvíľou';
    if (s < 3600) return `pred ${Math.floor(s / 60)} min`;
    if (s < 86400) return `pred ${Math.floor(s / 3600)} h`;
    return `pred ${Math.floor(s / 86400)} dňami`;
}

function delLot(l: Lot) {
    router.delete(`/investments/${props.investment.id}/lots/${l.id}`, { preserveScroll: true });
}

// vývoj pozície (lazy) — rovnaký rozsah ako graf portfólia, server si ho pamätá
interface HistPoint {
    ym?: string;
    date?: string;
    label: string;
    value: number;
    invested: number;
    bought: number;
}
const history = ref<{ series: HistPoint[]; range: number } | null>(null);
const historyLoading = ref(false);
async function loadHistory(range?: number) {
    historyLoading.value = !history.value;
    try {
        const q = range === undefined ? '' : `?range=${range}`;
        const r = await fetch(`/investments/${props.investment.id}/history${q}`, {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        });
        history.value = r.ok ? await r.json() : null;
    } catch {
        history.value = null;
    } finally {
        historyLoading.value = false;
    }
}
// po nákupe/predaji (Inertia reload) sa graf prepočíta
watch(
    () => [props.investment.id, props.investment.lots.length],
    () => props.investment.lots.length && loadHistory(history.value?.range),
    { immediate: true },
);
const histChange = computed(() => {
    const s = history.value?.series ?? [];
    return s.length >= 2 ? s[s.length - 1].value - s[0].value : null;
});
const histChangeLabel = computed(() => rangeChangeLabel(history.value?.range ?? 0) ?? 'od prvého nákupu');

const signed = (n: number) => (n >= 0 ? '+' : '−') + eur(Math.abs(n));
const tone = (n: number) => (n >= 0 ? 'g-good' : 'g-bad');

const allLots = ref(false);
const lots = computed(() => [...props.investment.lots].reverse().slice(0, allLots.value ? undefined : 6));

const series = computed(() => history.value?.series ?? []);
const points = computed(() => series.value.map((p) => ({ label: p.label, value: p.value })));
const investedLine = computed(() => [{ values: series.value.map((p) => p.invested) }]);
const dots = computed(() =>
    series.value.flatMap((p, i) =>
        Math.abs(p.bought) > 0.005 ? [{ index: i, color: p.bought > 0 ? 'var(--g-good-fill)' : 'var(--g-bad-fill)' }] : [],
    ),
);
function describe(i: number): string {
    const p = series.value[i];
    const move = Math.abs(p.bought) > 0.005 ? `\n${p.bought > 0 ? 'Nákup' : 'Predaj'} ${eur(Math.abs(p.bought))}` : '';
    return `${p.label}\nHodnota ${eur(p.value)}\nVklad ${eur(p.invested)}${move}`;
}
const pct = computed(() => (props.investment.cost > 0 ? (props.investment.gain / props.investment.cost) * 100 : 0));
</script>

<template>
    <Modal wide :title="investment.ticker" @close="emit('close')">
        <div class="head">
            <span class="g-avatar" :style="{ background: tintOf(investment.color), color: inkOf(investment.color) }">{{
                investment.ticker.slice(0, 4)
            }}</span>
            <div>
                <p class="name">{{ investment.name }}</p>
                <p class="g-note">
                    {{ kindLabel(investment.kind) }},
                    <template v-if="investment.quote_source !== 'manual'"
                        >cena z burzy ({{ investment.quote_symbol }}) {{ ago(investment.last_price_at) }}</template
                    >
                    <template v-else>cena zadaná ručne</template>
                </p>
            </div>
        </div>

        <p class="g-hero" style="margin-top: 14px">{{ eur(investment.value) }}</p>
        <p :class="tone(investment.gain)" style="font-weight: 600">
            {{ signed(investment.gain) }} ({{ investment.gain >= 0 ? '+' : '−' }}{{ num(Math.abs(pct), 1) }} %) oproti vkladu
        </p>
        <div class="g-stats" style="grid-template-columns: repeat(auto-fit, minmax(118px, 1fr)); margin-top: 16px">
            <div>
                <p>Vklad</p>
                <p class="v">{{ eur(investment.cost) }}</p>
            </div>
            <div>
                <p>Kusov</p>
                <p class="v">{{ fmtUnits(investment.units) }}</p>
            </div>
            <div>
                <p>Priemerný nákup</p>
                <p class="v">{{ eur(investment.buy_price) }}</p>
            </div>
            <div>
                <p>Cena teraz</p>
                <p class="v">{{ eur(investment.current_price) }}</p>
            </div>
            <div v-if="investment.realized !== 0">
                <p>Z predajov</p>
                <p class="v" :class="tone(investment.realized)">{{ signed(investment.realized) }}</p>
            </div>
        </div>

        <div class="actions">
            <button type="button" class="g-btn primary" @click="emit('buy')">Kúpiť</button>
            <button type="button" class="g-btn" @click="emit('sell')">Predať</button>
            <button type="button" class="g-btn" @click="emit('edit')">Upraviť</button>
        </div>

        <template v-if="investment.lots.length">
            <div class="range">
                <RangeChips v-if="history" :active="history.range" @select="loadHistory" />
                <span v-if="histChange !== null" class="g-note" :class="tone(histChange)">{{ signed(histChange) }} {{ histChangeLabel }}</span>
            </div>
            <p v-if="historyLoading" class="g-note wait">Počítam vývoj…</p>
            <TimeChart
                v-else-if="points.length > 1"
                :points="points"
                :lines="investedLine"
                :dots="dots"
                :height="210"
                name="Vývoj hodnoty pozície"
                :describe="describe"
            />
            <p v-if="points.length > 1" class="g-note" style="margin-top: 6px">Svetlá čiara je vklad, bodky sú nákupy a predaje.</p>
            <p v-if="investment.quote_source === 'manual' && investment.kind !== 'crypto'" class="g-note" style="margin-top: 6px">
                Ručne zadaná cena nemá históriu, graf počíta nákupy v dnešnej cene.
            </p>
        </template>

        <h3 class="g-h2" style="margin-top: 24px">Nákupy a predaje</h3>
        <p v-if="!investment.lots.length" class="g-note" style="margin-top: 8px">Zatiaľ žiadne. Prvý pridáš tlačidlom Kúpiť.</p>
        <div class="lots">
            <div v-for="l in lots" :key="l.id" class="g-row">
                <span class="grow">
                    <span class="name">{{ l.type === 'buy' ? 'Nákup' : 'Predaj' }} {{ fmtUnits(l.units) }} ks</span>
                    <span class="sub"
                        >{{ formatDate(l.date) }}, {{ eur(l.price) }} za kus<template v-if="l.note">, {{ l.note }}</template></span
                    >
                </span>
                <span class="sum" :class="{ 'g-good': l.type !== 'buy' }">{{ l.type === 'buy' ? '' : '+' }}{{ eur(l.units * l.price) }}</span>
                <ConfirmDelete :label="l.type === 'buy' ? 'Zmazať nákup' : 'Zmazať predaj'" @confirm="delLot(l)" />
            </div>
        </div>
        <button v-if="investment.lots.length > lots.length" type="button" class="g-note g-textlink" style="margin-top: 8px" @click="allLots = true">
            Zobraziť všetky ({{ investment.lots.length }})
        </button>
    </Modal>
</template>

<style scoped>
.head {
    display: flex;
    align-items: center;
    gap: 12px;
}
.head .g-avatar {
    font-size: 11.5px;
    font-weight: 700;
}
.name {
    font-weight: 600;
}
.v {
    font-size: 16px;
    font-weight: 600;
    font-variant-numeric: tabular-nums;
}
.actions {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 8px;
    margin-top: 20px;
}
.actions .g-btn {
    justify-content: center;
}
.range {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    margin: 24px 0 8px;
}
.range .g-good {
    color: var(--g-good);
}
.range .g-bad {
    color: var(--g-bad);
}
.wait {
    display: grid;
    height: 210px;
    place-items: center;
}
.lots {
    margin: 6px -10px 0;
}
.lots .grow > span {
    display: block;
}
</style>
