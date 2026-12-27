<script setup lang="ts">
import AddButton from '@/components/gros/AddButton.vue';
import GoalModal from '@/components/gros/GoalModal.vue';
import GrosCoin from '@/components/gros/GrosCoin.vue';
import PaymentsTimeline from '@/components/gros/PaymentsTimeline.vue';
import PeriodSelector from '@/components/gros/PeriodSelector.vue';
import ProgressBar from '@/components/gros/ProgressBar.vue';
import RangeChips from '@/components/gros/RangeChips.vue';
import ResolutionList from '@/components/gros/ResolutionList.vue';
import TimeChart from '@/components/gros/TimeChart.vue';
import TransactionModal from '@/components/gros/TransactionModal.vue';
import { useFocusPanel } from '@/composables/useFocusPanel';
import { useGros } from '@/composables/useGros';
import GrosLayout from '@/layouts/GrosLayout.vue';
import type { CoinFaces } from '@/lib/coin';
import { goalAdvice, goalPct, type GoalPlan as Goal } from '@/lib/goals';
import { rangeChangeLabel } from '@/lib/gros';
import type { WrappedResolution } from '@/lib/wrapped';
import { Head, Link, router } from '@inertiajs/vue3';
import { useLocalStorage } from '@vueuse/core';
import { CircleCheck, Repeat, Tag, TrendingUp, TriangleAlert, X } from 'lucide-vue-next';
import { computed, ref } from 'vue';

interface UpcomingItem {
    name: string;
    amount: number;
    date: string;
    color: string;
    kind: 'subscription' | 'loan';
    from_wage?: boolean;
}
interface NetWorthMonth {
    ym: string;
    label: string;
    from: string;
    to: string;
    cash: number;
    invest: number;
    debt: number;
    assets: number;
    value: number;
    income: number;
    expense: number;
    bought: number;
}
interface BudgetRow {
    id: number;
    category_id: number;
    category_ids: number[];
    name: string | null;
    limit_amount: number;
    period: string;
    spent: number;
    projected: number;
    elapsed: number;
    total: number;
}
/** Na čo sa pozrieť: čísla zo servera, vety sa skladajú tu. */
type Attention = { key: string } & (
    | { kind: 'short'; name: string; date: string; account_id: number; account: string; balance: number; due: number; missing: number }
    | {
          kind: 'pace';
          category_id: number;
          month: string;
          day: number;
          spent: number;
          usual: number;
          skipped: number;
          top: { name: string; amount: number }[];
      }
    | { kind: 'price'; name: string; category_id: number | null; date: string; amount: number; before: number }
    | {
          kind: 'regular';
          name: string;
          amount: number;
          count: number;
          next: string;
          category_id: number | null;
          account_id: number | null;
      }
);
interface Plan {
    configured: boolean;
    incomeIsEstimate: boolean;
    income: number;
    fixed: number;
    savings: number;
    /** Z `savings` podiel, ktorý si z príjmu pýtajú sporiace ciele. */
    goals: number;
    disposable: number;
    spent: number;
    /** Z `spent` výdavky z udalostí — do tempa sa rátajú len raz. */
    eventSpent: number;
    safeToSpend: number;
    dailyLimit: number;
    projectedSpend: number;
    projectedLeftover: number;
    onTrack: boolean;
    daysInMonth: number;
    dayOfMonth: number;
    daysLeft: number;
    monthLabel: string;
    estimateSuggestion: number;
}

interface FlowMonth {
    ym: string;
    label: string;
    income: number;
    expense: number;
}

const props = defineProps<{
    period: { key: string; ref: string | null; from: string | null; to: string | null; label: string; auto: boolean };
    dataRange: { min: string | null; max: string | null };
    accounts: { id: number; name: string }[];
    stats: { netWorth: number; grossWorth: number; assets: number; cash: number; income: number; expense: number; saved: number; savedPct: number };
    prevStats: { label: string; income: number; expense: number; saved: number } | null;
    netWorthSeries: NetWorthMonth[];
    netWorthRange: number;
    netWorthLoans: { name: string; date: string }[];
    reserve: { essential: number; months: number | null; target_months: number; gap: number; progress_pct: number; has_data: boolean };
    attention: Attention[];
    flow: FlowMonth[];
    portfolio: { value: number; cost: number; gain: number; pct: number };
    upcoming: { items: UpcomingItem[]; count: number; total: number; days: number };
    budgets: BudgetRow[];
    goals: Goal[];
    loanOwed: number;
    plan: Plan;
    resolutions: { year: number; items: WrappedResolution[] } | null;
}>();

const { eur, eurS, num, primary, settings, catName, catColor, budgetName, formatDate } = useGros();

// rozpočty a ciele sú na širokej obrazovke v pravom paneli layoutu
const { docked } = useFocusPanel();

const showTxn = ref(false);
const showGoal = ref(false);
const editGoal = ref<Goal | null>(null);
function openGoal(goal: Goal | null) {
    editGoal.value = goal;
    showGoal.value = true;
}

const isEmpty = computed(() => props.accounts.length === 0 && props.stats.netWorth === 0);

function signed(n: number): string {
    return (n > 0 ? '+' : n < 0 ? '−' : '') + eur(Math.abs(n));
}

// ── Čisté imanie ─────────────────────────────────────────────────────────
// Kurzor na grafe (alebo vybraný úsek) mení hlavné číslo, zloženie aj rozklad zmeny.
const hover = ref<number | null>(null);
const span = ref<[number, number] | null>(null);
const reading = computed(() => hover.value !== null || span.value !== null);

