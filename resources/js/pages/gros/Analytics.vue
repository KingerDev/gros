<script setup lang="ts">
import Breakdown from '@/components/gros/Breakdown.vue';
import CategoryDetailModal from '@/components/gros/CategoryDetailModal.vue';
import MonthlyBars from '@/components/gros/MonthlyBars.vue';
import PeriodSelector from '@/components/gros/PeriodSelector.vue';
import RangeInput from '@/components/gros/RangeInput.vue';
import RankList from '@/components/gros/RankList.vue';
import TimeChart from '@/components/gros/TimeChart.vue';
import { useGros } from '@/composables/useGros';
import GrosLayout from '@/layouts/GrosLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

interface CatRow {
    category_id: number;
    amount: number;
    count: number;
    children: CatRow[];
}
interface Month {
    ym: string;
    label: string;
    income: number;
    expense: number;
    /** Časť výdavkov z udalostí (dovolenka…). */
    events: number;
    net: number;
}
interface EventRow {
    id: number;
    name: string;
    starts_on: string;
    ends_on: string;
    color: string;
    icon: string | null;
    /** Koľko z udalosti padlo do zvoleného obdobia. */
    amount: number;
    count: number;
    /** Celá udalosť. */
    total: number;
}
interface Merchant {
    merchant: string;
    amount: number;
    count: number;
}
interface Insight {
    tone: string;
    text: string;
}
interface FvMonth {
    ym: string;
    label: string;
    fixed: number;
    variable: number;
    share: number;
}
interface PeriodReport {
    title: string;
    prevLabel: string | null;
    income: number;
    expense: number;
    net: number;
    rate: number;
    count: number;
    incomeDeltaPct: number | null;
    expenseDeltaPct: number | null;
    topCategory: { category_id: number; amount: number } | null;
    biggestExpense: { note: string | null; category_id: number | null; amount: number; date: string } | null;
}

interface Year {
    year: number;
    income: number;
    expense: number;
    net: number;
    rate: number;
    invested: number;
    sold: number;
    investedPct: number | null;
}

interface SrMonth {
    ym: string;
    label: string;
    income: number;
    expense: number;
    net: number;
    rate: number | null;
}
interface SavingsRate {
    series: SrMonth[];
    windows: Record<
        number,
        { months: number; income: number; expense: number; rate: number | null; gross_rate: number | null; savings_flow: number }
    >;
    current: number | null;
    best: number | null;
    worst: number | null;
    trend: { current: number; previous: number; delta: number } | null;
    assumptions: { real_return: number; withdrawal: number };
    years: Record<number, number | null>;
    scale: { rate: number; years: number | null }[];
}

const props = defineProps<{
    savingsRate: SavingsRate;
    years: Year[];
    period: { key: string; ref: string | null; from: string | null; to: string | null; label: string };
    dataRange: { min: string | null; max: string | null };
    periodSummary: { income: number; expense: number; events: number; net: number; savingsRate: number; count: number };
    events: EventRow[];
    expenseByCategory: CatRow[];
    incomeByCategory: CatRow[];
    monthlySeries: Month[];
    topMerchants: Merchant[];
    insights: Insight[];
    periodReport: PeriodReport | null;
    fixedVsVariable: { series: FvMonth[]; recurringCount: number };
}>();

const { eur, eurS, num, catName, catColor, catGlyph, formatRange, formatDate, inkOf, tintOf, masked } = useGros();

const detailCat = ref<{ id: number; name: string } | null>(null);
const pctS = (n: number) => (n >= 0 ? '+' : '−') + num(Math.abs(n), Math.abs(n) >= 10 ? 0 : 1) + ' %';

/** Postrehy sa začínajú názvom obdobia, ten je už v nadpise. */
function short(text: string): string {
    const rest = text.replace(`${props.period.label} · `, '');
    return rest.charAt(0).toUpperCase() + rest.slice(1);
}

