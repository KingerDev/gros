<script setup lang="ts">
import GoalDepositModal from '@/components/gros/GoalDepositModal.vue';
import GoalModal from '@/components/gros/GoalModal.vue';
import ProgressBar from '@/components/gros/ProgressBar.vue';
import RangeInput from '@/components/gros/RangeInput.vue';
import TimeChart from '@/components/gros/TimeChart.vue';
import { useGros } from '@/composables/useGros';
import GrosLayout from '@/layouts/GrosLayout.vue';
import { addDays, parseDay } from '@/lib/days';
import { goalPct, type GoalPlan } from '@/lib/goals';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, nextTick, ref } from 'vue';

interface Month {
    ym: string;
    date: string;
    expected: number;
    received: number;
    rest: number;
    low: number;
    source: 'own' | 'last_year' | 'average' | 'setting' | 'none';
    reference: number | null;
}
type Goal = GoalPlan & { missing: number | null; ready_on: string | null };
/** Veľký výdavok, ktorý sa zrejme nezopakuje. */
interface OneOff {
    id: number;
    date: string;
    category_id: number | null;
    note: string | null;
    amount: number;
    recurring: boolean;
}
interface Sourced {
    value: number;
    source: 'own' | 'retirement' | 'average';
}

const props = defineProps<{
    outlook: {
        has_data: boolean;
        cash: number;
        from: string;
        to: string;
        income: { months: Month[]; average: number; weakest: number | null; strongest: number | null; count: number; cautious: boolean };
        habits: { months: number; everyday: number; housing: number; events: number; invest_share: number; invest: number; one_offs: OneOff[] };
        payments: { date: string; name: string; amount: number; kind: 'subscription' | 'loan' | 'lent' | 'event'; yearly: boolean }[];
        flows: Record<'income' | 'low' | 'spend' | 'fixed' | 'invest' | 'invest_low', number[]>;
        goal_line: number[];
        goals: Goal[];
    };
    after: {
        income: Sourced;
        housing: Sourced;
        extra: number;
        everyday: number;
        events: number;
        subscriptions: number;
        loans: { name: string; payment: number; until: string | null }[];
        months: number;
        wage: { year: number; net: number };
        rent: { amount: number; source: string };
    };
    lastIncome: { amount: number; date: string } | null;
    /** Pevný príjem z Nastavení; na Prehľade prebíja odhad mesiaca. */
    fixedIncome: number | null;
}>();

const { eur, eurS, num, formatDate, catName } = useGros();

const fmtMonth = new Intl.DateTimeFormat('sk-SK', { month: 'long', year: 'numeric' });
const monthName = (iso: string) => fmtMonth.format(parseDay(iso));
/** Po predložke: „do mája 2030". Druhý pád dá len dátum aj s dňom. */
const fmtDay = new Intl.DateTimeFormat('sk-SK', { day: 'numeric', month: 'long', year: 'numeric' });
const monthOf = (iso: string) => fmtDay.format(parseDay(iso)).replace(/^\d+\.\s*/, '');

// ── Zostatok po dňoch ────────────────────────────────────────────────────
// Bod 0 je dnešok, bod i je deň, ktorého toky sú na indexe i − 1.
const dates = computed(() => [props.outlook.from, ...props.outlook.flows.income.map((_, i) => addDays(props.outlook.from, i + 1))]);
const investing = ref(true);

function balance(income: number[], invest: number[]): number[] {
    const { spend, fixed } = props.outlook.flows;
    const out = [props.outlook.cash];
    income.forEach((v, i) => out.push(out[i] + v - spend[i] - fixed[i] - (investing.value ? invest[i] : 0)));
    return out;
}
const usual = computed(() => balance(props.outlook.flows.income, props.outlook.flows.invest));
const cautious = computed(() => balance(props.outlook.flows.low, props.outlook.flows.invest_low));
const saved = computed(() => props.outlook.goals.reduce((s, g) => s + g.saved_amount, 0));
const goalLine = computed(() => [saved.value, ...props.outlook.goal_line]);
const hasGoalLine = computed(() => goalLine.value.at(-1)! > 0);