const view = computed(() => {
    const series = props.netWorthSeries;
    const [a, b] = span.value ?? [0, hover.value ?? series.length - 1];
    return { series: series.slice(a, b + 1), from: series[a], to: series[b] };
});
const worth = computed(() =>
    reading.value && view.value.to
        ? view.value.to
        : { value: props.stats.netWorth, cash: props.stats.cash, invest: props.portfolio.value, assets: props.stats.assets, debt: props.loanOwed },
);
const worthWhen = computed(() => {
    if (span.value) return `${view.value.from.label} – ${view.value.to.label}`;
    return hover.value !== null ? view.value.to.label : null;
});
const worthChange = computed(() => (props.netWorthSeries.length >= 2 ? view.value.to.value - view.value.from.value : null));
// krátke úseky majú body po dňoch/týždňoch → popis podľa zvoleného úseku
const worthChangeLabel = computed(() => {
    if (span.value) return 'vo vybranom úseku';
    if (hover.value !== null) return `od ${props.netWorthSeries[0].label}`;
    return rangeChangeLabel(props.netWorthRange) ?? `za ${props.netWorthSeries.length} mes.`;
});

const mix = computed(() => {
    const w = worth.value;
    const rows = [
        { label: 'Hotovosť', value: w.cash, color: 'var(--g-silver)', href: '/accounts' },
        { label: 'Investície', value: w.invest, color: 'var(--g-accent)', href: '/investments' },
        { label: 'Majetok', value: w.assets, color: 'var(--g-slate)', href: '/loans' },
    ];
    // riadok ostáva, aj keď je pod kurzorom práve nula — inak by čísla poskakovali
    const everAssets = props.stats.assets > 0 || props.netWorthSeries.some((m) => m.assets > 0);
    return rows.filter((r) => r.label !== 'Majetok' || everAssets);
});
const hasDebt = computed(() => props.loanOwed > 0 || props.netWorthSeries.some((m) => m.debt > 0));

// Z čoho je zmena imania medzi prvým a posledným bodom: hotovosť sa mení len
// príjmami a výdavkami, takže súčet častí je presne zmena imania.
interface NwPart {
    key: 'income' | 'expense' | 'invest' | 'assets' | 'debt';
    label: string;
    value: number;
    note?: string;
}
function nwParts(series: NetWorthMonth[]): NwPart[] {
    const first = series[0];
    const last = series[series.length - 1];
    const rest = series.slice(1);
    const sum = (k: 'income' | 'expense' | 'bought') => rest.reduce((a, m) => a + m[k], 0);
    const invest = last.invest - first.invest;
    const bought = sum('bought');
    return [
        { key: 'income', label: 'Príjmy', value: sum('income') },
        { key: 'expense', label: 'Výdavky', value: -sum('expense') },
        {
            key: 'invest',
            label: 'Investície',
            value: invest,
            note: bought !== 0 ? `cena ${signed(invest - bought)}, ${bought > 0 ? 'nákupy' : 'predaje'} ${signed(bought)}` : undefined,
        },
        { key: 'assets', label: 'Majetok', value: last.assets - first.assets, note: last.assets < first.assets ? 'strata hodnoty' : undefined },
        { key: 'debt', label: first.debt >= last.debt ? 'Splatené dlhy' : 'Nové dlhy', value: first.debt - last.debt },
    ];
}
const worthParts = computed(() => {
    if (props.netWorthSeries.length < 2) return [];
    // riadky aj mierka sú z celého grafu, aby pri prechádzaní rástli len stĺpce
    const all = nwParts(props.netWorthSeries).filter((p) => Math.abs(p.value) >= 0.5);
    const rows = nwParts(view.value.series).filter((p) => all.some((q) => q.key === p.key));
    const max = Math.max(1, ...(span.value ? rows : all).map((p) => Math.abs(p.value)));
    return rows.map((p) => ({ ...p, size: Math.min(50, (Math.abs(p.value) / max) * 50) }));
});

const nwPoints = computed(() => props.netWorthSeries.map((m) => ({ label: m.label, value: m.value })));
function describePoint(i: number): string {
    if (i === 0) return 'Začiatok grafu';
    const pair = props.netWorthSeries.slice(i - 1, i + 1);
    const parts = nwParts(pair).filter((p) => Math.abs(p.value) >= 0.5);
    return [`${signed(pair[1].value - pair[0].value)} oproti ${pair[0].label}`, ...parts.map((p) => `${p.label} ${signed(p.value)}`)].join('\n');
}

// dĺžka grafu — server si voľbu zapamätá
const loadingRange = ref(false);
function setNwRange(months: number) {
    router.get(
        '/dashboard',
        { nw: months },
        {
            preserveScroll: true,
            preserveState: true,
            replace: true,
            only: ['netWorthSeries', 'netWorthRange'],
            onStart: () => (loadingRange.value = true),
            onFinish: () => (loadingRange.value = false),
        },
    );
}
// začiatky úverov: v rozsahu grafu značka, pred ním poznámka pod grafom
const nwMarkers = computed(() =>
    props.netWorthLoans.flatMap((l) => {
        const index = props.netWorthSeries.findIndex((m) => m.from <= l.date && l.date <= m.to);
        return index >= 0 ? [{ index, label: `Začiatok: ${l.name}` }] : [];
    }),
);
const nwLoansBefore = computed(() => {
    const first = props.netWorthSeries[0];
    if (!first) return [];
    // pri „Celé" graf začína prvou transakciou, inak zvoleným úsekom
    const why = props.netWorthRange === 0 ? ' (prvá transakcia)' : '';
    return props.netWorthLoans
        .filter((l) => l.date < first.from)
        .map((l) => `${l.name} beží od ${l.date.slice(5, 7)}/${l.date.slice(0, 4)}, graf začína ${first.label}${why}`.replace(/\.?$/, '.'));
});