// ── Mesiace: čísla nad grafom patria mesiacu pod kurzorom ───────────────
const months = computed(() => {
    const first = props.monthlySeries.findIndex((m) => m.income > 0 || m.expense > 0);
    return first < 0 ? [] : props.monthlySeries.slice(first);
});
const hover = ref<number | null>(null);
const hasEvents = computed(() => months.value.some((m) => m.events > 0));
const monthBars = computed(() =>
    months.value.map((m) => ({
        label: m.label,
        bars: [
            { value: m.income, color: 'var(--g-good-fill)', title: `Príjmy ${eur(m.income)}` },
            {
                value: m.expense,
                color: 'var(--g-silver)',
                title: `Výdavky ${eur(m.expense)}${m.events > 0 ? `, z toho udalosti ${eur(m.events)}` : ''}`,
                part: m.events > 0 ? { value: m.events, color: 'var(--g-slate)' } : undefined,
            },
        ],
    })),
);
const activeMonth = computed(() => {
    const i = props.period.key === 'month' ? months.value.findIndex((m) => m.ym === props.period.ref) : -1;
    return i < 0 ? null : i;
});
const openPeriod = (key: string, ref: string) =>
    router.get('/analytics', { period: key, ref }, { preserveScroll: true, preserveState: true, replace: true });

const figures = computed(() => {
    const m = hover.value === null ? null : months.value[hover.value];
    if (m)
        return {
            name: m.label,
            income: m.income,
            expense: m.expense,
            events: m.events,
            net: m.net,
            rate: m.income > 0 ? (m.net / m.income) * 100 : null,
        };
    const p = props.periodSummary;
    return {
        name: props.period.label,
        income: p.income,
        expense: p.expense,
        events: p.events,
        net: p.net,
        rate: p.income > 0 ? p.savingsRate : null,
    };
});

// ── Kam a kde ───────────────────────────────────────────────────────────
const toRow = (c: CatRow): { id: number; label: string; amount: number; color: string; children: ReturnType<typeof toRow>[] } => ({
    id: c.category_id,
    label: catName(c.category_id),
    amount: c.amount,
    color: catColor(c.category_id),
    children: (c.children ?? []).map(toRow),
});
const spending = computed(() => props.expenseByCategory.map(toRow));
const merchants = computed(() =>
    props.topMerchants.slice(0, 8).map((m) => {
        const query = new URLSearchParams({ q: m.merchant, period: props.period.key });
        for (const k of ['ref', 'from', 'to'] as const) if (props.period[k]) query.set(k, props.period[k]!);
        return { label: m.merchant, note: `${m.count}×`, amount: m.amount, href: `/transactions?${query}` };
    }),
);

// ── Fixné a voľné ───────────────────────────────────────────────────────
const fvSeries = computed(() => {
    const first = props.fixedVsVariable.series.findIndex((m) => m.fixed + m.variable > 0);
    return first < 0 ? [] : props.fixedVsVariable.series.slice(first);
});
const fvHover = ref<number | null>(null);
const fvShown = computed(() => fvSeries.value[fvHover.value ?? fvSeries.value.length - 1] ?? null);
const fvBars = computed(() =>
    fvSeries.value.map((m) => ({
        label: m.label,
        bars: [{ value: m.fixed + m.variable, color: 'var(--g-silver)', part: { value: m.fixed, color: 'var(--g-accent)' } }],
    })),
);

// ── Miera úspor a koľko rokov práce stojí ───────────────────────────────
const srSeries = computed(() => props.savingsRate?.series ?? []);
const srPoints = computed(() => srSeries.value.map((m) => ({ label: m.label, value: m.rate ?? 0 })));
const srHover = ref<number | null>(null);
const srShown = computed(() => (srHover.value === null ? null : srSeries.value[srHover.value]));
function describeRate(i: number): string {
    const m = srSeries.value[i];
    return m.rate === null
        ? `${m.label}\nbez príjmu`
        : `${m.label}\nOdložených ${num(m.rate, 0)} %\nPríjem ${eur(m.income)}\nSpotreba ${eur(m.expense)}`;
}
const yearRate = computed(() => props.savingsRate?.windows?.[12]?.rate ?? null);
const tryRate = ref(Math.min(80, Math.max(5, Math.round(yearRate.value ?? 20))));
/** Roky od nuly po majetok, z ktorého sa dá žiť: rovnaký vzorec ako na serveri. */
function yearsAt(rate: number): number {
    const s = rate / 100;
    const r = props.savingsRate.assumptions.real_return / 100;
    const w = props.savingsRate.assumptions.withdrawal / 100;
    return Math.log(1 + (r * (1 - s)) / (w * s)) / Math.log(1 + r);
}
const yearsNow = computed(() => (yearRate.value !== null && yearRate.value > 0 ? yearsAt(yearRate.value) : null));
const yearsTry = computed(() => yearsAt(tryRate.value));