// ── Väčší nákup: kedy naň bude ───────────────────────────────────────────
const buy = ref(0);
const buyMax = computed(() => Math.max(500, Math.ceil(Math.max(props.outlook.cash, props.outlook.income.average * 3, ...usual.value) / 100) * 100));
/** Prvý deň, po ktorom už na nič iné chýbať nebude: ani na platby, ani na ciele. */
function firstDay(series: number[]): number | null {
    let least = Infinity;
    let found: number | null = null;
    for (let i = series.length - 1; i >= 0; i--) {
        least = Math.min(least, series[i] - goalLine.value[i]);
        if (least < buy.value - 0.005) break;
        found = i;
    }
    return found;
}
/** Najviac, čo sa dá minúť hneď dnes a na všetko ďalšie to ešte vyjde. */
const spare = (series: number[]) => Math.max(0, Math.min(...series.map((v, i) => v - goalLine.value[i])));
const buyDay = computed(() => ({ usual: firstDay(usual.value), cautious: firstDay(cautious.value) }));
const whenBuy = (i: number | null) => (i === null ? `do ${formatDate(props.outlook.to)} nie` : i === 0 ? 'hneď' : `od ${formatDate(dates.value[i])}`);

const spent = (series: number[]) => (buy.value > 0 ? series.map((v, i) => (i >= (buyDay.value.usual ?? 0) ? v - buy.value : v)) : series);
const shownUsual = computed(() => spent(usual.value));
const shownCautious = computed(() => spent(cautious.value));

function lowest(series: number[]) {
    const value = Math.min(...series);
    return { index: series.indexOf(value), value };
}
const low = computed(() => lowest(shownUsual.value));
const lowCautious = computed(() => lowest(shownCautious.value));
/** Pod nulu sa dá dostať aj skôr než v najnižšom bode. */
const emptyOn = computed(() => shownCautious.value.findIndex((v) => v < 0));

const hover = ref<number | null>(null);
const at = computed(() => hover.value ?? low.value.index);
const points = computed(() =>
    shownUsual.value.map((value, i) => ({ value, label: `${Number(dates.value[i].slice(8))}. ${Number(dates.value[i].slice(5, 7))}.` })),
);
const paymentsOn = computed(() => {
    const map = new Map<string, { name: string; amount: number }[]>();
    for (const p of props.outlook.payments) map.set(p.date, [...(map.get(p.date) ?? []), p]);
    return map;
});
function describe(i: number): string {
    const lines = [i ? formatDate(dates.value[i]) : 'Dnes', `Na účtoch ${eurS(shownUsual.value[i])}`];
    if (i > 0) {
        const income = props.outlook.flows.income[i - 1];
        if (income > 0) lines.push(`Príde ${eur(income)}`);
        for (const p of paymentsOn.value.get(dates.value[i]) ?? []) lines.push(`${p.name} ${p.amount < 0 ? '+' : '−'}${eur(p.amount)}`);
    }
    return lines.join('\n');
}

// ── Príjem po mesiacoch ──────────────────────────────────────────────────
const editing = ref<string | null>(null);
const draft = ref('');
const saving = ref(false);
const input = ref<HTMLInputElement[] | null>(null);
function edit(m: Month) {
    editing.value = m.ym;
    draft.value = String(Math.round(m.expected * 100) / 100).replace('.', ',');
    nextTick(() => input.value?.[0]?.select());
}
function saveMonth(ym: string, amount: number | null) {
    saving.value = true;
    router.post(
        '/outlook/income',
        { month: ym, amount },
        { preserveScroll: true, onSuccess: () => (editing.value = null), onFinish: () => (saving.value = false) },
    );
}
function submitMonth(ym: string) {
    const text = draft.value.replace(/\s/g, '').replace(',', '.');
    const amount = parseFloat(text);
    if (text !== '' && !(amount >= 0)) return;
    saveMonth(ym, text === '' ? null : amount);
}
function origin(m: Month): string {
    if (m.received > 0 && m.rest <= 0) return 'už prišlo';
    const came = m.received > 0 ? `zatiaľ prišlo ${eur(m.received)}, ` : '';
    if (m.source === 'own') return `${came}tvoje číslo${m.reference !== null ? `, pred rokom ${eur(m.reference)}` : ''}`;
    return (
        came +
        { last_year: 'ako pred rokom', average: 'priemer posledných mesiacov', setting: 'z nastavení', none: 'nie je z čoho odhadnúť' }[m.source]
    );
}
const topMonth = computed(() => Math.max(1, ...props.outlook.income.months.map((m) => m.expected)));

// ── Jednorazové výdavky ──────────────────────────────────────────────────
const oneOffs = computed(() => props.outlook.habits.one_offs);
const skipped = computed(() => oneOffs.value.filter((o) => !o.recurring).reduce((s, o) => s + o.amount, 0));
function toggleOneOff(o: OneOff) {
    saving.value = true;
    router.post('/outlook/one-off', { id: o.id, recurring: !o.recurring }, { preserveScroll: true, onFinish: () => (saving.value = false) });
}

