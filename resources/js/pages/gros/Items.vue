<script setup lang="ts">
import Card from '@/components/gros/Card.vue';
import DeltaBadge from '@/components/gros/DeltaBadge.vue';
import DonutChart from '@/components/gros/DonutChart.vue';
import ItemDetailModal from '@/components/gros/ItemDetailModal.vue';
import MonthlyBars from '@/components/gros/MonthlyBars.vue';
import PeriodSelector from '@/components/gros/PeriodSelector.vue';
import { useGros } from '@/composables/useGros';
import GrosLayout from '@/layouts/GrosLayout.vue';
import { Head, Link } from '@inertiajs/vue3';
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

const { eur, num, primary, hexToRgba, formatDate } = useGros();

const catLabel = (key: string) => props.itemCategories[key] ?? key;
const pct = (n: number) => num(Math.abs(n), Math.abs(n) >= 10 ? 0 : 1) + ' %';

// ── Rozklik: skupina → kategória → položky ──────────────────────────────
const openGroup = ref<string | null>(null);
const category = ref<string | null>(null);

const groupMax = computed(() => Math.max(1, ...props.groups.map((g) => Math.max(g.spent, g.previous ?? 0))));
const activeGroup = computed(() => props.groups.find((g) => g.label === openGroup.value) ?? null);

function toggleGroup(label: string) {
    openGroup.value = openGroup.value === label ? null : label;
    category.value = null;
}
function toggleCategory(key: string) {
    category.value = category.value === key ? null : key;
}
function clearFilter() {
    openGroup.value = null;
    category.value = null;
}

function deltaPct(now: number, before: number | null): number | null {
    return before === null || before <= 0 ? null : ((now - before) / before) * 100;
}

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
const shown = computed(() => filtered.value.slice(0, 40));
const shownMax = computed(() => Math.max(1, ...shown.value.map((i) => i[sort.value])));
const filterLabel = computed(() => (category.value ? catLabel(category.value) : openGroup.value));

function qty(i: Item): string {
    return `${num(i.quantity, Number.isInteger(i.quantity) ? 0 : 2)} ${i.unit ?? 'ks'}`;
}

function chipStyle(active: boolean) {
    return {
        padding: '7px 12px',
        borderRadius: '10px',
        fontSize: '12.5px',
        fontWeight: 700,
        color: active ? '#fff' : '#61637a',
        background: active ? primary.value : '#f1efe8',
    };
}

// ── Pokrytie, mesiace, obchody ──────────────────────────────────────────
const coveragePct = computed(() => (props.coverage.amount > 0 ? (props.coverage.amountWithReceipt / props.coverage.amount) * 100 : 0));

const hasHistory = computed(() => props.monthly.some((m) => m.spent > 0));
const monthBars = computed(() =>
    props.monthly.map((m) => ({
        label: m.label,
        bars: [{ value: m.spent, color: m.current ? primary.value : hexToRgba(primary.value, 0.3), title: eur(m.spent) }],
    })),
);
const merchantMax = computed(() => Math.max(1, ...props.merchants.map((m) => m.spent)));

const detail = ref<string | null>(null);
</script>

