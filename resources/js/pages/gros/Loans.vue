<script setup lang="ts">
import AddButton from '@/components/gros/AddButton.vue';
import LoanModal from '@/components/gros/LoanModal.vue';
import RangeInput from '@/components/gros/RangeInput.vue';
import TimeChart from '@/components/gros/TimeChart.vue';
import { useGros } from '@/composables/useGros';
import GrosLayout from '@/layouts/GrosLayout.vue';
import { parseDay } from '@/lib/days';
import { isoDate } from '@/lib/quickEntry';
import { Head, router } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';

interface Loan {
    id: number;
    kind: string;
    name: string;
    balance: number | string;
    principal: number | string;
    payment: number | string;
    rate: number | string;
    next_payment: string;
    from_wage: boolean;
    started_at: string | null;
    asset_value_now: number | null;
    asset_depreciation: number | string | null;
    color: string;
    account_id: number | null;
    category_id: number | null;
}

interface LoanPlan {
    ok: boolean;
    reason?: string;
    rate: number;
    months: number;
    payoff_date: string;
    total_interest: number;
    total_paid: number;
    with_extra: { extra: number; months: number; months_saved: number; payoff_date: string; interest_saved: number } | null;
    compare: {
        horizon_months: number;
        guaranteed_return: number;
        expected_return: number;
        repay_first: number;
        invest_first: number;
        advantage: number;
    } | null;
}

const props = defineProps<{
    loans: Loan[];
    accounts: { id: number; name: string }[];
    totals: { owed: number; lent: number; monthlyPayment: number };
    plan: {
        extra: number;
        expected_return: number;
        real_return: number;
        inflation: number;
        loans: Record<number, LoanPlan>;
        priority_id: number | null;
    };
}>();

const { eur, num, formatDate, inkOf, tintOf } = useGros();

const plans = computed(() => props.plan.loans);

// ── Kedy budeš bez dlhov ─────────────────────────────────────────────────
const lastPayoff = computed(() => {
    const dates = Object.values(plans.value).map((p) => (p.ok ? p.payoff_date : null));
    return dates.length && dates.every((d) => d) ? (dates as string[]).sort().at(-1)! : null;
});
const fmtMonth = new Intl.DateTimeFormat('sk-SK', { month: 'long', year: 'numeric' });
const monthName = (iso: string) => fmtMonth.format(parseDay(iso));
const interestLeft = computed(() => Object.values(plans.value).reduce((s, p) => s + (p.ok ? p.total_interest : 0), 0));

// ── Čo spravia peniaze navyše ────────────────────────────────────────────
const debts = computed(() => props.loans.filter((l) => l.kind === 'owe' && plans.value[l.id]?.ok));
const chosen = ref<number | null>(null);
const loan = computed(() => debts.value.find((l) => l.id === (chosen.value ?? props.plan.priority_id)) ?? debts.value[0] ?? null);
const current = computed(() => (loan.value ? plans.value[loan.value.id] : null));

const extra = ref(props.plan.extra);
const extraMax = computed(() => Math.max(300, Math.ceil((Number(loan.value?.payment ?? 0) * 2) / 50) * 50));
const safeExtra = computed(() => Math.max(0, Number(extra.value) || 0));

/** Zostatok úveru po každej splátke až do nuly (rovnaký postup ako na serveri). */
function curve(l: Loan, add: number): number[] {
    const rate = Number(l.rate) / 100 / 12;
    const pay = Number(l.payment) + add;
    const out = [Number(l.balance)];
    while (out[out.length - 1] > 0.005 && out.length < 1200) out.push(Math.max(0, out[out.length - 1] * (1 + rate) - pay));
    return out;
}
const curves = computed(() => {
    if (!loan.value) return null;
    const base = curve(loan.value, 0);
    const fast = curve(loan.value, safeExtra.value);
    const start = parseDay(loan.value.next_payment.slice(0, 10));
    return {
        base,
        fast: base.map((_, i) => fast[i] ?? 0),
        saved: base.length - fast.length,
        interest:
            base.reduce((s, v) => s + v, 0) * (Number(loan.value.rate) / 1200) - fast.reduce((s, v) => s + v, 0) * (Number(loan.value.rate) / 1200),
        // bod 0 je dnešok, ďalšie sú po jednotlivých splátkach
        dates: base.map((_, i) => (i === 0 ? isoDate(new Date()) : isoDate(new Date(start.getFullYear(), start.getMonth() + i - 1, 1)))),
        end: isoDate(new Date(start.getFullYear(), start.getMonth() + Math.max(0, fast.length - 2), 1)),
    };
});
const points = computed(() =>
    (curves.value?.fast ?? []).map((value, i) => ({
        value,
        label: `${Number(curves.value!.dates[i].slice(5, 7))}/${curves.value!.dates[i].slice(0, 4)}`,
    })),
);
const describe = (i: number) =>
    `${i ? monthName(curves.value!.dates[i]) : 'Dnes'}\nS príplatkom ${eur(curves.value!.fast[i])}\nBez neho ${eur(curves.value!.base[i])}`;