// ── Ciele ────────────────────────────────────────────────────────────────
const goalModal = ref(false);
const editGoal = ref<Goal | null>(null);
const deposit = ref(false);
/** Koľko si z príjmu pýtajú všetky ciele naraz. */
const planned = computed(() => props.outlook.goals.filter((g) => g.in_plan));
const plannedPct = computed(() => Math.round(planned.value.reduce((s, g) => s + (g.share ?? 0), 0) * 100));
const openGoals = computed(() => props.outlook.goals.filter((g) => g.remaining > 0));
function openGoal(g: Goal | null) {
    editGoal.value = g;
    goalModal.value = true;
}
function plan(g: Goal): string {
    const pct = `${num((g.share ?? 0) * 100)} %`;
    if (g.status === 'ok') {
        return g.most! - g.least! > 1 ? `V slabšom mesiaci je to ${eur(g.least!)}, v silnejšom ${eur(g.most!)}.` : `To je ${eur(g.most!)} mesačne.`;
    }
    if (g.status === 'hard')
        return `Do termínu by naň muselo ísť ${pct} príjmu. Skús neskorší termín alebo menšiu sumu; do mesačného plánu ho zatiaľ nerátam.`;
    if (g.status === 'late') return 'Termín už prešiel. Posuň ho a prepočítam, koľko odkladať.';
    if (g.status === 'no_income') return 'Do termínu už žiadny príjem nečakám.';
    if (g.status === 'done') return '';
    return 'Daj mu termín a dozvieš sa, koľko z príjmu naň odkladať.';
}
function fits(g: Goal): { text: string; tone: string } | null {
    if (g.missing === null || g.status === 'done') return null;
    if (g.missing <= 0) return { text: 'peniaze naň budú', tone: 'good' };
    return { text: `chýba ${eur(g.missing)}${g.ready_on ? `, vyjde ${formatDate(g.ready_on)}` : ''}`, tone: 'warn' };
}

// ── Mesiac po škole ──────────────────────────────────────────────────────
const wage = ref(props.after.income.value);
const housing = ref(props.after.housing.value);
const extra = ref(props.after.extra);
const loansSum = computed(() => props.after.loans.reduce((s, l) => s + l.payment, 0));
const afterRows = computed(() =>
    [
        { label: 'Bývanie', amount: housing.value },
        { label: 'Bežné míňanie ako dnes', amount: props.after.everyday },
        { label: 'Jedlo a domácnosť navyše', amount: extra.value },
        { label: 'Predplatné', amount: props.after.subscriptions },
        ...props.after.loans.map((l) => ({ label: l.until ? `${l.name}, do ${monthOf(l.until)}` : l.name, amount: l.payment })),
        { label: 'Dovolenky a iné udalosti', amount: props.after.events },
    ].filter((r) => r.amount > 0),
);
const afterCosts = computed(() => afterRows.value.reduce((s, r) => s + r.amount, 0));
const left = computed(() => wage.value - afterCosts.value);
const lastLoan = computed(() => {
    const ends = props.after.loans.map((l) => l.until);
    return ends.length && ends.every((d) => d) ? (ends as string[]).sort().at(-1)! : null;
});
const afterDirty = computed(
    () => wage.value !== props.after.income.value || housing.value !== props.after.housing.value || extra.value !== props.after.extra,
);
const sourceNote = (s: Sourced, average: string) =>
    s.source === 'average' ? average : s.source === 'retirement' ? 'Z tvojho plánu v Dôchodku.' : '';
function saveAfter() {
    saving.value = true;
    router.post(
        '/outlook/after',
        { income: wage.value, housing: housing.value, extra: extra.value },
        { preserveScroll: true, onFinish: () => (saving.value = false) },
    );
}

