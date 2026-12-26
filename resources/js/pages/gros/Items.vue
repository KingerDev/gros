<script setup lang="ts">
import Breakdown from '@/components/gros/Breakdown.vue';
import ItemDetailModal from '@/components/gros/ItemDetailModal.vue';
import MonthlyBars from '@/components/gros/MonthlyBars.vue';
import PeriodSelector from '@/components/gros/PeriodSelector.vue';
import RankList from '@/components/gros/RankList.vue';
import { useGros } from '@/composables/useGros';
import GrosLayout from '@/layouts/GrosLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

interface Item {
    name: string;
    category: string;
    spent: number;
    purchases: number;
    quantity: number;
    unit: string | null;
    averagePrice: number | null;
    discount: number;
}
interface CategoryRow {
    key: string;
    label: string;
    spent: number;
    /** Minuté v porovnávanom období; null, keď sa nie je s čím porovnať. */
    previous: number | null;
}
interface Group {
    label: string;
    color: string;
    spent: number;
    previous: number | null;
    categories: CategoryRow[];
}
interface PriceChange {
    name: string;
    unit: string | null;
    /** Obchod, v ktorom sa cena porovnáva (ten, kde položku kupujem najčastejšie). */
    merchant: string;
    /** V koľkých ďalších obchodoch sa dala porovnať — do percenta sú zarátané tiež. */
    otherMerchants: number;
    firstPrice: number;
    firstDate: string;
    lastPrice: number;
    lastDate: string;
    changePct: number;
}

const props = defineProps<{
    period: { key: string; ref: string | null; from: string | null; to: string | null; label: string };
    dataRange: { min: string | null; max: string | null };
    itemCategories: Record<string, string>;
    items: Item[];
    groups: Group[];
    previousLabel: string | null;
    totals: { receipts: number; spent: number; deposits: number; discounts: number; promoSharePct: number };
    coverage: { transactions: number; withReceipt: number; amount: number; amountWithReceipt: number };
    merchants: { merchant: string; spent: number; receipts: number }[];
    monthly: { month: string; label: string; spent: number; current: boolean }[];
    prices: { basketChangePct: number | null; compared: number; items: PriceChange[] };
    fresh: { name: string; category: string; date: string; spent: number }[];
    stopped: { name: string; category: string; lastDate: string; daysSince: number; purchases: number; intervalDays: number }[];
}>();

const { eur, num, formatDate } = useGros();

const catLabel = (key: string) => props.itemCategories[key] ?? key;
const pct = (n: number) => num(Math.abs(n), Math.abs(n) >= 10 ? 0 : 1) + ' %';

// ── Rozklik: skupina → kategória → položky ──────────────────────────────
const openGroup = ref<string | null>(null);
const category = ref<string | null>(null);

const activeGroup = computed(() => props.groups.find((g) => g.label === openGroup.value) ?? null);

/** Klik na skupinu alebo jej kategóriu zúži zoznam položiek, druhý klik ho vráti. */
function pickRow(row: { id: string | number }, parent: { id: string | number } | null) {
    if (!parent) {
        const same = openGroup.value === row.id && !category.value;
        openGroup.value = same ? null : String(row.id);
        category.value = null;
    } else {
        openGroup.value = String(parent.id);
        category.value = category.value === row.id ? null : String(row.id);
    }
}
function clearFilter() {
    openGroup.value = null;
    category.value = null;
}

function deltaPct(now: number, before: number | null): number | null {
    return before === null || before <= 0 ? null : ((now - before) / before) * 100;
}
const groupRows = computed(() =>
    props.groups.map((g) => ({
        id: g.label,
        label: g.label,
        color: g.color,
        amount: g.spent,
        delta: deltaPct(g.spent, g.previous),
        isNew: g.previous !== null && g.previous <= 0 && g.spent > 0,
        children: g.categories.map((c) => ({ id: c.key, label: c.label, amount: c.spent, delta: deltaPct(c.spent, c.previous) })),
    })),
);