// ── Minca: plán míňania ──────────────────────────────────────────────────
const flipped = ref(false);
const over = computed(() => props.plan.safeToSpend < 0);
function coinNum(n: number): string {
    if (settings.value.privacyMode) return '•••';
    return (n < 0 ? '−' : '') + num(Math.abs(n), Math.abs(n) < 100 && settings.value.showDecimals ? 2 : 0);
}
const coin = computed<CoinFaces>(() => ({
    front: {
        value: coinNum(props.plan.dailyLimit),
        unit: 'EUR',
        top: 'DNES MÔŽEŠ MINÚŤ',
        bottom: props.plan.monthLabel.toLocaleUpperCase('sk'),
        days: props.plan.daysInMonth,
        today: props.plan.dayOfMonth,
    },
    back: {
        value: coinNum(props.plan.safeToSpend),
        unit: 'EUR',
        top: over.value ? 'NAD PLÁN' : 'DO KONCA MESIACA',
        bottom: `Z ${coinNum(props.plan.disposable)} EUR VOĽNÝCH`,
        spent: props.plan.disposable > 0 ? props.plan.spent / props.plan.disposable : 1,
    },
}));
const coinLabel = computed(
    () =>
        `Dnes môžeš minúť ${eur(props.plan.dailyLimit)}. ` +
        (over.value ? `Plán je prekročený o ${eur(props.plan.safeToSpend)}.` : `Do konca mesiaca zostáva ${eur(props.plan.safeToSpend)}.`) +
        ' Otočiť mincu.',
);
function days(n: number): string {
    return n === 1 ? '1 deň' : n < 5 ? `${n} dni` : `${n} dní`;
}

// ── Príjmy a výdavky ─────────────────────────────────────────────────────
// začiatkom mesiaca prehľad sám ukazuje uzavretý minulý mesiac
const showsLastMonth = computed(() => props.period.key === 'month' && props.period.auto && props.period.ref !== new Date().toISOString().slice(0, 7));

const flowMax = computed(() => Math.max(1, ...props.flow.flatMap((m) => [m.income, m.expense])));
function inPeriod(m: FlowMonth): boolean {
    const { from, to } = props.period;
    return (!from || from.slice(0, 7) <= m.ym) && (!to || m.ym <= to.slice(0, 7));
}
// prejdením ponad mesiac sa jeho čísla ukážu hneď, kliknutím sa zvolí
const peek = ref<FlowMonth | null>(null);
const flowShown = computed(() =>
    peek.value
        ? { label: peek.value.label, income: peek.value.income, expense: peek.value.expense, saved: peek.value.income - peek.value.expense }
        : { label: props.period.label, income: props.stats.income, expense: props.stats.expense, saved: props.stats.saved },
);
function pickMonth(m: FlowMonth) {
    router.get(
        '/dashboard',
        { period: 'month', ref: m.ym },
        { preserveScroll: true, preserveState: true, replace: true, onSuccess: () => (peek.value = null) },
    );
}

// Medziobdobné zmeny; ušetrené môže byť záporné → rozdiel v €, nie v %
function deltaPct(cur: number, prev: number | undefined): number | null {
    return prev !== undefined && prev > 0 ? ((cur - prev) / prev) * 100 : null;
}
const flowFigures = computed(() => {
    const prev = peek.value ? null : props.prevStats;
    const pct = (n: number | null) => (n === null ? null : `${n >= 0 ? '+' : '−'}${num(Math.abs(n), Math.abs(n) >= 10 ? 0 : 1)} %`);
    const income = deltaPct(flowShown.value.income, prev?.income);
    const expense = deltaPct(flowShown.value.expense, prev?.expense);
    const saved = prev ? flowShown.value.saved - prev.saved : null;
    return [
        { label: 'Príjmy', value: eur(flowShown.value.income), key: 'var(--g-silver)', delta: pct(income), good: (income ?? 0) >= 0 },
        { label: 'Výdavky', value: eur(flowShown.value.expense), key: 'var(--g-accent)', delta: pct(expense), good: (expense ?? 0) <= 0 },
        { label: 'Ušetrené', value: eurS(flowShown.value.saved), key: null, delta: saved === null ? null : signed(saved), good: (saved ?? 0) >= 0 },
    ];
});
const flowRate = computed(() => (flowShown.value.income > 0 ? Math.round((flowShown.value.saved / flowShown.value.income) * 100) : null));

// ── Na čo sa pozrieť ─────────────────────────────────────────────────────
// Len veci, s ktorými sa dá niečo urobiť; najviac tri, aby karta upozorňovala
// a nestal sa z nej ďalší report. Skryté sa pamätá v prehliadači.
const hidden = useLocalStorage<string[]>('gros_attention_hidden', []);
function hide(key: string) {
    hidden.value = [...hidden.value, key].slice(-60);
}
const dayMonth = (iso: string) => `${Number(iso.slice(8, 10))}. ${Number(iso.slice(5, 7))}.`;
const search = (params: Record<string, string>) => `/transactions?${new URLSearchParams(params)}`;

