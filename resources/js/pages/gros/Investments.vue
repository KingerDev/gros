<script setup lang="ts">
import AddButton from '@/components/gros/AddButton.vue';
import InvestmentDetailModal from '@/components/gros/InvestmentDetailModal.vue';
import InvestmentModal from '@/components/gros/InvestmentModal.vue';
import LotModal from '@/components/gros/LotModal.vue';
import RangeChips from '@/components/gros/RangeChips.vue';
import TimeChart from '@/components/gros/TimeChart.vue';
import { useGros } from '@/composables/useGros';
import GrosLayout from '@/layouts/GrosLayout.vue';
import { rangeChangeLabel } from '@/lib/gros';
import { Head, Link, router } from '@inertiajs/vue3';
import { ChevronRight, Download, RefreshCw } from 'lucide-vue-next';
import { computed, onMounted, ref } from 'vue';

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

const props = defineProps<{
    investments: Investment[];
    totals: { value: number; cost: number; gain: number; pct: number };
}>();

const { eur, num, fmtUnits, kindLabel, formatDate, inkOf, tintOf } = useGros();

const showNew = ref(false);
const editInvestment = ref<Investment | null>(null);
const detailId = ref<number | null>(null);
const lotModal = ref<{ investmentId: number; ticker: string; presetType: 'buy' | 'sell'; autoPrice: boolean } | null>(null);
const refreshing = ref(false);

// história portfólia (lazy)
interface HistPoint {
    ym?: string; // mesačné body
    date?: string; // denné / týždenné body
    label: string;
    value: number;
    invested: number;
    bought: number;
}
interface HistBreakdown {
    bought: number;
    price: number;
    holdings: { ticker: string; name: string; color: string; bought: number; price: number }[];
}
interface HistHolding {
    ticker: string;
    name: string;
    color: string;
    value: number;
    gain: number;
    pct: number;
}
const history = ref<{
    series: HistPoint[];
    current: { value: number; invested: number; gain: number; pct: number };
    holdings: HistHolding[];
    breakdown?: HistBreakdown;
    range: number;
} | null>(null);
const historyLoading = ref(true);