// ── Po rokoch ───────────────────────────────────────────────────────────
const hasInvested = computed(() => props.years.some((y) => y.invested > 0));
const yearMax = computed(() => Math.max(1, ...props.years.flatMap((y) => [y.income, y.expense])));
const yearRows = computed(() => props.years.map((y, i) => ({ ...y, delta: i > 0 ? y.net - props.years[i - 1].net : null })).reverse());
</script>

<template>
    <Head title="Analýzy" />
    <GrosLayout title="Analýzy" subtitle="Kam idú peniaze a ako sa to mení">
        <div class="g-page gros-rise">
            <div class="period"><PeriodSelector :period="period" :data-range="dataRange" path="/analytics" /></div>

            <div class="g-grid">
                <section class="g-card">
                    <div class="figures">
                        <div>
                            <p class="g-lead">Minuté{{ figures.name === 'Celé obdobie' ? ' za celé obdobie' : `, ${figures.name}` }}</p>
                            <p class="g-hero">{{ eur(figures.expense) }}</p>
                        </div>
                        <div class="g-stats">
                            <div>
                                <p>Príjmy</p>
                                <p class="g-figure">{{ eur(figures.income) }}</p>
                            </div>
                            <div>
                                <p>Zostalo</p>
                                <p class="g-figure" :class="{ 'g-bad': figures.net < 0 }">{{ eurS(figures.net) }}</p>
                            </div>
                            <div v-if="figures.rate !== null">
                                <p>Z príjmu zostalo</p>
                                <p class="g-figure">{{ num(figures.rate) }} %</p>
                            </div>
                            <div v-if="hasEvents">
                                <p>Udalosti</p>
                                <p class="g-figure">{{ eur(figures.events) }}</p>
                            </div>
                        </div>
                    </div>
                    <template v-if="months.length">
                        <MonthlyBars
                            v-model:hover="hover"
                            :items="monthBars"
                            :height="200"
                            :bar-max="18"
                            :active="activeMonth"
                            :tooltip="false"
                            pickable
                            @pick="(i) => openPeriod('month', months[i].ym)"
                        />
                        <p class="keys g-note">
                            <span><i style="background: var(--g-good-fill)"></i>príjmy</span>
                            <span><i style="background: var(--g-silver)"></i>výdavky</span>
                            <span v-if="hasEvents"><i style="background: var(--g-slate)"></i>z toho udalosti</span>
                            <span>kliknutím otvoríš mesiac</span>
                        </p>
                    </template>
                    <ul v-if="insights.length" class="notes">
                        <li v-for="(ins, i) in insights" :key="i" :class="ins.tone">{{ masked(short(ins.text)) }}</li>
                    </ul>
                </section>

                <section class="g-card c7">
                    <div class="g-head">
                        <h2>Kam to išlo</h2>
                        <span>{{ period.label }}</span>
                    </div>
                    <Breakdown v-if="spending.length" :rows="spending" @pick="(r) => (detailCat = { id: Number(r.id), name: r.label })" />
                    <p v-else class="g-note" style="margin-top: 14px">V tomto období nie sú žiadne výdavky.</p>
                </section>

                <section class="g-card c5">
                    <h2 class="g-h2">Kde to bolo</h2>
                    <RankList v-if="merchants.length" :rows="merchants" />
                    <p v-else class="g-note" style="margin-top: 14px">Zoznam sa skladá z poznámok pri výdavkoch, tu zatiaľ žiadne nie sú.</p>
                </section>

                <template v-if="srSeries.length">
                    <section class="g-card c7">
                        <p class="g-lead">{{ srShown ? `Odložené z príjmu, ${srShown.label}` : 'Za posledný rok odkladáš z príjmu' }}</p>
                        <p class="g-hero">
                            <template v-if="srShown">{{ srShown.rate === null ? '—' : num(srShown.rate) + ' %' }}</template>
                            <template v-else>{{ yearRate === null ? '—' : num(yearRate) + ' %' }}</template>
                        </p>
                        <p v-if="savingsRate.trend" class="g-note">
                            Za pol roka
                            <span :class="savingsRate.trend.delta >= 0 ? 'g-good' : 'g-bad'"
                                >{{ savingsRate.trend.delta >= 0 ? '+' : '−' }}{{ num(Math.abs(savingsRate.trend.delta), 1) }} bodu</span
                            >, posledné tri mesiace
                            {{ savingsRate.windows[3].rate === null ? '—' : num(savingsRate.windows[3].rate) + ' %' }}
                        </p>
                        <TimeChart
                            v-if="srPoints.length > 1"
                            v-model:hover="srHover"
                            style="margin-top: 12px"
                            :points="srPoints"
                            :height="190"
                            from-zero
                            name="Miera úspor po mesiacoch v percentách"
                            :describe="describeRate"
                        />
                        <p v-if="savingsRate.windows[12].savings_flow > 0" class="g-note" style="margin-top: 10px">
                            Počíta sa zo spotreby. {{ eur(savingsRate.windows[12].savings_flow) }}, ktoré za rok išli do portfólia, výdavkom nie sú.
                        </p>
                    </section>

                    <section class="g-card c5 tempo">
                        <h2 class="g-h2">Čo to znamená</h2>
                        <p class="g-lead" style="margin-top: 14px">Pri odkladaní {{ tryRate }} % sa dá prestať pracovať</p>
                        <p class="g-hero">o {{ num(yearsTry) }} rokov</p>
                        <RangeInput v-model="tryRate" style="margin: 14px 0 6px" :min="5" :max="80" label="Miera úspor v percentách" />
                        <p class="say">
                            <template v-if="yearsNow === null">Teraz sa neodkladá nič, preto sa k tomu nedá dopracovať.</template>
                            <template v-else-if="Math.abs(yearsNow - yearsTry) < 0.5">To je tvoje terajšie tempo.</template>
                            <template v-else>
                                Oproti terajšiemu tempu je to o {{ num(Math.abs(yearsNow - yearsTry)) }} rokov
                                {{ yearsTry < yearsNow ? 'skôr' : 'neskôr' }}.
                            </template>
                            Rozhoduje podiel, ktorý odložíš, nie výška príjmu.
                        </p>
                        <p class="g-note foot">
                            Od nuly, pri výnose {{ num(savingsRate.assumptions.real_return) }} % po inflácii.
                            <Link href="/retirement" class="g-textlink">S tvojím majetkom to počíta Dôchodok</Link>
                        </p>
                    </section>
                </template>

                <section v-if="fvShown" class="g-card" :class="{ c7: periodReport }">
                    <p class="g-lead">Fixné platby, {{ fvShown.label }}</p>
                    <p class="g-hero">{{ num(fvShown.share) }} %</p>
                    <p class="g-note">fixné {{ eur(fvShown.fixed) }}, voľné {{ eur(fvShown.variable) }}</p>
                    <MonthlyBars v-model:hover="fvHover" style="margin-top: 16px" :items="fvBars" :height="170" :bar-max="34" :tooltip="false" />
                    <p class="g-note" style="margin-top: 12px">
                        Fixné sú splátky, predplatné a platby, ktoré chodia raz mesačne v podobnej sume aspoň tri mesiace. Čím je ich viac, tým menej
                        sa dá uberať.
                    </p>
                </section>

                <section v-if="periodReport" class="g-card c5">
                    <h2 class="g-h2">{{ periodReport.title }}</h2>
                    <p v-if="periodReport.prevLabel" class="g-note" style="margin-top: 3px">oproti: {{ periodReport.prevLabel }}</p>
                    <dl>
                        <div>
                            <dt>Príjmy</dt>
                            <dd>
                                <small v-if="periodReport.incomeDeltaPct !== null" :class="periodReport.incomeDeltaPct >= 0 ? 'g-good' : 'g-bad'">{{
                                    pctS(periodReport.incomeDeltaPct)
                                }}</small>
                                {{ eur(periodReport.income) }}
                            </dd>
                        </div>
                        <div>
                            <dt>Výdavky</dt>
                            <dd>
                                <small v-if="periodReport.expenseDeltaPct !== null" :class="periodReport.expenseDeltaPct <= 0 ? 'g-good' : 'g-bad'">{{
                                    pctS(periodReport.expenseDeltaPct)
                                }}</small>
                                {{ eur(periodReport.expense) }}
                            </dd>
                        </div>
                        <div>
                            <dt>Zostalo</dt>
                            <dd>
                                <small>{{ num(periodReport.rate) }} %</small> {{ eurS(periodReport.net) }}
                            </dd>
                        </div>
                        <div v-if="periodReport.topCategory">
                            <dt>Najviac na {{ catName(periodReport.topCategory.category_id) }}</dt>
                            <dd>{{ eur(periodReport.topCategory.amount) }}</dd>
                        </div>
                        <div v-if="periodReport.biggestExpense">
                            <dt>
                                Najväčší výdavok, {{ periodReport.biggestExpense.note || catName(periodReport.biggestExpense.category_id) }},
                                {{ formatDate(periodReport.biggestExpense.date) }}
                            </dt>
                            <dd>{{ eur(periodReport.biggestExpense.amount) }}</dd>
                        </div>
                    </dl>
                </section>

                <section v-if="events.length" class="g-card" :class="{ half: incomeByCategory.length }">
                    <div class="g-head">
                        <h2>Udalosti</h2>
                        <Link href="/events" class="g-textlink">Všetky</Link>
                    </div>
                    <div class="rows">
                        <Link v-for="e in events" :key="e.id" :href="`/events/${e.id}`" class="g-row click">
                            <span class="g-avatar" :style="{ background: tintOf(e.color), color: inkOf(e.color) }">{{ e.icon || e.name[0] }}</span>
                            <span class="grow">
                                <span class="name">{{ e.name }}</span>
                                <span class="sub"
                                    >{{ formatRange(e.starts_on, e.ends_on)
                                    }}<template v-if="Math.abs(e.total - e.amount) > 0.01">, celá {{ eur(e.total) }}</template></span
                                >
                            </span>
                            <span class="sum">{{ eur(e.amount) }}</span>
                        </Link>
                    </div>
                    <p class="g-note">Vo výdavkoch obdobia sú, do priemerov, rezervy ani dôchodku nevstupujú.</p>
                </section>

                <section v-if="incomeByCategory.length" class="g-card" :class="{ half: events.length }">
                    <h2 class="g-h2">Odkiaľ prišli</h2>
                    <div class="rows">
                        <button
                            v-for="c in incomeByCategory.slice(0, 8)"
                            :key="c.category_id"
                            type="button"
                            class="g-row click"
                            @click="detailCat = { id: c.category_id, name: catName(c.category_id) }"
                        >
                            <span class="g-avatar" :style="{ background: tintOf(catColor(c.category_id)), color: inkOf(catColor(c.category_id)) }">{{
                                catGlyph(c.category_id)
                            }}</span>
                            <span class="name grow">{{ catName(c.category_id) }}</span>
                            <span class="sum">{{ eur(c.amount) }}</span>
                        </button>
                    </div>
                </section>

                <section v-if="years.length" id="po-rokoch" class="g-card">
                    <h2 class="g-h2">Po rokoch</h2>
                    <div class="scroll">
                        <table>
                            <thead>
                                <tr>
                                    <th>Rok</th>
                                    <th class="wide">Príjmy a výdavky</th>
                                    <th>Príjmy</th>
                                    <th>Výdavky</th>
                                    <th v-if="hasInvested">Investované</th>
                                    <th>Zostalo</th>
                                    <th>Z príjmu</th>
                                    <th>Zmena</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="r in yearRows" :key="r.year">
                                    <th>
                                        <button type="button" class="g-textlink font-display" @click="openPeriod('year', String(r.year))">
                                            {{ r.year }}
                                        </button>
                                    </th>
                                    <td class="wide">
                                        <span class="pair">
                                            <i :style="{ width: (r.income / yearMax) * 100 + '%', background: 'var(--g-good-fill)' }"></i>
                                            <i :style="{ width: (r.expense / yearMax) * 100 + '%', background: 'var(--g-silver)' }"></i>
                                        </span>
                                    </td>
                                    <td>{{ eur(r.income) }}</td>
                                    <td>{{ eur(r.expense) }}</td>
                                    <td v-if="hasInvested">{{ r.invested > 0 ? eur(r.invested) : '—' }}</td>
                                    <td :class="{ 'g-bad': r.net < 0 }">
                                        <b>{{ eurS(r.net) }}</b>
                                    </td>
                                    <td>{{ num(r.rate) }} %</td>
                                    <td :class="r.delta === null ? '' : r.delta >= 0 ? 'g-good' : 'g-bad'">
                                        {{ r.delta === null ? '—' : (r.delta >= 0 ? '+' : '−') + eur(Math.abs(r.delta)) }}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>
            </div>
        </div>

        <CategoryDetailModal v-if="detailCat" :category-id="detailCat.id" :name="detailCat.name" @close="detailCat = null" />
    </GrosLayout>