// ── Zoznam položiek ─────────────────────────────────────────────────────
const sort = ref<'spent' | 'purchases'>('spent');
const query = ref('');

/** Bez diakritiky a malými — „rozok" nájde „Rožok". */
function normalize(s: string): string {
    return s
        .normalize('NFD')
        .replace(/\p{Diacritic}/gu, '')
        .toLowerCase();
}

const filtered = computed(() => {
    const keys = category.value ? new Set([category.value]) : activeGroup.value ? new Set(activeGroup.value.categories.map((c) => c.key)) : null;
    const q = normalize(query.value.trim());

    return props.items
        .filter((i) => (!keys || keys.has(i.category)) && (!q || normalize(`${i.name} ${catLabel(i.category)}`).includes(q)))
        .slice()
        .sort((a, b) => b[sort.value] - a[sort.value] || b.spent - a.spent);
});
const limit = ref(9);
const allPrices = ref(false);
const shown = computed(() => filtered.value.slice(0, limit.value));
const filterLabel = computed(() => (category.value ? catLabel(category.value) : openGroup.value));

function qty(i: Item): string {
    return `${num(i.quantity, Number.isInteger(i.quantity) ? 0 : 2)} ${i.unit ?? 'ks'}`;
}

// ── Pokrytie, mesiace, obchody ──────────────────────────────────────────
const coveragePct = computed(() => (props.coverage.amount > 0 ? (props.coverage.amountWithReceipt / props.coverage.amount) * 100 : 0));

const hasHistory = computed(() => props.monthly.some((m) => m.spent > 0));
const bars = computed(() => {
    const first = props.monthly.findIndex((m) => m.spent > 0);
    return first < 0 ? [] : props.monthly.slice(first);
});
const monthBars = computed(() =>
    bars.value.map((m) => ({ label: m.label, bars: [{ value: m.spent, color: 'var(--g-accent)', title: eur(m.spent) }] })),
);
const activeMonth = computed(() => {
    const i = props.period.key === 'month' ? bars.value.findIndex((m) => m.month === props.period.ref) : -1;
    return i < 0 ? null : i;
});
const openMonth = (i: number) =>
    router.get('/items', { period: 'month', ref: bars.value[i].month }, { preserveScroll: true, preserveState: true, replace: true });
const shops = computed(() => props.merchants.map((m) => ({ label: m.merchant, note: `${m.receipts}×`, amount: m.spent })));
const plural = (n: number, one: string, few: string, many: string) => `${n} ${n === 1 ? one : n >= 2 && n <= 4 ? few : many}`;

const detail = ref<string | null>(null);
</script>