interface Note {
    key: string;
    icon: typeof Tag;
    tone: 'bad' | 'warn' | 'info';
    name: string;
    text: string;
    detail: string;
    side: string;
    href: string;
}
function noteOf(a: Attention): Note {
    if (a.kind === 'short') {
        return {
            key: a.key,
            icon: TriangleAlert,
            tone: 'bad',
            name: a.name,
            text: `${dayMonth(a.date)} nebude z čoho zaplatiť`,
            detail: `Na účte ${a.account} je ${eurS(a.balance)}, do toho dňa z neho odíde ${eur(a.due)}`,
            side: `chýba ${eur(a.missing)}`,
            href: `/accounts/${a.account_id}`,
        };
    }
    if (a.kind === 'pace') {
        const name = catName(a.category_id);
        // keď je to celé z jedného miesta, sumu by len zopakovalo
        const top = a.top.length > 1;
        const parts = [
            top ? `Najviac ${a.top.map((t) => `${t.name} ${eur(t.amount)}`).join(' a ')}` : '',
            a.skipped > 0 ? `${top ? 'bez' : 'Bez'} veľkých nákupov za ${eur(a.skipped)}` : '',
        ];
        return {
            key: a.key,
            icon: TrendingUp,
            tone: 'warn',
            name,
            text: `${eur(a.spent)}, do ${a.day}. dňa to býva ${eur(a.usual)}`,
            detail: parts.filter(Boolean).join(', '),
            side: signed(a.spent - a.usual),
            href: search({ period: 'month', ref: a.month, q: name }),
        };
    }
    if (a.kind === 'price') {
        return {
            key: a.key,
            icon: Tag,
            tone: 'warn',
            name: a.name,
            text: `${eur(a.amount)}, doteraz ${eur(a.before)}`,
            detail: `Zaplatené ${dayMonth(a.date)}, za rok to bude o ${eur((a.amount - a.before) * 12)} viac`,
            side: signed(a.amount - a.before),
            href: search({ period: 'all', q: a.name }),
        };
    }
    const add = new URLSearchParams({ add: a.name, amount: String(a.amount), next: a.next });
    if (a.category_id) add.set('category', String(a.category_id));
    if (a.account_id) add.set('account', String(a.account_id));
    return {
        key: a.key,
        icon: Repeat,
        tone: 'info',
        name: a.name,
        text: `${eur(a.amount)} každý mesiac, nie je v Predplatnom`,
        detail: `${a.count} ${a.count < 5 ? 'platby' : 'platieb'} po sebe. Keď ju pridáš, plán s ňou bude rátať dopredu`,
        side: 'Pridať',
        href: `/subscriptions?${add}`,
    };
}
const notes = computed(() => {
    const open = props.attention.filter((a) => !hidden.value.includes(a.key));
    // pravidelných platieb mimo Predplatného býva viac — stačí po jednej, od najväčšej
    const regular = open.find((a) => a.kind === 'regular');
    return open
        .filter((a) => a.kind !== 'regular' || a === regular)
        .slice(0, 3)
        .map(noteOf);
});

// ── Platby a rezerva ─────────────────────────────────────────────────────
const upcomingAfter = computed(() => props.stats.cash - props.upcoming.total);

const reserveKnown = computed(() => props.reserve.months !== null && props.reserve.has_data);
const reserveTone = computed(() => (props.reserve.progress_pct >= 100 ? 'good' : props.reserve.progress_pct >= 50 ? 'warn' : 'bad'));
// jeden stĺpček mincí = jeden mesiac nevyhnutných výdavkov
const STACK = 10;
const reserveStacks = computed(() => {
    const months = props.reserve.months ?? 0;
    const count = Math.min(24, Math.max(1, Math.ceil(props.reserve.target_months)));
    return Array.from({ length: count }, (_, i) => {
        const part = Math.max(0, Math.min(1, months - i));
        return part >= 1 ? STACK : Math.min(STACK - 1, Math.ceil(part * STACK));
    });
});
const reserveLabel = computed(() => {
    const target = props.reserve.target_months;
    if (props.reserve.gap <= 0) return `Cieľ ${num(target, 0)} mes. nevyhnutných výdavkov máš pokrytý.`;
    return `Do cieľa ${num(target, 0)} mes. chýba ${eur(props.reserve.gap)}.`;
});

// ── Rozpočty a ciele (keď nie sú v pravom paneli) ────────────────────────
const periodLabels: Record<string, string> = { week: 'týždeň', month: 'mesiac', year: 'rok' };
function budgetPct(b: BudgetRow): number {
    return b.limit_amount > 0 ? (b.spent / b.limit_amount) * 100 : 100;
}
function budgetColor(b: BudgetRow): string {
    if (b.spent > b.limit_amount) return '#e8544e';
    if (b.projected > b.limit_amount) return '#e8954e';
    return '#2ba35a';
}
</script>