// dĺžka grafu ako pri čistom imaní — server si voľbu pamätá
const histChangeLabel = computed(() => rangeChangeLabel(history.value?.range ?? 0) ?? 'od prvého nákupu');
// ── Graf: čísla nad ním patria bodu pod kurzorom alebo vybranému úseku ───
const series = computed(() => history.value?.series ?? []);
const points = computed(() => series.value.map((p) => ({ label: p.label, value: p.value })));
const investedLine = computed(() => [{ values: series.value.map((p) => p.invested) }]);
const dots = computed(() =>
    series.value.flatMap((p, index) =>
        Math.abs(p.bought) >= 0.5 ? [{ index, color: p.bought > 0 ? 'var(--g-good-fill)' : 'var(--g-bad-fill)' }] : [],
    ),
);
const hover = ref<number | null>(null);
const span = ref<[number, number] | null>(null);
const shown = computed(() => {
    const s = series.value;
    if (s.length < 2) return null;
    const [from, to] = span.value ?? [0, hover.value ?? s.length - 1];
    const bought = s.slice(from + 1, to + 1).reduce((sum, p) => sum + p.bought, 0);
    const total = s[to].value - s[from].value;
    const now = hover.value === null && !span.value;
    return {
        value: now ? props.totals.value : s[to].value,
        when: span.value ? `${s[from].label} až ${s[to].label}` : now ? 'Hodnota portfólia' : s[to].label,
        since: span.value ? 'vo vybranom úseku' : now ? histChangeLabel.value : `od ${s[0].label}`,
        total,
        bought,
        price: total - bought,
    };
});
function describe(i: number): string {
    const p = series.value[i];
    return `${p.label}\nHodnota ${eur(p.value)}\nVložené ${eur(p.invested)}\nZisk ${signed(p.value - p.invested)}`;
}
// riadky rozkladu: nákupy/predaje spolu a zmena ceny po pozíciách
const histBreakdownRows = computed(() => {
    const b = history.value?.breakdown;
    if (!b) return [];
    const rows = b.holdings
        .filter((h) => Math.abs(h.price) >= 0.5)
        .map((h) => ({ key: h.ticker, label: `Cena ${h.ticker}`, value: h.price, color: h.color }));
    if (Math.abs(b.bought) >= 0.5)
        rows.unshift({ key: '_bought', label: b.bought >= 0 ? 'Nákupy' : 'Predaje', value: b.bought, color: 'var(--g-silver)' });
    return rows;
});
const histBreakdownMax = computed(() => Math.max(1, ...histBreakdownRows.value.map((r) => Math.abs(r.value))));
function signed(n: number): string {
    return (n >= 0 ? '+' : '−') + eur(Math.abs(n));
}
async function loadHistory(range?: number) {
    historyLoading.value = !history.value;
    try {
        const q = range === undefined ? '' : `?range=${range}`;
        const r = await fetch('/investments/history' + q, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        history.value = await r.json();
    } catch {
        history.value = null;
    } finally {
        historyLoading.value = false;
    }
}

// hlbšia analýza (lazy)
interface Analytics {
    ok: boolean;
    reason?: string;
    value: number;
    cost: number;
    invested: number;
    withdrawn: number;
    unrealized: number;
    realized: number;
    profit_total: number;
    xirr: number | null;
    annualized: boolean;
    simple_pct: number;
    years_investing: number;
    first_purchase: string;
    avg_monthly_contribution: number;
    risk:
        | { ok: false; months: number; required?: number }
        | {
              ok: true;
              months: number;
              twr_cagr: number;
              volatility: number;
              max_drawdown: number;
              drawdown_from: string | null;
              drawdown_to: string | null;
              best_month: number;
              worst_month: number;
              positive_share: number;
              return_per_risk: number | null;
          };
    allocation: {
        by_kind: { kind: string; value: number; pct: number }[];
        positions: number;
        effective_positions: number;
        top_weight: number;
        hhi: number;
    };
    benchmark: { label: string; value: number; xirr: number | null; diff: number; from: string } | null;
    contribution_split: { contributed: number; growth: number; growth_pct: number };
}
const analytics = ref<Analytics | null>(null);
const analyticsLoading = ref(true);

onMounted(async () => {
    await loadHistory();

    try {
        const r = await fetch('/investments/analytics', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        analytics.value = await r.json();
    } catch {
        analytics.value = null;
    } finally {
        analyticsLoading.value = false;
    }
});

const risk = computed(() => {
    const r = analytics.value?.risk;
    return r && r.ok ? r : null;
});

/** Portfólio proti svetovému ETF na spoločnej mierke. */
const race = computed(() => {
    const a = analytics.value;
    if (!a?.ok || !a.benchmark) return [];
    const max = Math.max(1, a.value, a.benchmark.value);
    return [
        { name: 'Tvoje portfólio', value: a.value, xirr: a.xirr, width: (a.value / max) * 100, color: 'var(--g-accent)' },
        { name: 'Svetové ETF', value: a.benchmark.value, xirr: a.benchmark.xirr, width: (a.benchmark.value / max) * 100, color: 'var(--g-silver)' },
    ];
});

/** Upozornenie na koncentráciu — jedna pozícia či trieda aktív ťahá všetko. */
const concentrationNote = computed(() => {
    const a = analytics.value;
    if (!a?.ok) return null;
    const top = a.allocation.top_weight;
    const risky = a.allocation.by_kind.find((k) => k.kind === 'crypto');
    if (risky && risky.pct >= 50) return `Krypto tvorí ${num(risky.pct, 1)} % portfólia, kolísať bude podľa toho.`;
    if (top >= 50) return `Najväčšia pozícia je ${num(top, 1)} % portfólia. Jeden titul rozhoduje o výsledku.`;
    if (a.allocation.effective_positions < 3) return `Efektívne máš len ${num(a.allocation.effective_positions, 1)} pozície, rozloženie je úzke.`;
    return null;
});

// detail sa vždy dopočíta z čerstvých props (po Inertia reloade)
const detail = computed(() => props.investments.find((i) => i.id === detailId.value) ?? null);

const portValue = computed(() => props.totals.value || 1);
const positions = computed(() => [...props.investments].sort((a, b) => b.value - a.value));
const gainPct = (h: Investment) => (h.cost > 0 ? (h.gain / h.cost) * 100 : 0);
const active = ref<number | null>(null);
const pctS = (n: number, d = 1) => (n >= 0 ? '+' : '−') + num(Math.abs(n), d) + ' %';
/** „2025-08“ → „8/2025“. */
const month = (s: string) => (/^\d{4}-\d{2}/.test(s) ? `${Number(s.slice(5, 7))}/${s.slice(0, 4)}` : s);

const autoCount = computed(() => props.investments.filter((i) => i.quote_source !== 'manual').length);
const freshest = computed(() => {
    const ts = props.investments
        .map((i) => i.last_price_at)
        .filter(Boolean)
        .map((s) => new Date(s as string).getTime());
    return ts.length ? Math.max(...ts) : null;
});
const freshLabel = computed(() => {
    if (!freshest.value) return null;
    const s = Math.floor((Date.now() - freshest.value) / 1000);
    if (s < 90) return 'pred chvíľou';
    if (s < 3600) return `pred ${Math.floor(s / 60)} min`;
    if (s < 86400) return `pred ${Math.floor(s / 3600)} h`;
    return `pred ${Math.floor(s / 86400)} dňami`;
});

function unitsFmt(u: number): string {
    return fmtUnits(u) + ' ks';
}
function refresh() {
    router.post(
        '/investments/refresh',
        {},
        { preserveScroll: true, onStart: () => (refreshing.value = true), onFinish: () => (refreshing.value = false) },
    );
}
function openBuy() {
    if (detail.value)
        lotModal.value = {
            investmentId: detail.value.id,
            ticker: detail.value.ticker,
            presetType: 'buy',
            autoPrice: detail.value.quote_source !== 'manual',
        };
}
function openSell() {
    if (detail.value)
        lotModal.value = {
            investmentId: detail.value.id,
            ticker: detail.value.ticker,
            presetType: 'sell',
            autoPrice: detail.value.quote_source !== 'manual',
        };
}
function openEdit() {
    if (detail.value) {
        editInvestment.value = detail.value;
        detailId.value = null;
    }
}
function csvEsc(v: string): string {
    const s = String(v ?? '');
    return /[",;\n]/.test(s) ? '"' + s.replace(/"/g, '""') + '"' : s;
}
function dec(n: number, digits = 2): string {
    return Number(n).toFixed(digits).replace('.', ',');
}
/** Všetky nákupy a predaje naprieč pozíciami, od najnovších. */
function exportCsv() {
    const head = ['Dátum', 'Typ', 'Ticker', 'Názov', 'Druh', 'Kusy', 'Cena za kus (EUR)', 'Suma (EUR)', 'Poznámka'];
    const rows = props.investments.flatMap((i) => i.lots.map((l) => ({ i, l }))).sort((a, b) => b.l.date.localeCompare(a.l.date) || b.l.id - a.l.id);
    const lines = [head.join(';')];
    rows.forEach(({ i, l }) => {
        const sell = l.type === 'sell';
        lines.push(
            [
                formatDate(l.date),
                sell ? 'Predaj' : 'Nákup',
                i.ticker,
                i.name,
                kindLabel(i.kind),
                dec(l.units, 8).replace(/,?0+$/, ''),
                dec(l.price, 4),
                (sell ? '' : '-') + dec(l.units * l.price),
                l.note ?? '',
            ]
                .map(csvEsc)
                .join(';'),
        );
    });
    const csv = '\ufeff' + lines.join('\r\n');
    const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = `gros-investicie-${new Date().toISOString().slice(0, 10)}.csv`;
    document.body.appendChild(a);
    a.click();
    setTimeout(() => {
        document.body.removeChild(a);
        URL.revokeObjectURL(url);
    }, 100);
}
</script>

<template>
    <Head title="Investície" />
    <GrosLayout title="Investície" subtitle="Koľko sú vklady a koľko pridal trh">
        <template #action>
            <button v-if="autoCount" type="button" class="g-btn refresh" :disabled="refreshing" aria-label="Aktualizovať ceny" @click="refresh">
                <RefreshCw :size="15" :stroke-width="2.3" :class="{ spin: refreshing }" /><span>{{ refreshing ? 'Sťahujem' : 'Ceny' }}</span>
            </button>
            <AddButton label="Pridať investíciu" @click="showNew = true" />
        </template>

        <div class="g-page gros-rise">
            <div v-if="!investments.length" class="g-card g-empty">
                <strong>Zatiaľ žiadne investície</strong>
                <p>Pridaj ETF, akciu alebo krypto a zapíš nákupy. Groš si k nim stiahne ceny a ukáže, koľko spravil trh a koľko tvoje vklady.</p>
                <button type="button" class="g-btn primary" @click="showNew = true">Pridať investíciu</button>
            </div>

            <div v-else class="g-grid">
                <section class="g-card c8">
                    <div class="top">
                        <div>
                            <p class="g-lead">{{ shown?.when ?? 'Hodnota portfólia' }}</p>
                            <p class="g-hero">{{ eur(shown?.value ?? totals.value) }}</p>
                            <p v-if="shown" class="g-note">
                                <span :class="shown.total >= 0 ? 'g-good' : 'g-bad'">{{ signed(shown.total) }}</span> {{ shown.since }}:
                                {{ shown.bought >= 0 ? 'nákupy' : 'predaje' }} {{ signed(shown.bought) }}, trh {{ signed(shown.price) }}
                            </p>
                        </div>
                        <RangeChips v-if="history" :active="history.range" @select="loadHistory" />
                    </div>
                    <TimeChart
                        v-if="points.length > 1"
                        v-model:hover="hover"
                        v-model:span="span"
                        :points="points"
                        :lines="investedLine"
                        :dots="dots"
                        :height="260"
                        name="Vývoj hodnoty portfólia"
                        :describe="describe"
                    />
                    <p v-else class="g-note wait">
                        {{ historyLoading ? 'Počítam vývoj z nákupov a historických cien…' : 'Graf sa ukáže, keď bude z čoho ho nakresliť.' }}
                    </p>
                    <p v-if="points.length > 1" class="keys g-note">
                        <span><i style="background: var(--g-accent)"></i>hodnota</span>
                        <span><i style="background: var(--g-silver)"></i>vložené</span>
                        <span v-if="dots.length"><i class="dot"></i>nákup</span>
                        <span v-if="freshLabel" class="fresh">ceny {{ freshLabel }}</span>
                    </p>
                </section>

                <section class="g-card c4 positions">
                    <div class="g-head">
                        <h2>Pozície</h2>
                        <button type="button" class="csv" title="Stiahnuť nákupy a predaje ako CSV" @click="exportCsv">
                            <Download :size="13" /> CSV
                        </button>
                    </div>
                    <div class="split" @mouseleave="active = null">
                        <span
                            v-for="h in positions.filter((p) => p.value > 0)"
                            :key="h.id"
                            :style="{ flexGrow: h.value, background: h.color }"
                            :class="{ dim: active !== null && active !== h.id }"
                            :title="`${h.ticker} ${num((h.value / portValue) * 100)} %`"
                            @mouseenter="active = h.id"
                        ></span>
                    </div>
                    <div class="list" @mouseleave="active = null">
                        <button
                            v-for="h in positions"
                            :key="h.id"
                            type="button"
                            class="g-row click"
                            :class="{ dim: active !== null && active !== h.id }"
                            @mouseenter="active = h.id"
                            @click="detailId = h.id"
                        >
                            <span class="g-avatar tick" :style="{ background: tintOf(h.color), color: inkOf(h.color) }">{{
                                h.ticker.slice(0, 4)
                            }}</span>
                            <span class="grow">
                                <span class="name">{{ h.name }}</span>
                                <span class="sub">{{ num((h.value / portValue) * 100) }} %, {{ unitsFmt(Number(h.units)) }}</span>
                            </span>
                            <span class="money">
                                <span class="sum">{{ eur(h.value) }}</span>
                                <span class="sub" :class="h.gain >= 0 ? 'g-good' : 'g-bad'">{{ pctS(gainPct(h)) }}</span>
                            </span>
                        </button>
                    </div>
                    <div v-if="histBreakdownRows.length > 1" class="why">
                        <h3>Z čoho je zmena {{ histChangeLabel }}</h3>
                        <div v-for="row in histBreakdownRows" :key="row.key">
                            <p class="ends">
                                <span>{{ row.label }}</span>
                                <b>{{ signed(row.value) }}</b>
                            </p>
                            <span
                                class="bar"
                                :style="{
                                    width: (Math.abs(row.value) / histBreakdownMax) * 100 + '%',
                                    background:
                                        row.key === '_bought' ? 'var(--g-silver)' : row.value >= 0 ? 'var(--g-good-fill)' : 'var(--g-bad-fill)',
                                }"
                            ></span>
                        </div>
                    </div>
                    <p class="total">
                        <span>Zisk spolu</span>
                        <b :class="totals.gain >= 0 ? 'g-good' : 'g-bad'">{{ signed(totals.gain) }}, {{ pctS(totals.pct) }}</b>
                    </p>
                </section>

                <template v-if="analytics?.ok">
                    <section class="g-card" :class="{ c7: analytics.benchmark }">
                        <div class="g-head">
                            <h2>Ako sa mu darí</h2>
                            <span>{{ num(analytics.years_investing, 1) }} roka, priemerne {{ eur(analytics.avg_monthly_contribution) }} mesačne</span>
                        </div>
                        <div class="g-stats" style="margin-top: 18px">
                            <div>
                                <p>Výnos za rok</p>
                                <p class="g-figure">{{ analytics.xirr === null ? '—' : pctS(analytics.xirr) }}</p>
                                <p class="g-note">{{ analytics.annualized ? 'podľa toho, kedy sa vkladalo' : 'ukáže sa po roku investovania' }}</p>
                            </div>
                            <div v-if="risk">
                                <p>Najhorší prepad</p>
                                <p class="g-figure">{{ num(risk.max_drawdown, 1) }} %</p>
                                <p class="g-note">
                                    {{
                                        risk.drawdown_from ? `${month(risk.drawdown_from)} až ${month(risk.drawdown_to ?? '')}` : 'od vrcholu ku dnu'
                                    }}
                                </p>
                            </div>
                            <div v-if="risk">
                                <p>Kolísavosť</p>
                                <p class="g-figure">{{ num(risk.volatility, 1) }} %</p>
                                <p class="g-note">{{ num(risk.positive_share) }} % mesiacov v pluse</p>
                            </div>
                            <div v-if="analytics.withdrawn > 0 || Math.abs(analytics.realized) >= 0.5">
                                <p>Zisk aj s predajmi</p>
                                <p class="g-figure">{{ signed(analytics.profit_total) }}</p>
                                <p class="g-note">z predajov {{ signed(analytics.realized) }}</p>
                            </div>
                        </div>

                        <div class="made">
                            <span class="v" :style="{ flexGrow: Math.max(0, analytics.contribution_split.contributed) }"></span>
                            <span class="t" :style="{ flexGrow: Math.max(0, analytics.contribution_split.growth) }"></span>
                        </div>
                        <p class="g-note ends">
                            <span>tvoje vklady {{ eur(analytics.contribution_split.contributed) }}</span>
                            <span>trh {{ signed(analytics.contribution_split.growth) }}</span>
                        </p>

                        <p v-if="concentrationNote" class="g-note g-warn" style="margin-top: 16px">{{ concentrationNote }}</p>
                        <p v-if="analytics.allocation.by_kind.length > 1" class="g-note" style="margin-top: 8px">
                            Podľa druhu: {{ analytics.allocation.by_kind.map((k) => `${kindLabel(k.kind)} ${num(k.pct)} %`).join(', ') }}.
                        </p>
                        <p v-if="!analytics.risk.ok && analytics.risk.required" class="g-note" style="margin-top: 8px">
                            Kolísavosť a najhorší prepad sa ukážu po {{ analytics.risk.required }} mesiacoch, zatiaľ ich je
                            {{ analytics.risk.months }}.
                        </p>
                    </section>

                    <section v-if="analytics.benchmark" class="g-card c5">
                        <h2 class="g-h2">Oproti svetovému ETF</h2>
                        <p class="g-note" style="margin-top: 4px">
                            Rovnaké sumy v rovnaké dni do {{ analytics.benchmark.label }}, od {{ month(analytics.benchmark.from) }}.
                        </p>
                        <div class="race">
                            <div v-for="b in race" :key="b.name">
                                <p class="ends">
                                    <span>{{ b.name }}</span>
                                    <b>{{ eur(b.value) }}</b>
                                </p>
                                <span class="track"><i :style="{ width: b.width + '%', background: b.color }"></i></span>
                                <p v-if="b.xirr !== null" class="g-note">{{ pctS(b.xirr) }} ročne</p>
                            </div>
                        </div>
                        <p class="verdict">
                            <template v-if="Math.abs(analytics.benchmark.diff) < 1">Vychádza to rovnako.</template>
                            <template v-else-if="analytics.benchmark.diff > 0">Tvoj výber je o {{ eur(analytics.benchmark.diff) }} vpredu.</template>
                            <template v-else>ETF by bolo o {{ eur(Math.abs(analytics.benchmark.diff)) }} lepšie.</template>
                        </p>
                    </section>
                </template>
                <p v-else-if="analyticsLoading" class="g-card g-note">Počítam ukazovatele…</p>

                <Link href="/retirement" class="g-card next">
                    <span><b>Kam to dotiahne do dôchodku?</b> Posuň vklad a uvidíš, ktorým rokom to vyjde.</span>
                    <ChevronRight :size="18" />
                </Link>
            </div>
        </div>

        <InvestmentModal v-if="showNew" @close="showNew = false" />
        <InvestmentModal v-if="editInvestment" :investment="editInvestment" @close="editInvestment = null" />
        <InvestmentDetailModal v-if="detail" :investment="detail" @close="detailId = null" @buy="openBuy" @sell="openSell" @edit="openEdit" />
        <LotModal
            v-if="lotModal"
            :investment-id="lotModal.investmentId"
            :ticker="lotModal.ticker"
            :preset-type="lotModal.presetType"
            :auto-price="lotModal.autoPrice"
            @close="lotModal = null"
        />
    </GrosLayout>
</template>

<style scoped>
.top {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-start;
    justify-content: space-between;
    gap: 14px;
    margin-bottom: 14px;
}
.wait {
    padding: 60px 0;
    text-align: center;
}
.keys {
    display: flex;
    flex-wrap: wrap;
    gap: 4px 18px;
    margin-top: 8px;
}
.keys span {
    display: flex;
    align-items: center;
    gap: 7px;
}
.keys .fresh {
    margin-left: auto;
}
.keys i {
    width: 14px;
    height: 3px;
    border-radius: 2px;
}
.keys .dot {
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: var(--g-good-fill);
}
.why {
    margin: 0 0 18px;
    padding-top: 16px;
    border-top: 1px solid var(--g-line);
}
h3 {
    margin-bottom: 6px;
    font-size: 13.5px;
    font-weight: 600;
}
.why > div {
    margin-top: 10px;
    font-size: 13px;
}
.why .ends span {
    color: var(--g-ink-2);
}
.bar {
    display: block;
    height: 5px;
    min-width: 4px;
    margin-top: 5px;
    border-radius: 3px;
}
b {
    font-weight: 600;
}
.positions {
    display: flex;
    flex-direction: column;
}
.csv {
    display: flex;
    align-items: center;
    gap: 5px;
}
.split,
.made {
    display: flex;
    gap: 3px;
    height: 10px;
    margin: 16px 0 8px;
}
.split span,
.made span {
    min-width: 3px;
    border-radius: 3px;
    transition: opacity 0.15s;
}
.made {
    margin-top: 24px;
}
.made .v {
    background: var(--g-silver);
}
.made .t {
    background: var(--g-accent);
}
.ends {
    display: flex;
    justify-content: space-between;
    gap: 12px;
}
.list {
    margin: 4px -10px 12px;
}
.g-row {
    transition: opacity 0.15s;
}
.dim {
    opacity: 0.4;
}
.g-row .name,
.g-row .sub,
.g-row .sum {
    display: block;
}
.g-row .name {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.tick {
    font-size: 11.5px;
}
.money {
    text-align: right;
}
.total {
    display: flex;
    justify-content: space-between;
    margin-top: auto;
    padding-top: 14px;
    border-top: 1px solid var(--g-line);
    color: var(--g-ink-2);
}
.race {
    display: grid;
    gap: 16px;
    margin-top: 20px;
}
.track {
    display: block;
    height: 10px;
    margin: 7px 0 5px;
    border-radius: 4px;
    background: var(--g-track);
}
.track i {
    display: block;
    height: 100%;
    border-radius: 4px;
}
.verdict {
    margin-top: 18px;
    font-size: 14px;
    color: var(--g-ink-2);
}
.next {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 14px;
    color: var(--g-ink-2);
}
.next b {
    color: var(--g-ink);
}
.next:hover {
    background: var(--g-raise);
}
.refresh {
    height: 41px;
}
.spin {
    animation: spin 0.9s linear infinite;
}
@keyframes spin {
    to {
        transform: rotate(360deg);
    }
}
@media (max-width: 859.9px) {
    .refresh {
        width: 38px;
        height: 38px;
        padding: 0;
    }
    .refresh span {
        display: none;
    }
}
</style>