</template>

<style scoped>
.period {
    margin-bottom: 14px;
}
.figures {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-end;
    justify-content: space-between;
    gap: 14px 40px;
    margin-bottom: 26px;
}
.figures .g-stats {
    display: flex;
    flex-wrap: wrap;
    gap: 12px 32px;
}
.keys {
    display: flex;
    flex-wrap: wrap;
    gap: 4px 18px;
    margin-top: 10px;
}
.keys span {
    display: flex;
    align-items: center;
    gap: 7px;
}
.keys span:last-child {
    margin-left: auto;
}
.keys i {
    width: 9px;
    height: 9px;
    border-radius: 3px;
}
.notes {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
    gap: 6px 30px;
    margin-top: 18px;
    padding-top: 16px;
    border-top: 1px solid var(--g-line);
    font-size: 13.5px;
    color: var(--g-ink-2);
}
.notes li {
    position: relative;
    padding-left: 17px;
}
.notes li::before {
    position: absolute;
    top: 7px;
    left: 0;
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: var(--g-ink-4);
    content: '';
}
.notes .good::before {
    background: var(--g-good-fill);
}
.notes .warn::before {
    background: var(--g-bad-fill);
}
.tempo {
    display: flex;
    flex-direction: column;
}
.say {
    margin-top: 10px;
    font-size: 13.5px;
    line-height: 1.6;
    color: var(--g-ink-2);
}
.foot {
    margin-top: auto;
    padding-top: 16px;
}
dl {
    margin-top: 12px;
}
dl div {
    display: flex;
    justify-content: space-between;
    gap: 18px;
    padding: 11px 0;
    border-bottom: 1px solid var(--g-line);
}
dl div:last-child {
    border: 0;
}
dt {
    color: var(--g-ink-2);
}
dd {
    font-weight: 600;
    white-space: nowrap;
    font-variant-numeric: tabular-nums;
}
small {
    margin-right: 6px;
    font-size: 12px;
    font-weight: 500;
    color: var(--g-ink-3);
}
small.g-good {
    color: var(--g-good);
}
small.g-bad {
    color: var(--g-bad);
}
.rows {
    margin: 8px -10px;
}
.g-row .name,
.g-row .sub {
    display: block;
    text-align: left;
}
.scroll {
    margin-top: 10px;
    overflow-x: auto;
}
table {
    width: 100%;
    border-collapse: collapse;
    font-variant-numeric: tabular-nums;
}
th,
td {
    padding: 12px 0 12px 18px;
    border-bottom: 1px solid var(--g-line);
    text-align: right;
    white-space: nowrap;
}
tbody tr:last-child > * {
    border: 0;
}
thead th {
    padding-block: 6px;
    font-size: 12.5px;
    font-weight: 400;
    color: var(--g-ink-3);
}
th:first-child {
    padding-left: 0;
    font-size: 16px;
    text-align: left;
}
thead th:first-child {
    font-size: 12.5px;
}
.wide {
    width: 30%;
    min-width: 120px;
    text-align: left;
}
.pair {
    display: grid;
    gap: 3px;
}
.pair i {
    height: 7px;
    border-radius: 3px;
}
b {
    font-weight: 600;
}
</style>