<template>
    <Head title="Prehľad" />
    <GrosLayout title="Prehľad" subtitle="Tvoje financie na jednom mieste">
        <template #action>
            <AddButton label="Pridať transakciu" @click="showTxn = true" />
        </template>

        <div class="dash gros-rise">
            <section v-if="isEmpty" class="card welcome">
                <h2 class="font-display">Vitaj v Groši</h2>
                <p>Začni pridaním účtu v sekcii <Link href="/accounts">Účty</Link> a potom si zapisuj transakcie. Prehľad sa naplní automaticky.</p>
            </section>

            <div v-else class="grid">
                <!-- Čisté imanie -->
                <section class="card worth" :class="{ alone: !plan.configured }">
                    <header class="worth-head">
                        <div>
                            <p class="label">
                                Čisté imanie<template v-if="worthWhen">
                                    · <b>{{ worthWhen }}</b></template
                                >
                            </p>
                            <p class="hero font-display">{{ eurS(worth.value) }}</p>
                            <p v-if="worthChange !== null" class="delta" :class="worthChange >= 0 ? 'good' : 'bad'">
                                {{ signed(worthChange) }} <span>{{ worthChangeLabel }}</span>
                            </p>
                        </div>
                        <RangeChips v-if="netWorthSeries.length >= 2 || netWorthRange !== 0" :active="netWorthRange" @select="setNwRange" />
                    </header>

                    <TimeChart
                        name="Vývoj čistého imania"
                        v-if="netWorthSeries.length >= 2"
                        v-model:hover="hover"
                        v-model:span="span"
                        class="worth-chart"
                        :class="{ loading: loadingRange }"
                        :points="nwPoints"
                        :markers="nwMarkers"
                        :describe="describePoint"
                    />

                    <div class="worth-foot">
                        <div>
                            <h3>Zloženie</h3>
                            <div class="mix" aria-hidden="true">
                                <span
                                    v-for="m in mix"
                                    :key="m.label"
                                    :style="{ flexGrow: Math.max(0, m.value), background: m.color, minWidth: m.value > 0 ? '3px' : 0 }"
                                ></span>
                            </div>
                            <Link v-for="m in mix" :key="m.label" :href="m.href" class="row">
                                <i :style="{ background: m.color }"></i><span>{{ m.label }}</span
                                ><strong>{{ eurS(m.value) }}</strong>
                            </Link>
                            <Link v-if="hasDebt" href="/loans" class="row">
                                <i class="debt"></i><span>Dlhy</span><strong>{{ worth.debt > 0 ? '−' : '' }}{{ eur(worth.debt) }}</strong>
                            </Link>
                        </div>
                        <div v-if="worthParts.length">
                            <h3>
                                Z čoho je zmena
                                <button v-if="span" type="button" @click="span = null">Zrušiť výber</button>
                                <span v-else class="hint">Potiahni po grafe a vyber úsek</span>
                            </h3>
                            <div v-for="p in worthParts" :key="p.key" class="part">
                                <div class="row">
                                    <span>{{ p.label }}</span>
                                    <div class="axis" aria-hidden="true">
                                        <div
                                            :style="{
                                                width: p.size + '%',
                                                [p.value >= 0 ? 'left' : 'right']: '50%',
                                                background: p.value >= 0 ? 'var(--g-good)' : 'var(--g-bad)',
                                                borderRadius: p.value >= 0 ? '0 3px 3px 0' : '3px 0 0 3px',
                                            }"
                                        ></div>
                                    </div>
                                    <strong>{{ signed(p.value) }}</strong>
                                </div>
                                <small v-if="p.note">{{ p.note }}</small>
                            </div>
                        </div>
                    </div>
                    <p v-for="note in nwLoansBefore" :key="note" class="foot-note">{{ note }}</p>
                </section>

                <!-- Koľko môžem minúť -->
                <section v-if="plan.configured" class="card purse" data-coin-stage>
                    <header class="head">
                        <h2 class="font-display">Koľko môžem minúť</h2>
                        <Link href="/settings/preferences">Upraviť plán</Link>
                    </header>
                    <div class="coin-wrap"><GrosCoin v-model:flipped="flipped" :faces="coin" :accent="primary" :label="coinLabel" /></div>
                    <p class="purse-lead">
                        <template v-if="over"
                            >Prekročené o <strong class="bad">{{ eur(plan.safeToSpend) }}</strong></template
                        >
                        <template v-else
                            >Zostáva <strong>{{ eur(plan.safeToSpend) }}</strong> na {{ days(plan.daysLeft) }}</template
                        >
                    </p>
                    <div class="rows">
                        <div class="row">
                            <span>Mesačný príjem</span><strong>{{ eur(plan.income) }}</strong>
                        </div>
                        <div class="row">
                            <span>Fixné (predplatné, splátky)</span><strong>−{{ eur(plan.fixed) }}</strong>
                        </div>
                        <div v-if="plan.savings > 0" class="row">
                            <span>{{ plan.goals >= plan.savings ? 'Na sporiace ciele' : 'Sporenie' }}</span
                            ><strong>−{{ eur(plan.savings) }}</strong>
                        </div>
                        <small v-if="plan.goals > 0 && plan.goals < plan.savings">z toho na ciele {{ eur(plan.goals) }}</small>
                        <div class="row sum">
                            <span>Voľné na mesiac</span><strong>{{ eurS(plan.disposable) }}</strong>
                        </div>
                        <div class="row">
                            <span>Už minuté</span><strong>−{{ eur(plan.spent) }}</strong>
                        </div>
                        <small v-if="plan.eventSpent > 0">z toho udalosti {{ eur(plan.eventSpent) }}, do tempa sa nerátajú</small>
                    </div>
                    <p class="pace" :class="plan.onTrack ? 'good' : 'bad'">
                        <component :is="plan.onTrack ? CircleCheck : TriangleAlert" :size="16" :stroke-width="2.2" />
                        <span v-if="plan.onTrack">Pri tomto tempe ti na konci mesiaca zostane {{ eurS(plan.projectedLeftover) }}.</span>
                        <span v-else>Pri tomto tempe minieš asi {{ eur(plan.projectedSpend) }} a skončíš na {{ eurS(plan.projectedLeftover) }}.</span>
                    </p>
                    <p v-if="plan.incomeIsEstimate" class="foot-note">
                        Príjem je odhad podľa minulých mesiacov. <Link href="/outlook">Zadať presný</Link>
                    </p>
                </section>

                <!-- Obdobie platí pre dve karty pod ním -->
                <div class="band">
                    <PeriodSelector :period="period" :data-range="dataRange" path="/dashboard" />
                    <p v-if="showsLastMonth">
                        Prvý týždeň v mesiaci ukazujeme celý minulý mesiac, aktuálny od 8. dňa. Šípkou sa prepneš na aktuálny.
                    </p>
                </div>

                <!-- Príjmy a výdavky -->
                <section class="card flow" :class="{ alone: !notes.length }">
                    <header class="head">
                        <h2 class="font-display">Príjmy a výdavky</h2>
                        <span>{{ flowShown.label }}</span>
                    </header>
                    <div class="flow-body">
                        <div class="months" @pointerleave="peek = null">
                            <button
                                v-for="m in flow"
                                :key="m.ym"
                                type="button"
                                :class="{ on: peek ? peek.ym === m.ym : inPeriod(m) }"
                                :aria-label="`${m.label}: príjmy ${eur(m.income)}, výdavky ${eur(m.expense)}`"
                                @pointerenter="$event.pointerType === 'mouse' && (peek = m)"
                                @focus="peek = m"
                                @blur="peek = null"
                                @click="pickMonth(m)"
                            >
                                <span class="bars">
                                    <i :style="{ height: (m.income / flowMax) * 100 + '%', background: 'var(--g-silver)' }"></i>
                                    <i :style="{ height: (m.expense / flowMax) * 100 + '%', background: 'var(--g-accent)' }"></i>
                                </span>
                                <span class="month">{{ m.label }}</span>
                            </button>
                        </div>
                        <div class="figures">
                            <div v-for="f in flowFigures" :key="f.label">
                                <p class="label"><i v-if="f.key" :style="{ background: f.key }"></i>{{ f.label }}</p>
                                <p class="figure font-display">{{ f.value }}</p>
                                <p v-if="f.delta" class="delta" :class="f.good ? 'good' : 'bad'">{{ f.delta }}</p>
                            </div>
                            <p class="figures-note">
                                <template v-if="flowRate !== null">
                                    <Link href="/analytics">Miera úspor {{ num(flowRate) }} %</Link>
                                </template>
                                <template v-if="prevStats && !peek">Zmena oproti: {{ prevStats.label }}</template>
                            </p>
                        </div>
                    </div>
                </section>

                <!-- Na čo sa pozrieť -->
                <section v-if="notes.length" class="card notes">
                    <header class="head"><h2 class="font-display">Na čo sa pozrieť</h2></header>
                    <ul>
                        <li v-for="n in notes" :key="n.key">
                            <Link :href="n.href">
                                <component :is="n.icon" :size="18" :stroke-width="2.1" :class="n.tone" />
                                <p>
                                    <b>{{ n.name }}</b> {{ n.text }}
                                    <small v-if="n.detail">{{ n.detail }}</small>
                                </p>
                                <strong :class="n.tone">{{ n.side }}</strong>
                            </Link>
                            <button type="button" :aria-label="`Skryť: ${n.name}`" title="Skryť" @click="hide(n.key)">
                                <X :size="15" :stroke-width="2.2" />
                            </button>
                        </li>
                    </ul>
                </section>

                <!-- Platby -->
                <section class="card payments">
                    <header class="head">
                        <h2 class="font-display">Platby na {{ upcoming.days }} dní</h2>
                        <span v-if="upcoming.items.length">z účtov {{ eur(upcoming.total) }}</span>
                    </header>
                    <template v-if="upcoming.items.length">
                        <PaymentsTimeline :items="upcoming.items" :days="upcoming.days" />
                        <p class="foot-note">
                            <template v-if="upcoming.count > upcoming.items.length"
                                >A ďalšie: {{ upcoming.count - upcoming.items.length }}.
                            </template>
                            Z hotovosti potom zostane <b :class="{ bad: upcomingAfter < 0 }">{{ eurS(upcomingAfter) }}</b
                            >. <Link href="/outlook">Výhľad na 6 mesiacov</Link>
                        </p>
                    </template>
                    <p v-else class="foot-note">Žiadne platby v najbližších {{ upcoming.days }} dňoch.</p>
                </section>

                <!-- Rezerva -->
                <section class="card reserve">
                    <header class="head">
                        <h2 class="font-display">Rezerva</h2>
                        <Link href="/reserve">Podrobnosti</Link>
                    </header>
                    <template v-if="reserveKnown">
                        <p class="figure font-display">{{ num(reserve.months ?? 0, 1) }} mes.</p>
                        <p class="label">vystačíš z rezervy bez príjmu</p>
                        <div class="stacks" aria-hidden="true" :style="{ '--fill': `var(--g-${reserveTone})` }">
                            <span v-for="(filled, i) in reserveStacks" :key="i"
                                ><i v-for="n in STACK" :key="n" :class="{ on: n > STACK - filled }"></i
                            ></span>
                        </div>
                        <p class="foot-note">{{ reserveLabel }}</p>
                    </template>
                    <p v-else class="foot-note">Zatiaľ je málo dát o výdavkoch.</p>
                </section>

                <template v-if="!docked">
                    <section class="card third">
                        <header class="head">
                            <h2 class="font-display">Rozpočty</h2>
                            <Link href="/budgets">Všetky</Link>
                        </header>
                        <div v-if="budgets.length" class="meters">
                            <div v-for="b in budgets" :key="b.id">
                                <div class="row">
                                    <i :style="{ background: catColor(b.category_id) }"></i>
                                    <span
                                        >{{ budgetName(b)
                                        }}<small v-if="b.period !== 'month'"> · {{ periodLabels[b.period] ?? b.period }}</small></span
                                    >
                                    <strong
                                        >{{ eur(b.spent) }} <small>/ {{ eur(b.limit_amount) }}</small></strong
                                    >
                                </div>
                                <ProgressBar :pct="budgetPct(b)" :color="budgetColor(b)" :height="6" />
                                <small v-if="b.spent > b.limit_amount" class="bad">Prekročené o {{ eur(b.spent - b.limit_amount) }}</small>
                                <small v-else-if="b.projected > b.limit_amount" class="warn">Pri tomto tempe skončíš na {{ eur(b.projected) }}</small>
                            </div>
                        </div>
                        <p v-else class="foot-note">Zatiaľ žiadne. <Link href="/budgets">Nastaviť limity pre kategórie</Link></p>
                    </section>

                    <section v-if="resolutions" class="card third">
                        <header class="head">
                            <h2 class="font-display">Ciele na rok {{ resolutions.year }}</h2>
                            <Link href="/wrapped">Wrapped</Link>
                        </header>
                        <div style="margin-top: 16px"><ResolutionList :items="resolutions.items" compact /></div>
                    </section>

                    <section class="card third">
                        <header class="head">
                            <h2 class="font-display">Sporiace ciele</h2>
                            <button type="button" @click="openGoal(null)">Pridať cieľ</button>
                        </header>
                        <div v-if="goals.length" class="meters">
                            <button v-for="g in goals" :key="g.id" type="button" @click="openGoal(g)">
                                <div class="row">
                                    <i :style="{ background: g.color }"></i>
                                    <span
                                        >{{ g.name }}<small v-if="g.deadline"> · do {{ formatDate(g.deadline) }}</small></span
                                    >
                                    <strong>{{ num(goalPct(g)) }} %</strong>
                                </div>
                                <ProgressBar :pct="goalPct(g)" :color="g.color" :height="6" />
                                <small
                                    >{{ eur(g.saved_amount) }} z {{ eur(g.target_amount)
                                    }}<template v-if="g.remaining > 0">, zostáva {{ eur(g.remaining) }}</template
                                    ><template v-if="g.deadline && goalAdvice(g)">, {{ goalAdvice(g) }}</template></small
                                >
                            </button>
                        </div>
                        <p v-else class="foot-note">Pomenuj si, na čo šetríš, a sleduj priebeh.</p>
                    </section>
                </template>
            </div>
        </div>

        <TransactionModal v-if="showTxn" :accounts="accounts" @close="showTxn = false" />
        <GoalModal v-if="showGoal" :goal="editGoal" @close="showGoal = false" />
    </GrosLayout>