<template>
    <Head title="Položky" />
    <GrosLayout title="Položky" subtitle="Čo je na bločkoch a faktúrach pri výdavkoch">
        <div class="g-page gros-rise">
            <div class="period"><PeriodSelector :period="period" :data-range="dataRange" path="/items" /></div>

            <div class="g-grid">
                <section v-if="!totals.receipts" class="g-card g-empty">
                    <strong>V tomto období nie je žiadny doklad</strong>
                    <p>Pri pridávaní výdavku nahraj bloček alebo faktúru, PDF (napríklad z appky eBločky) alebo fotku. Položky sa vyčítajú samy.</p>
                    <Link href="/transactions" class="g-btn primary">Prejsť na transakcie</Link>
                </section>

                <section v-if="totals.receipts || hasHistory" class="g-card" :class="{ c8: totals.receipts }">
                    <template v-if="totals.receipts">
                        <p class="g-lead">Položky na dokladoch{{ period.key === 'all' ? '' : `, ${period.label}` }}</p>
                        <p class="g-hero">{{ eur(totals.spent) }}</p>
                        <p class="g-note">
                            {{ plural(totals.receipts, 'doklad', 'doklady', 'dokladov')
                            }}<template v-if="totals.deposits > 0">, zálohy {{ eur(totals.deposits) }}</template>
                        </p>
                    </template>
                    <h2 v-else class="g-h2">Doklady po mesiacoch</h2>
                    <MonthlyBars
                        v-if="hasHistory"
                        style="margin-top: 48px"
                        :items="monthBars"
                        :height="150"
                        :bar-max="34"
                        :active="activeMonth"
                        pickable
                        @pick="openMonth"
                    />
                </section>

                <section v-if="totals.receipts" class="g-card c4 side">
                    <div v-if="prices.basketChangePct !== null">
                        <p class="g-lead">
                            Tvoj košík {{ prices.basketChangePct > 0 ? 'zdražel' : prices.basketChangePct < 0 ? 'zlacnel' : 'drží ceny' }}
                        </p>
                        <p class="g-figure" :class="prices.basketChangePct > 0 ? 'g-bad' : 'g-good'">
                            {{ prices.basketChangePct > 0 ? '+' : prices.basketChangePct < 0 ? '−' : '' }}{{ pct(prices.basketChangePct) }}
                        </p>
                        <p class="g-note">{{ plural(prices.compared, 'položka', 'položky', 'položiek') }}, vždy v tom istom obchode</p>
                    </div>
                    <div>
                        <p class="g-lead">Ušetrené na zľavách</p>
                        <p class="g-figure">{{ eur(totals.discounts) }}</p>
                        <p class="g-note">{{ pct(totals.promoSharePct) }} nákupu bolo v akcii</p>
                    </div>
                    <div>
                        <p class="g-lead">Výdavky s dokladom</p>
                        <p class="g-figure">{{ pct(coveragePct) }}</p>
                        <span class="track"><i :style="{ width: Math.min(100, coveragePct) + '%' }"></i></span>
                        <p class="g-note">{{ coverage.withReceipt }} z {{ coverage.transactions }} nákupov</p>
                    </div>
                </section>

                <template v-if="totals.receipts">
                    <div class="c5 stack">
                        <section class="g-card">
                            <h2 class="g-h2">Kam to ide</h2>
                            <p v-if="previousLabel" class="g-note" style="margin-top: 3px">zmena oproti: {{ previousLabel }}</p>
                            <Breakdown :rows="groupRows" :picked="category ?? openGroup" expand-on-pick @pick="pickRow" />
                        </section>
                        <section v-if="shops.length" class="g-card">
                            <h2 class="g-h2">Kde nakupuješ</h2>
                            <RankList :rows="shops" />
                        </section>
                        <section v-if="fresh.length" class="g-card">
                            <h2 class="g-h2">Nové v košíku</h2>
                            <div class="rows">
                                <button v-for="f in fresh" :key="f.name" type="button" class="g-row click" @click="detail = f.name">
                                    <span class="grow">
                                        <span class="name">{{ f.name }}</span>
                                        <span class="sub">{{ catLabel(f.category) }}, prvýkrát {{ formatDate(f.date) }}</span>
                                    </span>
                                    <span class="sum">{{ eur(f.spent) }}</span>
                                </button>
                            </div>
                        </section>
                        <section v-if="stopped.length" class="g-card">
                            <h2 class="g-h2">Už dlho nekúpené</h2>
                            <div class="rows">
                                <button v-for="s in stopped" :key="s.name" type="button" class="g-row click" @click="detail = s.name">
                                    <span class="grow">
                                        <span class="name">{{ s.name }}</span>
                                        <span class="sub"
                                            >bývalo každých {{ num(s.intervalDays, 0) }} dní, naposledy {{ formatDate(s.lastDate) }}</span
                                        >
                                    </span>
                                    <span class="sum">{{ s.daysSince }} dní</span>
                                </button>
                            </div>
                        </section>
                    </div>

                    <section class="g-card c7">
                        <div class="g-head">
                            <h2>{{ filterLabel ?? 'Čo kupuješ najviac' }}</h2>
                            <button v-if="filterLabel" type="button" class="g-textlink" @click="clearFilter">Všetky položky</button>
                        </div>
                        <div class="tools">
                            <input v-model="query" type="search" placeholder="Hľadať položku" aria-label="Hľadať položku" class="gros-input" />
                            <div class="g-chips">
                                <button type="button" class="g-chip" :class="{ on: sort === 'spent' }" @click="sort = 'spent'">Podľa sumy</button>
                                <button type="button" class="g-chip" :class="{ on: sort === 'purchases' }" @click="sort = 'purchases'">
                                    Podľa počtu
                                </button>
                            </div>
                        </div>
                        <div class="rows">
                            <button v-for="i in shown" :key="i.name + i.category" type="button" class="g-row click" @click="detail = i.name">
                                <span class="grow">
                                    <span class="name">{{ i.name }}</span>
                                    <span class="sub"
                                        >{{ catLabel(i.category) }}, {{ i.purchases }}×, {{ qty(i)
                                        }}<template v-if="i.averagePrice !== null"> po {{ eur(i.averagePrice) }}</template></span
                                    >
                                </span>
                                <span class="money">
                                    <span class="sum">{{ eur(i.spent) }}</span>
                                    <span v-if="i.discount > 0" class="sub g-good">zľava {{ eur(i.discount) }}</span>
                                </span>
                            </button>
                        </div>
                        <p v-if="!shown.length" class="g-note">Nič také na dokladoch nie je.</p>
                        <button v-if="filtered.length > shown.length" type="button" class="g-note g-textlink" @click="limit += 40">
                            Zobraziť ďalšie ({{ filtered.length - shown.length }})
                        </button>
                    </section>
                </template>

                <section v-if="prices.items.length" class="g-card">
                    <h2 class="g-h2">Čo zdraželo a zlacnelo</h2>
                    <p class="g-note" style="margin-top: 3px">prvý a posledný nákup v tom istom obchode, za celú históriu</p>
                    <div class="rows two">
                        <button
                            v-for="p in prices.items.slice(0, allPrices ? undefined : 6)"
                            :key="p.name"
                            type="button"
                            class="g-row click"
                            @click="detail = p.name"
                        >
                            <span class="grow">
                                <span class="name">{{ p.name }}</span>
                                <span class="sub"
                                    >{{ p.merchant }}, {{ formatDate(p.firstDate) }} až {{ formatDate(p.lastDate)
                                    }}<template v-if="p.otherMerchants > 0">
                                        a {{ plural(p.otherMerchants, 'ďalší obchod', 'ďalšie obchody', 'ďalších obchodov') }}</template
                                    ></span
                                >
                            </span>
                            <span class="money">
                                <span class="sum">{{ eur(p.firstPrice) }} → {{ eur(p.lastPrice) }}</span>
                                <span class="sub" :class="p.changePct > 0 ? 'g-bad' : 'g-good'"
                                    >{{ p.changePct > 0 ? '+' : '−' }}{{ pct(p.changePct) }}</span
                                >
                            </span>
                        </button>
                    </div>
                    <button v-if="prices.items.length > 6 && !allPrices" type="button" class="g-note g-textlink" @click="allPrices = true">
                        Zobraziť ďalšie ({{ prices.items.length - 6 }})
                    </button>
                </section>
            </div>
        </div>

        <ItemDetailModal v-if="detail" :key="detail" :name="detail" @close="detail = null" />
    </GrosLayout>
</template>

<style scoped>
.period {
    margin-bottom: 14px;
}
.stack {
    display: flex;
    flex-direction: column;
    gap: 14px;
}
.stack > :last-child {
    flex: 1;
}
.two {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(min(100%, 380px), 1fr));
    column-gap: 26px;
}
.side {
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    gap: 18px;
}
.track {
    display: block;
    height: 6px;
    margin: 6px 0;
    border-radius: 3px;
    background: var(--g-track);
}
.track i {
    display: block;
    height: 100%;
    border-radius: 3px;
    background: var(--g-accent);
}
.tools {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
    margin: 14px 0 6px;
}
.tools input {
    min-width: 160px;
    flex: 1;
}
.rows {
    margin: 6px -10px 4px;
}
.g-row {
    width: 100%;
    text-align: left;
}
.g-row .name,
.g-row .sub,
.g-row .sum {
    display: block;
}
.money {
    flex-shrink: 0;
    text-align: right;
}
</style>