// ── Z čoho sa to počíta ──────────────────────────────────────────────────
const h = computed(() => props.outlook.habits);
const paid = (kind: string) => props.outlook.payments.filter((p) => p.kind === kind).reduce((s, p) => s + p.amount, 0);
const inputRows = computed(() =>
    [
        { label: 'Dnes na účtoch', value: eurS(props.outlook.cash), note: 'Súčet všetkých účtov.' },
        {
            label: 'Príjem',
            value: `${eur(props.outlook.income.average)}/mes.`,
            note: 'Toto je len priemer. Výhľad berie každý mesiac tak, ako dopadol pred rokom, alebo tvoje číslo.',
        },
        {
            label: 'Bežné míňanie',
            value: `${eur(h.value.everyday)}/mes.`,
            note: `Priemer za ${h.value.months} mes. bez jednorazových výdavkov, udalostí, splátok a predplatného.`,
        },
        { label: 'Predplatné do konca výhľadu', value: eur(paid('subscription')), note: 'Podľa dátumov, ročné platby naraz v ich mesiaci.' },
        { label: 'Splátky do konca výhľadu', value: eur(paid('loan')), note: 'Podľa dátumov z Úverov, kým nie sú splatené.' },
        paid('lent') < 0 ? { label: 'Vrátia ti', value: eur(paid('lent')), note: 'Splátky peňazí, ktoré máš požičané.' } : null,
        paid('event')
            ? { label: 'Naplánované udalosti', value: eur(paid('event')), note: 'Čo zostáva z rozpočtu udalostí, ktoré ešte len prídu.' }
            : h.value.events > 0
              ? {
                    label: 'Dovolenky a iné udalosti',
                    value: 'nerátajú sa',
                    note: `V priemere vychádzajú na ${eur(h.value.events)} mesačne. Naplánuj udalosť s rozpočtom a do výhľadu pribudne.`,
                }
              : null,
        h.value.invest_share > 0
            ? {
                  label: 'Vklady do investícií',
                  value: `${num(h.value.invest_share * 100)} % príjmu`,
                  note: 'Toľko z príjmu tam išlo doteraz. V slabšom mesiaci menej, v silnejšom viac.',
              }
            : null,
        props.outlook.income.cautious
            ? {
                  label: 'Opatrný odhad',
                  value: `${eur(props.outlook.income.months.reduce((s, m) => s + m.low, 0))} spolu`,
                  note: 'Toľko prišlo v najhorších po sebe idúcich mesiacoch, aké si mal. Mesiace s tvojím číslom ostávajú.',
              }
            : null,
    ].filter((r) => r !== null),
);
</script>