<template>
    <Head title="Položky" />
    <GrosLayout title="Položky" subtitle="Čo kupuješ — z bločkov a faktúr priložených k výdavkom">
        <div class="gros-rise">
            <div
                style="background: #fff; border-radius: 16px; padding: 12px 14px; box-shadow: 0 4px 18px rgba(60, 55, 40, 0.05); margin-bottom: 14px"
            >
                <PeriodSelector :period="period" :data-range="dataRange" path="/items" />
            </div>

            <Card v-if="!totals.receipts">
                <div style="padding: 26px 10px; text-align: center">
                    <div style="font-size: 15px; font-weight: 700; color: #20212e; margin-bottom: 6px">V tomto období nie je žiadny doklad</div>
                    <div style="font-size: 13.5px; color: #9a9cab; font-weight: 500; line-height: 1.6; max-width: 440px; margin: 0 auto 16px">
                        Pri pridávaní výdavku nahraj bloček alebo faktúru — PDF (napr. export z appky eBločky) alebo fotku. Položky sa vyčítajú samy.
                    </div>
                    <Link
                        href="/transactions"
                        style="display: inline-block; color: #fff; font-weight: 800; font-size: 14px; padding: 12px 18px; border-radius: 13px"
                        :style="{ background: primary }"
                    >
                        Prejsť na transakcie
                    </Link>
                </div>
            </Card>

            <template v-else>
                <!-- Čísla obdobia -->
                <div style="display: flex; flex-wrap: wrap; gap: 14px; margin-bottom: 14px">
                    <div style="flex: 1; min-width: 160px">
                        <Card>
                            <div style="font-size: 11px; font-weight: 700; color: #9a9cab; text-transform: uppercase">Minuté na položky</div>
                            <div class="font-display" style="font-size: 24px; font-weight: 800; margin-top: 4px">{{ eur(totals.spent) }}</div>
                            <div style="font-size: 12px; color: #9a9cab; font-weight: 600; margin-top: 3px">
                                {{ totals.receipts }} {{ totals.receipts === 1 ? 'doklad' : totals.receipts < 5 ? 'doklady' : 'dokladov' }}
                                <template v-if="totals.deposits > 0"> · zálohy {{ eur(totals.deposits) }}</template>
                            </div>
                        </Card>
                    </div>
                    <div style="flex: 1; min-width: 160px">
                        <Card>
                            <div style="font-size: 11px; font-weight: 700; color: #9a9cab; text-transform: uppercase">Ušetrené na zľavách</div>
                            <div class="font-display" style="font-size: 24px; font-weight: 800; margin-top: 4px; color: #2ba35a">
                                {{ eur(totals.discounts) }}
                            </div>
                            <div style="font-size: 12px; color: #9a9cab; font-weight: 600; margin-top: 3px">
                                {{ pct(totals.promoSharePct) }} nákupu bolo v akcii
                            </div>
                        </Card>
                    </div>
                    <div style="flex: 1; min-width: 160px">
                        <Card>
                            <div style="font-size: 11px; font-weight: 700; color: #9a9cab; text-transform: uppercase">Pokrytie dokladmi</div>
                            <div class="font-display" style="font-size: 24px; font-weight: 800; margin-top: 4px">{{ pct(coveragePct) }}</div>
                            <div style="height: 6px; background: #f1efe8; border-radius: 4px; overflow: hidden; margin-top: 7px">
                                <div
                                    :style="{ height: '100%', width: Math.min(100, coveragePct) + '%', background: primary, borderRadius: '4px' }"
                                ></div>
                            </div>
                            <div style="font-size: 12px; color: #9a9cab; font-weight: 600; margin-top: 6px">
                                {{ coverage.withReceipt }} z {{ coverage.transactions }} výdavkov má doklad
                            </div>
                        </Card>
                    </div>
                    <div v-if="prices.basketChangePct !== null" style="flex: 1; min-width: 160px">
                        <Card>
                            <div style="font-size: 11px; font-weight: 700; color: #9a9cab; text-transform: uppercase">Tvoj košík</div>
                            <div
                                class="font-display"
                                style="font-size: 24px; font-weight: 800; margin-top: 4px"
                                :style="{ color: prices.basketChangePct > 0.05 ? '#e8544e' : prices.basketChangePct < -0.05 ? '#2ba35a' : '#20212e' }"
                            >
                                {{ prices.basketChangePct > 0 ? '+' : prices.basketChangePct < 0 ? '−' : '' }}{{ pct(prices.basketChangePct) }}
                            </div>
                            <div style="font-size: 12px; color: #9a9cab; font-weight: 600; margin-top: 3px">
                                zmena cien {{ prices.compared }} opakovane kupovaných položiek, vždy v tom istom obchode
                            </div>
                        </Card>
                    </div>
                </div>

                <div style="display: flex; flex-wrap: wrap; gap: 14px">
                    <!-- Skupiny a kategórie -->
                    <div style="flex: 1; min-width: 300px">
                        <Card title="Kam to ide">
                            <div v-if="previousLabel" style="font-size: 12px; color: #9a9cab; font-weight: 500; margin-top: 4px">
                                oproti: {{ previousLabel }}
                            </div>
                            <div style="display: flex; justify-content: center; margin: 18px 0 16px">
                                <DonutChart :parts="groups.map((g) => ({ color: g.color, value: g.spent }))" :size="150" :inset="26">
                                    <div style="font-size: 11px; font-weight: 600; color: #9a9cab">Spolu</div>
                                    <div class="font-display" style="font-weight: 800; font-size: 15px">{{ eur(totals.spent) }}</div>
                                </DonutChart>
                            </div>

                            <div v-for="g in groups" :key="g.label" style="margin-bottom: 4px">
                                <button
                                    type="button"
                                    style="width: 100%; text-align: left; padding: 8px; border-radius: 12px"
                                    :style="{ background: openGroup === g.label ? '#faf9f5' : 'transparent' }"
                                    :title="`Rozbaliť kategórie: ${g.label}`"
                                    @click="toggleGroup(g.label)"
                                >
                                    <div style="display: flex; align-items: center; gap: 9px; margin-bottom: 6px">
                                        <span
                                            style="width: 10px; height: 10px; border-radius: 4px; flex-shrink: 0"
                                            :style="{ background: g.color }"
                                        ></span>
                                        <span style="flex: 1; min-width: 0; font-size: 13.5px; font-weight: 700">{{ g.label }}</span>
                                        <DeltaBadge v-if="deltaPct(g.spent, g.previous) !== null" :pct="deltaPct(g.spent, g.previous)" invert />
                                        <span v-else-if="g.previous !== null && g.spent > 0" style="font-size: 11px; font-weight: 800; color: #9a9cab"
                                            >NOVÉ</span
                                        >
                                        <span style="font-size: 13.5px; font-weight: 800; white-space: nowrap">{{ eur(g.spent) }}</span>
                                    </div>
                                    <div style="height: 6px; background: #f1efe8; border-radius: 4px; overflow: hidden">
                                        <div
                                            :style="{
                                                height: '100%',
                                                width: (g.spent / groupMax) * 100 + '%',
                                                background: g.color,
                                                borderRadius: '4px',
                                            }"
                                        ></div>
                                    </div>
                                </button>

                                <!-- Kategórie rozbalenej skupiny -->
                                <div v-if="openGroup === g.label" style="padding: 4px 8px 8px 27px">
                                    <button
                                        v-for="c in g.categories"
                                        :key="c.key"
                                        type="button"
                                        style="
                                            width: 100%;
                                            display: flex;
                                            align-items: center;
                                            gap: 8px;
                                            text-align: left;
                                            padding: 7px 9px;
                                            border-radius: 10px;
                                        "
                                        :style="{ background: category === c.key ? hexToRgba(g.color, 0.12) : 'transparent' }"
                                        :title="`Zobraziť položky: ${c.label}`"
                                        @click="toggleCategory(c.key)"
                                    >
                                        <span
                                            style="flex: 1; min-width: 0; font-size: 13px; font-weight: 600"
                                            :style="{ color: category === c.key ? g.color : '#3d3f4e' }"
                                        >
                                            {{ c.label }}
                                        </span>
                                        <DeltaBadge v-if="deltaPct(c.spent, c.previous) !== null" :pct="deltaPct(c.spent, c.previous)" invert />
                                        <span style="font-size: 13px; font-weight: 800; white-space: nowrap">{{ eur(c.spent) }}</span>
                                    </button>
                                </div>
                            </div>
                        </Card>
                    </div>

                    <!-- Položky -->
                    <div style="flex: 1.4; min-width: 320px">
                        <Card :title="filterLabel ? `Položky · ${filterLabel}` : 'Čo kupuješ najviac'">
                            <template #right>
                                <div style="display: flex; gap: 6px">
                                    <button type="button" :style="chipStyle(sort === 'spent')" @click="sort = 'spent'">Podľa útraty</button>
                                    <button type="button" :style="chipStyle(sort === 'purchases')" @click="sort = 'purchases'">Podľa počtu</button>
                                </div>
                            </template>

                            <div style="display: flex; align-items: center; gap: 8px; margin-top: 14px">
                                <input v-model="query" type="search" placeholder="Hľadať položku…" class="gros-input" style="flex: 1; min-width: 0" />
                                <button
                                    v-if="filterLabel"
                                    type="button"
                                    style="
                                        padding: 9px 11px;
                                        border-radius: 10px;
                                        background: #f1efe8;
                                        color: #61637a;
                                        font-size: 12.5px;
                                        font-weight: 700;
                                        white-space: nowrap;
                                    "
                                    @click="clearFilter"
                                >
                                    Všetky kategórie
                                </button>
                            </div>

                            <div style="display: flex; flex-direction: column; gap: 4px; margin-top: 12px">
                                <button
                                    v-for="i in shown"
                                    :key="i.name + i.category"
                                    type="button"
                                    class="gros-item-row"
                                    style="text-align: left; padding: 8px; border-radius: 12px"
                                    :title="`Detail: ${i.name}`"
                                    @click="detail = i.name"
                                >
                                    <div style="display: flex; align-items: center; justify-content: space-between; gap: 8px; margin-bottom: 5px">
                                        <span
                                            style="
                                                font-size: 13.5px;
                                                font-weight: 700;
                                                min-width: 0;
                                                overflow: hidden;
                                                text-overflow: ellipsis;
                                                white-space: nowrap;
                                            "
                                        >
                                            {{ i.name }}
                                        </span>
                                        <span style="font-size: 13.5px; font-weight: 800; white-space: nowrap">{{ eur(i.spent) }}</span>
                                    </div>
                                    <div style="height: 6px; background: #f1efe8; border-radius: 4px; overflow: hidden">
                                        <div
                                            :style="{
                                                height: '100%',
                                                width: (i[sort] / shownMax) * 100 + '%',
                                                background: primary,
                                                borderRadius: '4px',
                                            }"
                                        ></div>
                                    </div>
                                    <div style="font-size: 11.5px; color: #9a9cab; font-weight: 600; margin-top: 5px">
                                        {{ catLabel(i.category) }} · {{ i.purchases }}× · {{ qty(i) }}
                                        <template v-if="i.averagePrice !== null"> · ⌀ {{ eur(i.averagePrice) }}</template>
                                        <span v-if="i.discount > 0" style="color: #2ba35a"> · zľava {{ eur(i.discount) }}</span>
                                    </div>
                                </button>
                                <div v-if="!shown.length" style="color: #b0b2bd; font-weight: 600; font-size: 14px; padding: 12px 8px">
                                    Žiadne položky.
                                </div>
                                <div
                                    v-if="filtered.length > shown.length"
                                    style="color: #b0b2bd; font-weight: 600; font-size: 12px; padding: 6px 8px"
                                >
                                    a ďalších {{ filtered.length - shown.length }} — zúž výber hľadaním alebo kategóriou
                                </div>
                            </div>
                        </Card>
                    </div>
                </div>

                <!-- Obchody -->
                <div v-if="merchants.length" style="margin-top: 14px">
                    <Card title="Kde nakupuješ">
                        <div style="display: flex; flex-direction: column; gap: 12px; margin-top: 16px">
                            <div v-for="m in merchants" :key="m.merchant">
                                <div style="display: flex; align-items: center; justify-content: space-between; gap: 8px; margin-bottom: 5px">
                                    <span style="font-size: 13.5px; font-weight: 600"
                                        >{{ m.merchant }}<span style="color: #b0b2bd; font-weight: 500"> · {{ m.receipts }}×</span></span
                                    >
                                    <span style="font-size: 13.5px; font-weight: 800; white-space: nowrap">{{ eur(m.spent) }}</span>
                                </div>
                                <div style="height: 7px; background: #f1efe8; border-radius: 5px; overflow: hidden">
                                    <div
                                        :style="{
                                            height: '100%',
                                            width: (m.spent / merchantMax) * 100 + '%',
                                            background: primary,
                                            borderRadius: '5px',
                                        }"
                                    ></div>
                                </div>
                            </div>
                        </div>
                    </Card>
                </div>
            </template>

            <!-- Vývoj po mesiacoch — nezávisí od toho, či má zvolené obdobie doklady -->
            <div v-if="hasHistory" style="margin-top: 14px">
                <Card title="Útrata z dokladov po mesiacoch">
                    <div style="margin-top: 18px">
                        <MonthlyBars :items="monthBars" :height="170" :bar-max="26" />
                    </div>
                </Card>
            </div>

            <div style="display: flex; flex-wrap: wrap; gap: 14px; margin-top: 14px">
                <!-- Ceny -->
                <div v-if="prices.items.length" style="flex: 1.2; min-width: 300px">
                    <Card title="Čo zdraželo a zlacnelo">
                        <div style="font-size: 12px; color: #9a9cab; font-weight: 500; margin-top: 4px">
                            bežná cena pri prvom a poslednom nákupe v tom istom obchode, za celú históriu
                        </div>
                        <div style="display: flex; flex-direction: column; gap: 4px; margin-top: 12px">
                            <button
                                v-for="p in prices.items"
                                :key="p.name"
                                type="button"
                                class="gros-item-row"
                                style="display: flex; align-items: center; gap: 10px; text-align: left; padding: 8px; border-radius: 12px"
                                @click="detail = p.name"
                            >
                                <div style="flex: 1; min-width: 0">
                                    <div style="font-size: 13.5px; font-weight: 700; overflow: hidden; text-overflow: ellipsis; white-space: nowrap">
                                        {{ p.name }}
                                    </div>
                                    <div style="font-size: 11.5px; color: #9a9cab; font-weight: 600">
                                        {{ p.merchant }}: {{ eur(p.firstPrice) }} ({{ formatDate(p.firstDate) }}) → {{ eur(p.lastPrice) }} ({{
                                            formatDate(p.lastDate)
                                        }})
                                        <template v-if="p.otherMerchants > 0">
                                            · + {{ p.otherMerchants }} {{ p.otherMerchants === 1 ? 'ďalší obchod' : 'ďalšie obchody' }}</template
                                        >
                                        formatDate(p.lastDate) }})
                                    </div>
                                </div>
                                <span
                                    style="font-size: 12px; font-weight: 800; padding: 4px 8px; border-radius: 8px; white-space: nowrap"
                                    :style="{
                                        color: p.changePct > 0 ? '#e8544e' : '#2ba35a',
                                        background: p.changePct > 0 ? '#fdeeed' : '#eefaf1',
                                    }"
                                >
                                    {{ p.changePct > 0 ? '▲' : '▼' }} {{ pct(p.changePct) }}
                                </span>
                            </button>
                        </div>
                    </Card>
                </div>

                <!-- Nové a opustené -->
                <div v-if="fresh.length || stopped.length" style="flex: 1; min-width: 280px; display: flex; flex-direction: column; gap: 14px">
                    <Card v-if="fresh.length" :title="`Nové v košíku · ${period.label}`">
                        <div style="display: flex; flex-direction: column; gap: 4px; margin-top: 12px">
                            <button
                                v-for="f in fresh"
                                :key="f.name"
                                type="button"
                                class="gros-item-row"
                                style="display: flex; align-items: center; gap: 10px; text-align: left; padding: 8px; border-radius: 12px"
                                @click="detail = f.name"
                            >
                                <div style="flex: 1; min-width: 0">
                                    <div style="font-size: 13.5px; font-weight: 700; overflow: hidden; text-overflow: ellipsis; white-space: nowrap">
                                        {{ f.name }}
                                    </div>
                                    <div style="font-size: 11.5px; color: #9a9cab; font-weight: 600">
                                        {{ catLabel(f.category) }} · prvýkrát {{ formatDate(f.date) }}
                                    </div>
                                </div>
                                <span style="font-size: 13.5px; font-weight: 800; white-space: nowrap">{{ eur(f.spent) }}</span>
                            </button>
                        </div>
                    </Card>

                    <Card v-if="stopped.length" title="Prestal si kupovať">
                        <div style="display: flex; flex-direction: column; gap: 4px; margin-top: 12px">
                            <button
                                v-for="s in stopped"
                                :key="s.name"
                                type="button"
                                class="gros-item-row"
                                style="display: flex; align-items: center; gap: 10px; text-align: left; padding: 8px; border-radius: 12px"
                                @click="detail = s.name"
                            >
                                <div style="flex: 1; min-width: 0">
                                    <div style="font-size: 13.5px; font-weight: 700; overflow: hidden; text-overflow: ellipsis; white-space: nowrap">
                                        {{ s.name }}
                                    </div>
                                    <div style="font-size: 11.5px; color: #9a9cab; font-weight: 600">
                                        {{ s.purchases }}× zhruba každých {{ num(s.intervalDays, 0) }} dní · naposledy {{ formatDate(s.lastDate) }}
                                    </div>
                                </div>
                                <span style="font-size: 12px; font-weight: 700; color: #9a9cab; white-space: nowrap">{{ s.daysSince }} dní</span>
                            </button>
                        </div>
                    </Card>
                </div>
            </div>
        </div>

        <ItemDetailModal v-if="detail" :key="detail" :name="detail" @close="detail = null" />
    </GrosLayout>
</template>

<style scoped>
.gros-item-row:hover {
    background: #faf9f5;
}
</style>