</template>

<style scoped>
.dash {
    container-type: inline-size;
    font-size: 13.5px;
    font-weight: 500;
    color: var(--g-ink);
}
.grid {
    display: grid;
    grid-template-columns: repeat(12, minmax(0, 1fr));
    gap: 14px;
}
.grid > * {
    grid-column: 1 / -1;
}
.card {
    display: flex;
    flex-direction: column;
    background: var(--g-card);
    border-radius: 20px;
    padding: 18px;
    box-shadow: var(--g-shadow);
}
.good {
    color: var(--g-good);
}
.warn {
    color: var(--g-warn);
}
.bad {
    color: var(--g-bad);
}
.info {
    color: var(--g-accent);
}

/* spoločné časti kariet */
.head {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 12px;
}
.head h2 {
    font-size: 16px;
    font-weight: 700;
    letter-spacing: -0.2px;
}
.head > :not(h2) {
    font-size: 12.5px;
    font-weight: 500;
    color: var(--g-ink-3);
    white-space: nowrap;
}
.head a:hover,
.head button:hover,
.foot-note a:hover,
.figures-note a:hover {
    color: var(--g-ink);
}
.label {
    font-size: 13px;
    color: var(--g-ink-2);
}
.label b {
    font-weight: 600;
    color: var(--g-ink);
}
.figure {
    font-size: 23px;
    font-weight: 700;
    letter-spacing: -0.6px;
    line-height: 1.2;
    white-space: nowrap;
}
.delta {
    font-size: 13px;
    font-weight: 600;
}
.delta span {
    font-weight: 500;
    color: var(--g-ink-3);
}
.row {
    display: flex;
    align-items: center;
    gap: 9px;
    padding: 5px 0;
}
.row > i,
.label i {
    width: 9px;
    height: 9px;
    border-radius: 3px;
    flex-shrink: 0;
}
.row > span {
    flex: 1;
    min-width: 0;
    color: var(--g-ink-2);
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.row > strong {
    font-weight: 600;
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
}
a.row:hover > span {
    color: var(--g-ink);
}
.dash small {
    font-size: 12px;
    font-weight: 500;
}
.dash small:not(.bad, .warn) {
    color: var(--g-ink-3);
}
.foot-note {
    margin-top: 12px;
    font-size: 12.5px;
    color: var(--g-ink-3);
}
.foot-note b {
    font-weight: 600;
}
.foot-note b:not(.bad) {
    color: var(--g-ink);
}
.foot-note a,
.figures-note a {
    text-decoration: underline;
    text-underline-offset: 3px;
    text-decoration-color: var(--g-line);
}

.welcome {
    align-items: center;
    padding: 34px 24px;
    text-align: center;
}
.welcome h2 {
    font-size: 21px;
    font-weight: 800;
}
.welcome p {
    margin-top: 6px;
    max-width: 46ch;
    color: var(--g-ink-2);
}
.welcome a {
    color: var(--g-ink);
    text-decoration: underline;
}

/* čisté imanie */
.worth-head {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-start;
    justify-content: space-between;
    gap: 14px;
}
.hero {
    margin: 2px 0;
    font-size: clamp(34px, 6cqw, 50px);
    font-weight: 700;
    letter-spacing: -0.035em;
    line-height: 1.1;
    white-space: nowrap;
}
.worth-chart {
    margin-top: 14px;
    transition: opacity 0.2s;
}
.worth-chart.loading {
    opacity: 0.45;
}
.worth-foot {
    display: grid;
    gap: 20px 34px;
    margin-top: 18px;
    padding-top: 16px;
    border-top: 1px solid var(--g-line);
}
.worth-foot h3 {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 10px;
    margin-bottom: 8px;
    font-size: 13px;
    font-weight: 600;
}
.worth-foot h3 > * {
    font-size: 12px;
    font-weight: 500;
    color: var(--g-ink-3);
}
.worth-foot h3 button {
    color: var(--g-accent);
}
.mix {
    display: flex;
    gap: 2px;
    height: 10px;
    margin: 12px 0 8px;
}
.mix span {
    flex-basis: 0;
    border-radius: 3px;
}
.row > i.debt {
    background: none;
    border: 2px solid var(--g-bad);
}
.part .row > span {
    flex: 0 0 86px;
}
.part .row > strong {
    flex: 0 0 96px;
    text-align: right;
}
.part small {
    display: block;
    margin: -4px 0 3px 95px;
}
.axis {
    position: relative;
    flex: 1;
    min-width: 40px;
    height: 8px;
}
.axis::before {
    content: '';
    position: absolute;
    inset: -7px auto -7px 50%;
    width: 1px;
    background: var(--g-line);
}
.axis div {
    position: absolute;
    top: 0;
    height: 100%;
}
@media (hover: none) {
    .hint {
        display: none;
    }
}

/* minca */
.coin-wrap {
    width: min(100%, 292px);
    margin: 10px auto 8px;
}
.purse-lead {
    text-align: center;
    font-size: 15px;
    color: var(--g-ink-2);
}
.purse-lead strong {
    font-weight: 600;
}
.purse-lead strong:not(.bad) {
    color: var(--g-ink);
}
.rows {
    margin-top: 14px;
    padding-top: 9px;
    border-top: 1px solid var(--g-line);
}
.rows .row {
    padding: 3.5px 0;
}
.rows .sum > * {
    color: var(--g-ink);
    font-weight: 600;
}
.pace {
    display: flex;
    gap: 9px;
    margin-top: auto;
    padding-top: 12px;
    font-size: 13px;
    line-height: 1.45;
}
.pace svg {
    flex-shrink: 0;
    margin-top: 1px;
}
.pace + .foot-note {
    margin-top: 6px;
}

/* obdobie + príjmy a výdavky */
.band {
    margin-top: 12px;
}
.band p {
    margin-top: 8px;
    font-size: 12.5px;
    color: var(--g-ink-3);
}
.flow-body {
    display: grid;
    gap: 20px 30px;
    margin-top: 16px;
    flex: 1;
}
.months {
    display: flex;
    gap: 4px;
    min-height: 176px;
}
.months button {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 8px;
    padding: 10px 2px 7px;
    border-radius: 12px;
    transition: background 0.15s;
}
.months button.on {
    background: var(--g-raise);
}
.months button:focus-visible {
    outline: 2px solid var(--g-accent);
}
.bars {
    flex: 1;
    display: flex;
    align-items: flex-end;
    justify-content: center;
    gap: 2px;
    opacity: 0.42;
    transition: opacity 0.15s;
}
.on .bars {
    opacity: 1;
}
.bars i {
    width: min(14px, 34%);
    border-radius: 4px 4px 0 0;
    transition: height 0.5s cubic-bezier(0.3, 0.7, 0.2, 1);
}
.month {
    font-size: 12px;
    color: var(--g-ink-3);
    white-space: nowrap;
}
.on .month {
    color: var(--g-ink);
}
.figures {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(130px, 1fr));
    align-content: center;
    gap: 14px 20px;
}
.figures .label {
    display: flex;
    align-items: center;
    gap: 7px;
}
.figures-note {
    grid-column: 1 / -1;
    display: flex;
    flex-direction: column;
    gap: 3px;
    font-size: 12.5px;
    color: var(--g-ink-3);
}