/** Krivka sa kreslí hneď tu; porovnanie s investovaním ráta server. */
let extraTimer: ReturnType<typeof setTimeout> | undefined;
watch(safeExtra, (v) => {
    clearTimeout(extraTimer);
    if (v < 10 || v > 10_000) return;
    extraTimer = setTimeout(
        () => router.get('/loans', { extra: Math.round(v) }, { preserveScroll: true, preserveState: true, replace: true, only: ['plan'] }),
        250,
    );
});

function monthsLabel(months: number): string {
    const y = Math.floor(months / 12);
    const m = months % 12;
    if (y === 0) return `${m} mes.`;
    if (m === 0) return `${y} r.`;
    return `${y} r. ${m} mes.`;
}

const modalOpen = ref(false);
const editLoan = ref<Loan | null>(null);
const sortedLoans = computed(() =>
    [...props.loans].sort((a, b) => (a.kind === b.kind ? (a.next_payment < b.next_payment ? -1 : 1) : a.kind === 'owe' ? -1 : 1)),
);
function openNew() {
    editLoan.value = null;
    modalOpen.value = true;
}
function openEdit(l: Loan) {
    editLoan.value = l;
    modalOpen.value = true;
}
function paidPct(l: Loan): number {
    const p = Number(l.principal);
    return p > 0 ? Math.max(0, Math.min(100, ((p - Number(l.balance)) / p) * 100)) : 0;
}
</script>