<template>
    <Head title="Výhľad" />
    <GrosLayout title="Výhľad" subtitle="Koľko budeš mať na účtoch a či vyjdú ciele">
        <div class="g-page gros-rise">
            <div v-if="!outlook.has_data" class="g-card g-empty">
                <strong>Zatiaľ nie je z čoho hľadieť dopredu</strong>
                <p>
                    Výhľad potrebuje aspoň jeden celý mesiac príjmov a výdavkov. Čím dlhšie zapisuješ, tým lepšie odhadne slabšie a silnejšie mesiace.
                </p>
                <Link href="/transactions" class="g-btn primary">Zapísať transakciu</Link>
            </div>

            <div v-else class="g-grid">
                <section class="g-card">
                    <div class="top">
                        <div>
                            <p class="g-lead">
                                <template v-if="hover !== null">{{ hover === 0 ? 'Dnes na účtoch' : `Na účtoch ${formatDate(dates[at])}` }}</template>
                                <template v-else-if="low.index === 0">Pod dnešný zostatok neklesneš</template>
                                <template v-else>Najnižšie budeš {{ formatDate(dates[low.index]) }}</template>
                            </p>
                            <p class="g-hero" :class="{ 'g-bad': shownUsual[at] < 0 }">{{ eurS(shownUsual[at]) }}</p>
                            <p v-if="outlook.income.cautious" class="g-note">
                                <template v-if="hover !== null">Keby prišli len slabé mesiace, {{ eurS(shownCautious[at]) }}.</template>
                                <template v-else-if="emptyOn >= 0">
                                    <span class="g-warn">Keby prišli len slabé mesiace, peniaze dôjdu {{ formatDate(dates[emptyOn]) }}.</span>
                                </template>
                                <template v-else-if="low.value - lowCautious.value < 1">Aj keby prišli len slabé mesiace, nižšie to nebude.</template>
                                <template v-else>
                                    Keby prišli len slabé mesiace, najnižšie by to bolo {{ eurS(lowCautious.value) }} ({{
                                        formatDate(dates[lowCautious.index])
                                    }}).
                                </template>
                            </p>
                        </div>
                        <div class="g-stats">
                            <div>
                                <p>Dnes</p>
                                <p class="g-figure">{{ eurS(outlook.cash) }}</p>
                            </div>
                            <div>
                                <p>{{ formatDate(outlook.to) }}</p>
                                <p class="g-figure">{{ eurS(shownUsual.at(-1)!) }}</p>
                            </div>
                        </div>
                    </div>
                    <TimeChart
                        v-model:hover="hover"
                        style="margin-top: 18px"
                        :points="points"
                        :lines="hasGoalLine ? [{ values: goalLine }] : []"
                        :band="outlook.income.cautious ? { lo: shownCautious, hi: shownUsual } : null"
                        :dots="[{ index: low.index, color: low.value < 0 ? 'var(--g-bad-fill)' : 'var(--g-warn-fill)' }]"
                        :height="260"
                        from-zero
                        name="Zostatok na účtoch na šesť mesiacov"
                        :describe="describe"
                    />
                    <div class="under">
                        <p class="keys g-note">
                            <span><i style="background: var(--g-accent)"></i>príjem ako pred rokom</span>
                            <span v-if="outlook.income.cautious"><i class="wide"></i>až po samé slabé mesiace</span>
                            <span v-if="hasGoalLine"><i style="background: var(--g-silver)"></i>z toho patrí cieľom</span>
                        </p>
                        <button
                            v-if="outlook.habits.invest_share > 0"
                            type="button"
                            class="g-chip"
                            :class="{ on: investing }"
                            :aria-pressed="investing"
                            @click="investing = !investing"
                        >
                            {{ investing ? 'Aj s vkladmi do investícií' : 'Bez vkladov do investícií' }}
                        </button>
                    </div>
                    <p v-if="hasGoalLine && hover === null && low.value < goalLine[low.index]" class="say g-warn">
                        Na ciele má byť vtedy odložených {{ eur(goalLine[low.index]) }}, takže by si z nich míňal.
                    </p>
                </section>

                <section class="g-card c7">
                    <div class="g-head">
                        <h2>Koľko príde</h2>
                        <span v-if="outlook.income.weakest !== null"
                            >za {{ outlook.income.count }} mes. od {{ eur(outlook.income.weakest) }} do {{ eur(outlook.income.strongest!) }}</span
                        >
                    </div>
                    <p class="g-note" style="margin-top: 4px">Keď o mesiaci vieš viac, prepíš ho. Prepočíta sa výhľad aj ciele.</p>
                    <p v-if="fixedIncome !== null && outlook.income.cautious" class="g-note g-warn" style="margin-top: 6px">
                        Koľko môžeš minúť sa na Prehľade ráta z pevného príjmu {{ eur(fixedIncome) }}, ktorý máš v
                        <Link href="/settings/preferences">Nastaveniach</Link>. Keď ho vymažeš, bude sa riadiť týmito mesiacmi.
                    </p>
                    <div class="months">
                        <div v-for="m in outlook.income.months" :key="m.ym" class="month">
                            <form v-if="editing === m.ym" class="edit" @submit.prevent="submitMonth(m.ym)">
                                <label :for="`m-${m.ym}`" class="cap">{{ monthName(m.ym) }}</label>
                                <input
                                    :id="`m-${m.ym}`"
                                    ref="input"
                                    v-model="draft"
                                    type="text"
                                    inputmode="decimal"
                                    class="gros-input"
                                    @keydown.esc="editing = null"
                                />
                                <button type="submit" class="g-btn primary" :disabled="saving">Uložiť</button>
                                <button v-if="m.source === 'own'" type="button" class="g-btn" :disabled="saving" @click="saveMonth(m.ym, null)">
                                    Vrátiť odhad
                                </button>
                                <button v-else type="button" class="g-btn" @click="editing = null">Zrušiť</button>
                            </form>
                            <button v-else type="button" class="show" @click="edit(m)">
                                <span>
                                    <span class="cap name">{{ monthName(m.ym) }}</span>
                                    <small>{{ origin(m) }}</small>
                                </span>
                                <span class="bar"
                                    ><i :class="{ own: m.source === 'own' }" :style="{ width: (m.expected / topMonth) * 100 + '%' }"></i
                                ></span>
                                <b>{{ eur(m.expected) }}</b>
                            </button>
                        </div>
                    </div>
                </section>

                <section class="g-card c5 buy">
                    <h2 class="g-h2">Môžem si to dovoliť?</h2>
                    <div>
                        <p class="g-lead">Na väčší nákup máš dnes najviac</p>
                        <p class="g-figure big">{{ eur(spare(usual)) }}</p>
                        <p class="g-note">
                            <template v-if="spare(usual) <= 0 && hasGoalLine">Viac by chýbalo na ciele alebo na platby.</template>
                            <template v-else-if="outlook.income.cautious && spare(usual) - spare(cautious) >= 1">
                                Ak by prišli len slabé mesiace, tak {{ eur(spare(cautious)) }}.
                            </template>
                            <template v-else>Zvyšok treba na platby, bežné míňanie{{ hasGoalLine ? ' a ciele' : '' }}.</template>
                        </p>
                    </div>
                    <div>
                        <p class="lever">
                            <span>Väčší nákup</span><b>{{ eur(buy) }}</b>
                        </p>
                        <RangeInput v-model="buy" :max="buyMax" :step="10" label="Cena väčšieho nákupu" />
                    </div>
                    <dl v-if="buy > 0">
                        <div>
                            <dt>Keď príde toľko, čo pred rokom</dt>
                            <dd :class="buyDay.usual === null ? 'g-bad' : 'g-good'">{{ whenBuy(buyDay.usual) }}</dd>
                        </div>
                        <div v-if="outlook.income.cautious">
                            <dt>Aj keby prišli len slabé mesiace</dt>
                            <dd :class="buyDay.cautious === null ? 'g-warn' : 'g-good'">{{ whenBuy(buyDay.cautious) }}</dd>
                        </div>
                    </dl>
                    <p class="g-note">
                        <template v-if="buy > 0">
                            Po nákupe zostane na všetky platby{{ hasGoalLine ? ' aj na ciele' : '' }}. S rezervou to neráta, tú máš na stránke
                            <Link href="/reserve">Rezerva</Link>. V grafe je nákup
                            {{ buyDay.usual ? `k ${formatDate(dates[buyDay.usual])}` : 'hneď k dnešku' }}.
                        </template>
                        <template v-else>Nastav cenu a uvidíš, od ktorého dňa na ňu budeš mať.</template>
                    </p>
                </section>

                <section v-if="oneOffs.length" class="g-card">
                    <div class="g-head">
                        <h2>Čo sa už nezopakuje</h2>
                        <span>posledných {{ outlook.habits.months }} mes.</span>
                    </div>
                    <p class="g-note" style="margin-top: 4px">
                        <template v-if="skipped > 0">Veľké výdavky spolu za {{ eur(skipped) }}, s ktorými výhľad do budúcna neráta. </template>
                        Ak niečo z toho príde znova, prepni to. Platí to aj pre <Link href="/reserve">Rezervu</Link>.
                    </p>
                    <ul class="offs">
                        <li v-for="o in oneOffs" :key="o.id">
                            <span class="what">
                                {{ o.note || (o.category_id ? catName(o.category_id) : 'Bez popisu') }}
                                <small>{{ formatDate(o.date) }}</small>
                            </span>
                            <button
                                type="button"
                                class="g-pill"
                                :class="{ warn: o.recurring }"
                                :aria-pressed="o.recurring"
                                :aria-label="`${o.note || 'Výdavok'}: ${o.recurring ? 'opakuje sa' : 'jednorazovo'}`"
                                :disabled="saving"
                                @click="toggleOneOff(o)"
                            >
                                {{ o.recurring ? 'opakuje sa' : 'jednorazovo' }}
                            </button>
                            <b>{{ eur(o.amount) }}</b>
                        </li>
                    </ul>
                </section>

                <section class="g-card">
                    <div class="g-head">
                        <h2>Ciele</h2>
                        <button type="button" @click="openGoal(null)">Pridať cieľ</button>
                    </div>
                    <template v-if="outlook.goals.length">
                        <div class="goals" :class="{ pairs: outlook.goals.length === 4 }">
                            <article v-for="g in outlook.goals" :key="g.id" class="g-tile">
                                <div class="who">
                                    <i :style="{ background: g.color }"></i>
                                    <button type="button" class="name" @click="openGoal(g)">{{ g.name }}</button>
                                    <span v-if="fits(g)" class="g-pill" :class="fits(g)!.tone">{{ fits(g)!.text }}</span>
                                </div>
                                <p v-if="g.status === 'ok'" class="g-figure">{{ num((g.share ?? 0) * 100) }} % z príjmu</p>
                                <p v-else class="g-figure">{{ g.status === 'done' ? 'Nasporené' : eur(g.remaining) }}</p>
                                <ProgressBar :pct="goalPct(g)" :color="g.color" :height="6" style="margin: 10px 0 7px" />
                                <p class="g-note">
                                    {{ eur(g.saved_amount) }} z {{ eur(g.target_amount)
                                    }}<template v-if="g.deadline">, do {{ formatDate(g.deadline) }}</template
                                    >. {{ plan(g) }}
                                </p>
                            </article>
                        </div>
                        <div v-if="openGoals.length" class="together">
                            <button type="button" class="g-btn primary" @click="deposit = true">Prišli peniaze, rozdeliť na ciele</button>
                            <span v-if="planned.length > 1" class="g-note">Spolu si ciele pýtajú {{ plannedPct }} % z každého príjmu.</span>
                        </div>
                    </template>
                    <p v-else class="g-note" style="margin-top: 8px">
                        Pomenuj, na čo šetríš, a daj tomu termín. Namiesto pevnej sumy dostaneš percento z príjmu: v silnom mesiaci odložíš viac, v
                        slabom menej, a termín aj tak vyjde.
                    </p>
                </section>

                <section class="g-card">
                    <div class="g-head">
                        <h2>Mesiac po škole</h2>
                        <span>skúška, plán v Dôchodku nemení</span>
                    </div>
                    <div class="g-grid school">
                        <div class="c5 levers">
                            <div>
                                <p class="lever">
                                    <span>Čistá mzda</span><b>{{ eur(wage) }}</b>
                                </p>
                                <RangeInput
                                    v-model="wage"
                                    :min="500"
                                    :max="Math.max(4000, after.income.value)"
                                    :step="10"
                                    label="Čistá mzda po škole"
                                />
                                <p class="g-note">
                                    {{
                                        sourceNote(
                                            after.income,
                                            `Odhad z priemernej mzdy na Slovensku za rok ${after.wage.year}. Prvá práca býva pod ňou.`,
                                        )
                                    }}
                                </p>
                            </div>
                            <div>
                                <p class="lever">
                                    <span>Bývanie</span><b>{{ eur(housing) }}</b>
                                </p>
                                <RangeInput v-model="housing" :max="Math.max(1500, after.housing.value)" :step="10" label="Bývanie po škole" />
                                <p class="g-note">{{ sourceNote(after.housing, `Zatiaľ ${after.rent.source}. V spolubývaní je to menej.`) }}</p>
                            </div>
                            <div>
                                <p class="lever">
                                    <span>Jedlo a domácnosť navyše</span><b>{{ eur(extra) }}</b>
                                </p>
                                <RangeInput v-model="extra" :max="Math.max(600, after.extra)" :step="10" label="Jedlo a domácnosť navyše" />
                                <p class="g-note">Čo dnes za teba platí niekto iný, napríklad nákupy a energie doma.</p>
                            </div>
                            <button v-if="afterDirty" type="button" class="g-btn primary" :disabled="saving" @click="saveAfter">Zapamätať</button>
                        </div>
                        <div class="c7">
                            <p class="g-lead">{{ left >= 0 ? 'Každý mesiac zostane' : 'Každý mesiac by chýbalo' }}</p>
                            <p class="g-hero" :class="{ 'g-bad': left < 0 }">{{ eur(left) }}</p>
                            <p class="g-note">
                                <template v-if="left >= 0"
                                    >To je {{ num((left / Math.max(1, wage)) * 100) }} % mzdy na odkladanie a investovanie.</template
                                >
                                <template v-else>Aby to vyšlo na nulu, treba čistých {{ eur(afterCosts) }}.</template>
                                <template v-if="lastLoan">
                                    Po poslednej splátke ({{ monthName(lastLoan) }}) to bude {{ eurS(left + loansSum) }}.
                                </template>
                            </p>
                            <dl>
                                <div v-for="r in afterRows" :key="r.label">
                                    <dt>{{ r.label }}</dt>
                                    <dd>−{{ eur(r.amount) }}</dd>
                                </div>
                            </dl>
                        </div>
                    </div>
                </section>

                <details class="g-card">
                    <summary><h2 class="g-h2">Z čoho sa to počíta</h2></summary>
                    <dl class="inputs">
                        <div v-for="row in inputRows" :key="row.label">
                            <dt>
                                {{ row.label }}
                                <small>{{ row.note }}</small>
                            </dt>
                            <dd>{{ row.value }}</dd>
                        </div>
                    </dl>
                </details>
            </div>
        </div>

        <GoalModal v-if="goalModal" :goal="editGoal" @close="goalModal = false" />
        <GoalDepositModal v-if="deposit" :goals="outlook.goals" :last-income="lastIncome" @close="deposit = false" />
    </GrosLayout>