/* na čo sa pozrieť */
.notes ul {
    margin-top: 8px;
}
.notes li {
    display: flex;
    align-items: flex-start;
    gap: 4px;
    line-height: 1.5;
}
.notes li + li {
    border-top: 1px solid var(--g-line);
}
.notes li a {
    flex: 1;
    min-width: 0;
    display: flex;
    gap: 12px;
    padding: 13px 0;
}
.notes li svg {
    flex-shrink: 0;
    margin-top: 1px;
}
.notes li p {
    flex: 1;
    min-width: 0;
    overflow-wrap: anywhere;
}
.notes li b {
    font-weight: 600;
}
.notes li a:hover b {
    text-decoration: underline;
    text-underline-offset: 3px;
}
.notes li small {
    display: block;
}
.notes li strong {
    font-weight: 600;
    white-space: nowrap;
}
.notes li button {
    display: grid;
    place-items: center;
    width: 30px;
    height: 30px;
    margin: 8px -9px 0 0;
    border-radius: 9px;
    color: var(--g-ink-3);
}
.notes li button:hover {
    background: var(--g-raise);
    color: var(--g-ink);
}
.notes li button svg {
    margin: 0;
}

/* rezerva */
.reserve .figure {
    margin-top: 12px;
    font-size: 30px;
}
.stacks {
    display: flex;
    align-items: flex-end;
    gap: 10px;
    margin-top: auto;
    padding-top: 18px;
}
.stacks span {
    flex: 0 1 96px;
    display: grid;
    gap: 3px;
}
.stacks i {
    height: 10px;
    border-radius: 4px;
    background: var(--g-track);
}
.stacks i.on {
    background: var(--fill);
}
/* mince v stĺpčeku nesedia presne na sebe */
.stacks i:nth-child(3n + 1) {
    transform: translateX(2px);
}
.stacks i:nth-child(4n + 2) {
    transform: translateX(-2px);
}