<template>
    <Head title="Úvery" />
    <GrosLayout title="Úvery" subtitle="Koľko dlžíš a kedy to skončí">
        <template #action>
            <AddButton label="Pridať úver" @click="openNew" />
        </template>

        <div class="g-page gros-rise">
            <div v-if="!loans.length" class="g-card g-empty">
                <strong>Žiadne úvery ani pôžičky</strong>
                <p>Pridaj hypotéku, lízing alebo peniaze, ktoré máš u niekoho požičané. Groš spočíta, kedy budú splatené a čo stoja úroky.</p>
                <button type="button" class="g-btn primary" @click="openNew">Pridať úver</button>
            </div>

            <template v-else>
                <section class="g-card">
                    <div class="top">
                        <div>
                            <p class="g-lead">{{ totals.owed ? 'Ešte dlžíš' : 'Nedlžíš nič' }}</p>
                            <p class="g-hero">{{ eur(totals.owed) }}</p>
                            <p v-if="lastPayoff" class="g-note">
                                Bez dlhov budeš v mesiaci <b>{{ monthName(lastPayoff) }}</b
                                >.
                            </p>
                        </div>
                        <div class="g-stats">
                            <div v-if="totals.monthlyPayment">
                                <p>Splátky mesačne</p>
                                <p class="g-figure">{{ eur(totals.monthlyPayment) }}</p>
                            </div>
                            <div v-if="interestLeft > 0">
                                <p>Úroky do konca</p>
                                <p class="g-figure">{{ eur(interestLeft) }}</p>
                            </div>
                            <div v-if="totals.lent">
                                <p>Dlžia tebe</p>
                                <p class="g-figure">{{ eur(totals.lent) }}</p>
                            </div>
                        </div>
                    </div>
                </section>

                <section v-if="loan && curves && current" class="g-card what">
                    <div class="g-head">
                        <h2>Čo spraví vyššia splátka</h2>
                        <div v-if="debts.length > 1" class="g-chips">
                            <button
                                v-for="d in debts"
                                :key="d.id"
                                type="button"
                                class="g-chip"
                                :class="{ on: d.id === loan.id }"
                                @click="chosen = d.id"
                            >
                                {{ d.name }}
                            </button>
                        </div>
                    </div>

                    <div class="g-grid" style="margin-top: 16px; gap: 24px">
                        <div class="c5 controls">
                            <p class="g-lead">Navyše každý mesiac</p>
                            <div class="amount">
                                <input
                                    v-model.number="extra"
                                    type="number"
                                    min="10"
                                    max="10000"
                                    step="10"
                                    aria-label="Suma navyše v eurách"
                                    :style="{ width: String(extra).length * 0.95 + 'ch' }"
                                />
                                <span>€</span>
                            </div>
                            <RangeInput v-model="extra" :min="10" :max="extraMax" :step="10" label="Navyše každý mesiac" />
                            <p class="result">
                                <template v-if="curves.saved > 0">
                                    {{ loan.name }} skončí o <b>{{ monthsLabel(curves.saved) }}</b> skôr, už v mesiaci {{ monthName(curves.end)
                                    }}<template v-if="curves.interest > 0.5">
                                        a na úrokoch ušetríš <b class="g-good">{{ eur(curves.interest) }}</b></template
                                    >.
                                </template>
                                <template v-else>Táto suma úver o celý mesiac neskráti.</template>
                            </p>
                        </div>
                        <div class="c7">
                            <TimeChart
                                :points="points"
                                :lines="[{ values: curves.base }]"
                                :height="210"
                                from-zero
                                :name="`Zostatok úveru ${loan.name}`"
                                :describe="describe"
                            />
                            <p class="keys g-note">
                                <span><i style="background: var(--g-accent)"></i>s príplatkom</span>
                                <span><i style="background: var(--g-silver)"></i>podľa zmluvy</span>
                            </p>
                        </div>
                    </div>

                    <div v-if="current.compare" class="versus">
                        <h3>Alebo tie peniaze radšej investovať?</h3>
                        <p class="g-note">
                            Obe cesty sa porovnávajú k {{ formatDate(current.payoff_date) }}, keď by úver skončil sám. Vtedy si v oboch bez dlhu a
                            rozhoduje, čo zostane v portfóliu.
                        </p>
                        <div class="two">
                            <div class="g-tile">
                                <p class="g-lead">Najprv splatiť</p>
                                <p class="g-figure">{{ eur(current.compare.repay_first) }}</p>
                                <p class="g-note">istých {{ num(current.compare.guaranteed_return, 1) }} % ročne</p>
                            </div>
                            <div class="g-tile">
                                <p class="g-lead">Hneď investovať</p>
                                <p class="g-figure">{{ eur(current.compare.invest_first) }}</p>
                                <p class="g-note">
                                    čaká sa {{ num(current.compare.expected_return, 1) }} % ročne ({{ num(plan.real_return, 0) }} % a inflácia
                                    {{ num(plan.inflation, 0) }} %), môže byť aj menej
                                </p>
                            </div>
                        </div>
                        <p class="result">
                            <template v-if="current.compare.advantage > 0">
                                Ak sa očakávanie naplní, investovanie vyjde o {{ eur(current.compare.advantage) }} lepšie. Keď sú čísla blízko seba,
                                splatenie je pokojnejšia voľba.
                            </template>
                            <template v-else> Splatenie vychádza o {{ eur(Math.abs(current.compare.advantage)) }} lepšie, a to bez rizika. </template>
                            Pred oboma patrí núdzová rezerva.
                        </p>
                    </div>
                </section>

                <div class="cards">
                    <article v-for="l in sortedLoans" :key="l.id" class="g-card loan">
                        <div class="who">
                            <span class="g-avatar" :style="{ background: tintOf(l.color), color: inkOf(l.color) }">{{ l.name[0] }}</span>
                            <div class="grow">
                                <h2>
                                    <button type="button" @click="openEdit(l)">{{ l.name }}</button>
                                </h2>
                                <p class="g-note">
                                    {{ l.kind === 'owe' ? 'Dlžíš' : 'Dlžia tebe' }} ·
                                    {{ Number(l.rate) ? num(Number(l.rate), 1) + ' % ročne' : 'bez úroku' }}
                                </p>
                            </div>
                            <span v-if="debts.length > 1 && plan.priority_id === l.id" class="g-pill bad">Najdrahší dlh</span>
                        </div>
                        <p class="g-figure big">{{ eur(Number(l.balance)) }}</p>
                        <template v-if="Number(l.principal) > Number(l.balance)">
                            <div class="track"><i :style="{ width: paidPct(l) + '%' }"></i></div>
                            <p class="g-note split">
                                <span>{{ l.kind === 'owe' ? 'splatené' : 'vrátené' }} {{ num(paidPct(l)) }} %</span
                                ><span>z {{ eur(Number(l.principal)) }}</span>
                            </p>
                        </template>
                        <dl>
                            <div v-if="Number(l.payment)">
                                <dt>Splátka</dt>
                                <dd>{{ eur(Number(l.payment)) }}</dd>
                            </div>
                            <div>
                                <dt>{{ l.kind === 'owe' ? 'Ďalšia splátka' : 'Termín vrátenia' }}</dt>
                                <dd>{{ l.from_wage ? `z výplaty, ${monthName(l.next_payment)}` : formatDate(l.next_payment) }}</dd>
                            </div>
                            <template v-if="plans[l.id]?.ok">
                                <div>
                                    <dt>Splatené bude</dt>
                                    <dd>{{ formatDate(plans[l.id].payoff_date) }}, o {{ monthsLabel(plans[l.id].months) }}</dd>
                                </div>
                                <div v-if="plans[l.id].total_interest > 0">
                                    <dt>Úroky do konca</dt>
                                    <dd>{{ eur(plans[l.id].total_interest) }}</dd>
                                </div>
                            </template>
                            <div v-if="l.kind === 'owe' && l.asset_value_now">
                                <dt>Hodnota majetku</dt>
                                <dd>{{ eur(l.asset_value_now) }}</dd>
                            </div>
                        </dl>
                        <p v-if="plans[l.id] && !plans[l.id].ok" class="g-note g-bad">{{ plans[l.id].reason }}</p>
                    </article>
                </div>
            </template>
        </div>

        <LoanModal v-if="modalOpen" :loan="editLoan" :accounts="accounts" @close="modalOpen = false" />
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
.top b,
.result b {
    font-weight: 600;
    color: var(--g-ink);
}
.result b.g-good {
    color: var(--g-good);
}
.top .g-stats {
    display: flex;
    flex-wrap: wrap;
}
.what {
    margin-top: 14px;
}
.amount {
    display: flex;
    align-items: baseline;
    gap: 6px;
    margin: 2px 0 8px;
    font-family: 'Bricolage Grotesque', ui-sans-serif, system-ui, sans-serif;
    font-size: 34px;
    font-weight: 700;
    letter-spacing: -1px;
}
.amount input {
    min-width: 0;
    padding: 0;
    border: 0;
    border-bottom: 1.5px dashed var(--g-line-2);
    background: none;
    color: var(--g-ink);
    font: inherit;
    letter-spacing: inherit;
    box-shadow: none;
}
.result {
    margin-top: 14px;
    font-size: 14px;
    line-height: 1.6;
    color: var(--g-ink-2);
}
.keys {
    display: flex;
    gap: 18px;
    margin-top: 6px;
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
.versus {
    margin-top: 22px;
    padding-top: 20px;
    border-top: 1px solid var(--g-line);
}
h3 {
    margin-bottom: 4px;
    font-size: 14.5px;
    font-weight: 600;
}
.two {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
    gap: 10px;
    margin-top: 14px;
}
.cards {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(320px, 100%), 1fr));
    gap: 14px;
    margin-top: 14px;
}
.loan {
    position: relative;
}
.who {
    display: flex;
    align-items: center;
    gap: 12px;
}
.grow {
    flex: 1;
    min-width: 0;
}
.who h2 {
    font-size: 15px;
    font-weight: 600;
}
.who h2 button {
    font-weight: inherit;
    text-align: left;
}
.who h2 button::after {
    content: '';
    position: absolute;
    inset: 0;
    border-radius: 20px;
}
.big {
    margin-top: 16px;
}
.track {
    height: 8px;
    margin: 12px 0 7px;
    border-radius: 4px;
    background: var(--g-track);
}
.track i {
    display: block;
    height: 100%;
    border-radius: 4px;
    background: var(--g-accent);
}
.split {
    display: flex;
    justify-content: space-between;
}
dl {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(260px, 100%), 1fr));
    column-gap: 40px;
    margin-top: 14px;
}
dl div {
    border-top: 1px solid var(--g-line);
    display: flex;
    justify-content: space-between;
    gap: 12px;
    padding: 7px 0;
    font-size: 13px;
}
dt {
    color: var(--g-ink-3);
}
dd {
    font-weight: 600;
    text-align: right;
}
</style>