</template>

<style scoped>
.top {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-end;
    justify-content: space-between;
    gap: 18px 40px;
}
.top .g-stats {
    display: flex;
    flex-wrap: wrap;
}
.under {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 10px 18px;
    margin-top: 10px;
}
.keys {
    display: flex;
    flex-wrap: wrap;
    gap: 4px 18px;
}
.keys span {
    display: flex;
    align-items: center;
    gap: 7px;
}
.keys i {
    width: 14px;
    height: 3px;
    border-radius: 2px;
}
.keys .wide {
    height: 11px;
    background: var(--g-accent);
    opacity: 0.25;
}
.say {
    margin-top: 12px;
    line-height: 1.6;
}
.cap::first-letter {
    text-transform: uppercase;
}
.cap {
    display: inline-block;
}
.months {
    margin-top: 12px;
}
.month + .month {
    border-top: 1px solid var(--g-line);
}
.show {
    display: grid;
    grid-template-columns: minmax(130px, 1.1fr) 1.6fr 84px;
    align-items: center;
    gap: 2px 14px;
    width: 100%;
    padding: 10px 0;
    text-align: left;
}
.show:hover .name {
    text-decoration: underline;
    text-decoration-color: var(--g-line-2);
    text-underline-offset: 4px;
}
.show b {
    font-weight: 600;
    font-variant-numeric: tabular-nums;
    text-align: right;
}
.show small {
    display: block;
    font-size: 12px;
    color: var(--g-ink-3);
}
.show .bar {
    height: 6px;
    border-radius: 3px;
    background: var(--g-track);
}
.show .bar i {
    display: block;
    height: 100%;
    border-radius: 3px;
    background: var(--g-slate);
}
.show .bar .own {
    background: var(--g-accent);
}
.edit {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 9px;
    padding: 9px 0;
}
.edit label {
    min-width: 104px;
    flex: 1;
}
.edit input {
    width: 110px;
    padding: 9px 11px;
}
.lever {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 12px;
    color: var(--g-ink-2);
}
.lever b {
    font-family: 'Bricolage Grotesque', ui-sans-serif, system-ui, sans-serif;
    font-size: 21px;
    font-weight: 700;
    letter-spacing: -0.5px;
    font-variant-numeric: tabular-nums;
    color: var(--g-ink);
}
.buy {
    display: flex;
    flex-direction: column;
    gap: 16px;
}
.buy .big {
    margin: 2px 0 4px;
    font-size: 30px;
}
.levers {
    display: flex;
    flex-direction: column;
    gap: 20px;
}
.school {
    gap: 26px;
    margin-top: 16px;
}
.goals {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    margin: 14px 0;
}
.goals > * {
    min-width: min(280px, 100%);
    flex: 1 1 30%;
}
.pairs > * {
    flex-basis: 45%;
}
.offs {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(340px, 100%), 1fr));
    gap: 0 36px;
    margin-top: 10px;
}
.offs li {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 10px 0;
    border-bottom: 1px solid var(--g-line);
}
.offs .what {
    min-width: 0;
    flex: 1;
    overflow-wrap: anywhere;
}
.offs small {
    display: block;
    font-size: 12px;
    color: var(--g-ink-3);
}
.offs b {
    min-width: 82px;
    font-weight: 600;
    font-variant-numeric: tabular-nums;
    text-align: right;
}
.together {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px 14px;
}
.who {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px 9px;
    margin-bottom: 9px;
}
.who i {
    width: 10px;
    height: 10px;
    border-radius: 3px;
}
.who .name {
    flex: 1 1 auto;
    font-size: 14.5px;
    font-weight: 600;
    text-align: left;
}
.who .name:hover {
    text-decoration: underline;
    text-decoration-color: var(--g-line-2);
    text-underline-offset: 4px;
}
.who .g-pill {
    white-space: normal;
}
summary {
    cursor: pointer;
}
summary h2 {
    display: inline;
}
dl div {
    display: flex;
    justify-content: space-between;
    gap: 20px;
    padding: 10px 0;
    border-bottom: 1px solid var(--g-line);
}
dl div:last-child {
    border-bottom: 0;
}
.school dl {
    margin-top: 12px;
}
dt {
    color: var(--g-ink-2);
}
dd {
    font-weight: 600;
    white-space: nowrap;
    font-variant-numeric: tabular-nums;
}
.inputs {
    margin-top: 12px;
}
.inputs dt {
    font-weight: 600;
    color: var(--g-ink);
}
.inputs small {
    display: block;
    margin-top: 2px;
    font-size: 12px;
    font-weight: 500;
    line-height: 1.5;
    color: var(--g-ink-3);
}
</style>