/* rozpočty a ciele */
.meters {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 15px;
    margin-top: 14px;
}
.meters > * {
    display: block;
    width: 100%;
    text-align: left;
}
.meters .row {
    padding: 0 0 7px;
}
.meters .row > span {
    color: var(--g-ink);
}
.meters > * > small {
    display: block;
    margin-top: 5px;
}

/* na mobile sa prepínač rozsahu zmestí do jedného riadka */
@container (max-width: 420px) {
    .worth-head > :last-child {
        gap: 3px !important;
    }
    .worth-head > :last-child :deep(button) {
        padding: 5px 8px !important;
    }
}
@container (min-width: 560px) {
    .card {
        padding: 22px;
    }
    .worth-foot {
        grid-template-columns: minmax(0, 0.8fr) minmax(0, 1fr);
    }
    .flow-body {
        grid-template-columns: minmax(0, 1.25fr) minmax(0, 1fr);
    }
    .figures {
        grid-template-columns: 1fr;
    }
    .figures > div {
        display: grid;
        grid-template-columns: 1fr auto;
        align-items: baseline;
        column-gap: 10px;
    }
    .figures > div .figure {
        grid-row: 2;
    }
    .figures > div .delta {
        grid-row: 2;
    }
}
/* minca vedľa čísel, kým nemá vlastný stĺpec */
@container (min-width: 560px) and (max-width: 939.9px) {
    .purse {
        display: grid;
        grid-template-columns: 250px minmax(0, 1fr);
        column-gap: 36px;
    }
    .purse > .head,
    .purse > .pace,
    .purse > .foot-note {
        grid-column: 1 / -1;
    }
    .coin-wrap {
        grid-row: 2 / span 2;
    }
    .purse-lead {
        align-self: end;
        text-align: left;
    }
}
@container (min-width: 720px) {
    .grid > .third {
        grid-column: span 6;
    }
    .grid > .payments {
        grid-column: span 7;
    }
    .grid > .reserve {
        grid-column: span 5;
    }
}
@container (min-width: 940px) {
    .grid > .worth:not(.alone),
    .grid > .payments {
        grid-column: span 8;
    }
    .grid > .purse,
    .grid > .reserve,
    .grid > .third {
        grid-column: span 4;
    }
    .grid > .flow:not(.alone) {
        grid-column: span 7;
    }
    .grid > .notes {
        grid-column: span 5;
    }
}
</style>
