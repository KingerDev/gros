<script setup lang="ts">
import CoinStacks from '@/components/gros/CoinStacks.vue';
import { useGros } from '@/composables/useGros';
import GrosLayout from '@/layouts/GrosLayout.vue';
import { addDays, parseDay, today } from '@/lib/days';
import { Head, Link, router } from '@inertiajs/vue3';
import { Check } from 'lucide-vue-next';
import { computed, ref } from 'vue';

interface Milestone {
    key: string;
    label: string;
    amount: number;
    note: string;
    reached: boolean;
    progress_pct: number;
    missing: number;
}
interface Profile {
    months: number;
    source: string;
    account_id: number | null;
    essential_category_ids: number[] | null;
    recurring_transaction_ids: number[];
}
interface Report {
    profile: Profile;
    expenses: {
        months_counted: number;
        essential: number;
        total: number;
        discretionary: number;
        essential_share: number | null;
        loan_payments: number;
        loans: { name: string; payment: number; next_payment: string | null; color: string }[];
        savings_excluded: number;
        one_offs: {
            id: number;
            date: string;
            category_id: number | null;
            note: string | null;
            amount: number;
            treat_as_recurring: boolean;
            monthly_impact: number;
        }[];
        /** Udalosti (dovolenka…) — jednorazové z definície, jeden riadok za udalosť. */
        one_off_events: { id: number; name: string; starts_on: string; color: string; icon: string | null; amount: number }[];
        one_off_monthly: number;
        breakdown: { category_id: number; monthly: number }[];
        has_data: boolean;
    };
    months: number;
    target: number;
    held: number;
    held_basis: { source: string; cash: number; month_spending: number; goals: number; account: string | null };
    covered_months: number | null;
    gap: number;
    progress_pct: number;
    milestones: Milestone[];
    sources: { label: string; url: string }[];
}

const props = defineProps<{
    report: Report;
    accounts: { id: number; name: string; balance: number | string }[];
    expenseCategories: { id: number; name: string; parent_id: number | null; color: string; icon: string | null }[];
    essentialIds: number[];
}>();

const { eur, num, formatDate, inkOf, tintOf } = useGros();

const form = ref({
    months: props.report.profile.months,
    source: props.report.profile.source,
    account_id: props.report.profile.account_id,
    essential_category_ids: [...props.essentialIds],
    recurring_transaction_ids: [...props.report.profile.recurring_transaction_ids],
});

/** Prepne, či sa označený výdavok berie ako opakujúci sa (a teda ráta). */
function toggleRecurring(id: number) {
    const i = form.value.recurring_transaction_ids.indexOf(id);
    if (i >= 0) form.value.recurring_transaction_ids.splice(i, 1);
    else form.value.recurring_transaction_ids.push(id);
    save();
}
const saving = ref(false);
const showSettings = ref(false);

/** Rýchla voľba počtu mesiacov — uloží sa hneď. */
function setMonths(m: number) {
    form.value.months = m;
    save();
}

function save() {
    saving.value = true;
    router.post('/reserve', { ...form.value }, { preserveScroll: true, onFinish: () => (saving.value = false) });
}

function toggleCategory(id: number) {
    const i = form.value.essential_category_ids.indexOf(id);
    if (i >= 0) form.value.essential_category_ids.splice(i, 1);
    else form.value.essential_category_ids.push(id);
}

/** Skupiny s podkategóriami — na označovanie nevyhnutných výdavkov. */
const categoryGroups = computed(() =>
    props.expenseCategories
        .filter((c) => c.parent_id === null)
        .map((g) => ({ ...g, children: props.expenseCategories.filter((c) => c.parent_id === g.id) })),
);

const catName = (id: number) => props.expenseCategories.find((c) => c.id === id)?.name ?? '—';
const catColor = (id: number) => props.expenseCategories.find((c) => c.id === id)?.color ?? '#94a3b8';

/** Prvý nedosiahnutý míľnik — na ňom sa oplatí sústrediť. */
// bez zapísaných výdavkov je cieľ nula, a nula nie je splnený cieľ
const milestones = computed(() =>
    props.report.milestones.map((m) => ({ ...m, reached: m.reached && m.amount > 0, progress_pct: m.amount > 0 ? m.progress_pct : 0 })),
);
const nextMilestone = computed(() => milestones.value.find((m) => !m.reached) ?? null);

// ── Dokedy by peniaze vydržali, keby príjem dnes skončil ────────────────
const fmtMonth = new Intl.DateTimeFormat('sk-SK', { month: 'long', year: 'numeric' });
const lastsUntil = computed(() => {
    const m = props.report.covered_months;
    if (m === null) return '';
    return m > 60 ? '' : fmtMonth.format(parseDay(addDays(today(), Math.round(m * 30.44))));
});
/** „1 mesiac", „3 mesiace", „5,2 mesiaca", „6 mesiacov" */
function monthsText(m: number): string {
    const whole = Math.abs(m - Math.round(m)) < 0.05;
    return `${num(m, whole ? 0 : 1)} ${!whole ? 'mesiaca' : Math.round(m) === 1 ? 'mesiac' : m > 1 && m < 4.5 ? 'mesiace' : 'mesiacov'}`;
}

const costs = computed(() => {
    const e = props.report.expenses;
    const rows = [
        ...e.loans.map((l) => ({ key: 'l' + l.name, name: `Splátka: ${l.name}`, amount: l.payment, color: l.color })),
        ...e.breakdown.map((b) => ({ key: 'c' + b.category_id, name: catName(b.category_id), amount: b.monthly, color: catColor(b.category_id) })),
    ].sort((a, b) => b.amount - a.amount);
    const max = Math.max(1, ...rows.map((r) => r.amount));
    return rows.map((r) => ({ ...r, share: (r.amount / max) * 100 }));
});

type Source = 'measured' | 'own' | 'assumption';
const sourceLabel: Record<Source, string> = { measured: 'namerané', own: 'tvoje nastavenie', assumption: 'predpoklad' };

/** Každý vstup výpočtu rezervy: hodnota a odkiaľ je. */
const inputRows = computed(() => {
    const r = props.report;
    const e = r.expenses;
    const essentialNames = form.value.essential_category_ids.map(catName).filter((n) => n !== '—');
    const h = r.held_basis;
    const goals = h.goals > 0 ? ` mínus nasporené na ciele ${eur(h.goals)}` : '';
    const heldNote =
        h.source === 'account' && h.account
            ? `Zostatok účtu ${h.account}.`
            : h.source === 'cash_minus_month'
              ? `Hotovosť na účtoch ${eur(h.cash)}${goals} mínus mesiac bežných výdavkov ${eur(h.month_spending)} — tie sú na nájom a jedlo, nie na núdzu.`
              : `Hotovosť na účtoch ${eur(h.cash)}${goals}, vrátane peňazí na tento mesiac.`;
    const excluded = [
        e.savings_excluded > 0 ? `vklady do portfólia ${eur(e.savings_excluded)}/mes.` : null,
        e.one_off_monthly > 0 ? `jednorazovky a udalosti ${eur(e.one_off_monthly)}/mes.` : null,
    ].filter(Boolean);

    return [
        {
            label: 'Nevyhnutné výdavky',
            value: eur(e.essential) + '/mes.',
            source: 'measured' as Source,
            note: `Priemer za ${e.months_counted} ukončených mesiacov${e.loan_payments > 0 ? `, vrátane splátok úverov ${eur(e.loan_payments)}` : ''}.`,
        },
        {
            label: 'Nevyhnutné kategórie',
            value: `${essentialNames.length}`,
            source: (r.profile.essential_category_ids === null ? 'assumption' : 'own') as Source,
            note: essentialNames.length ? essentialNames.join(', ') : 'Žiadna kategória nie je označená ako nevyhnutná.',
        },
        {
            label: 'Vyňaté z priemeru',
            value: excluded.length ? `${excluded.length}×` : 'nič',
            source: 'measured' as Source,
            note: excluded.length ? excluded.join(' · ') : 'Žiadne vklady do portfólia ani jednorazovky.',
        },
        { label: 'Počet mesiacov', value: num(r.months, 1), source: 'own' as Source, note: 'Tvoja voľba; bežné odporúčanie je 3–6.' },
        { label: 'Odložené', value: eur(r.held), source: 'measured' as Source, note: heldNote },
        {
            label: 'Nárazník',
            value: eur(r.milestones[0]?.amount ?? 0),
            source: 'assumption' as Source,
            note: 'Pol mesiaca nevyhnutných výdavkov, aspoň 1 000 €.',
        },
    ];
});
</script>

<template>
    <Head title="Rezerva" />
    <GrosLayout title="Rezerva" subtitle="Ako dlho vydržíš bez príjmu">
        <div class="g-page gros-rise">
            <div class="g-grid">
                <section class="g-card c7">
                    <template v-if="report.expenses.has_data && report.covered_months !== null">
                        <p class="g-lead">Bez príjmu vydržíš</p>
                        <p class="g-hero">{{ monthsText(report.covered_months) }}</p>
                        <p class="say">
                            <template v-if="lastsUntil">Keby príjem dnes skončil, na nevyhnutné veci máš do mesiaca {{ lastsUntil }}. </template>
                            <template v-if="report.gap > 0">
                                Do cieľa ({{ monthsText(report.months) }}) chýba <b>{{ eur(report.gap) }}</b
                                >.
                            </template>
                            <template v-else>Cieľ ({{ monthsText(report.months) }}) je splnený.</template>
                        </p>
                    </template>
                    <template v-else>
                        <p class="g-lead">Odložené</p>
                        <p class="g-hero">{{ eur(report.held) }}</p>
                        <p class="say">Po prvom celom mesiaci s výdavkami spočítam, na ako dlho to vystačí.</p>
                    </template>
                    <CoinStacks class="stacks" :covered="report.covered_months ?? 0" :target="form.months" @pick="setMonths" />
                    <p class="g-note" style="margin-top: 14px">Jeden stĺpik je mesiac nevyhnutných výdavkov. Klikni na iný a zmeníš cieľ.</p>
                    <div class="g-stats sums">
                        <div>
                            <p>Odložené</p>
                            <p class="g-figure">{{ eur(report.held) }}</p>
                        </div>
                        <div>
                            <p>Cieľ</p>
                            <p class="g-figure">{{ eur(report.target) }}</p>
                        </div>
                        <div>
                            <p>Jeden mesiac</p>
                            <p class="g-figure">{{ eur(report.expenses.essential) }}</p>
                        </div>
                    </div>
                </section>

                <section class="g-card c5">
                    <div class="g-head"><h2>Po krokoch</h2></div>
                    <ol class="steps">
                        <li v-for="m in milestones" :key="m.key" :class="{ done: m.reached, next: nextMilestone?.key === m.key }">
                            <span class="dot"><Check v-if="m.reached" :size="13" :stroke-width="3.2" /></span>
                            <div>
                                <p class="line">
                                    <b>{{ m.label }}</b
                                    ><span>{{ eur(m.amount) }}</span>
                                </p>
                                <div v-if="!m.reached" class="track"><i :style="{ width: m.progress_pct + '%' }"></i></div>
                                <p class="g-note">
                                    <template v-if="!m.reached && m.amount > 0">Chýba {{ eur(m.missing) }}. </template>{{ m.note }}
                                </p>
                            </div>
                        </li>
                    </ol>
                    <details>
                        <summary>Koľko mesiacov zvoliť?</summary>
                        <p class="g-note">
                            Bežné odporúčanie je 3 až 6. Bližšie k trom, keď máš istú prácu, nárok na dávku v nezamestnanosti a v domácnosti sú dva
                            príjmy. Bližšie k šiestim, keď máš živnosť, nepravidelný príjem, žiješ z jedného príjmu alebo od teba niekto závisí.
                        </p>
                        <p class="g-note">
                            Pri dohode o brigádnickej práci študentov sa poistenie v nezamestnanosti neplatí, takže dávka nevzniká. Brigáda sa však
                            zvyčajne nahradí za pár týždňov a bez nájmu tri mesiace väčšinou stačia.
                        </p>
                    </details>
                </section>

                <section class="g-card c7">
                    <div class="g-head">
                        <h2>Čo treba platiť, aj keď je zle</h2>
                        <button type="button" @click="showSettings = !showSettings">{{ showSettings ? 'Hotovo' : 'Upraviť výber' }}</button>
                    </div>
                    <p class="g-note" style="margin-top: 4px">
                        Mesačný priemer za {{ report.expenses.months_counted }} mes.<template v-if="report.expenses.essential_share !== null">
                            Je to {{ num(report.expenses.essential_share, 0) }} % toho, čo bežne míňaš ({{ eur(report.expenses.total) }}).</template
                        >
                    </p>
                    <ul class="costs">
                        <li v-for="c in costs" :key="c.key">
                            <span>{{ c.name }}</span>
                            <b>{{ eur(c.amount) }}</b>
                            <span class="track"><i :style="{ width: c.share + '%', background: c.color }"></i></span>
                        </li>
                    </ul>
                    <p v-if="report.expenses.savings_excluded > 0" class="g-note">
                        Vklady do portfólia {{ eur(report.expenses.savings_excluded) }} mesačne sa nerátajú, v kríze ich jednoducho prestaneš
                        posielať.
                    </p>
                </section>

                <section v-if="report.expenses.one_offs.length || report.expenses.one_off_events.length" class="g-card c5">
                    <div class="g-head">
                        <h2>Jednorazové výdavky</h2>
                        <span>mimo priemeru</span>
                    </div>
                    <p class="g-note" style="margin-top: 4px">
                        Priemer by nafúkli o {{ eur(report.expenses.one_off_monthly) }} mesačne. Ak sa niečo z toho opakuje, napríklad ročná poistka,
                        prepni to.
                    </p>
                    <div class="offs">
                        <Link v-for="e in report.expenses.one_off_events" :key="'e' + e.id" :href="`/events/${e.id}`" class="g-row">
                            <span class="g-avatar" :style="{ background: tintOf(e.color), color: inkOf(e.color) }">{{ e.icon ?? '✈️' }}</span>
                            <span class="grow"
                                ><span class="name">{{ e.name }}</span
                                ><span class="sub">celá udalosť</span></span
                            >
                            <span class="sum">{{ eur(e.amount) }}</span>
                        </Link>
                        <div v-for="o in report.expenses.one_offs" :key="o.id" class="g-row">
                            <span class="grow"
                                ><span class="name">{{ o.note || (o.category_id ? catName(o.category_id) : 'Bez popisu') }}</span
                                ><span class="sub">{{ formatDate(o.date) }}</span></span
                            >
                            <button
                                type="button"
                                class="g-pill"
                                :class="{ warn: o.treat_as_recurring }"
                                :aria-pressed="o.treat_as_recurring"
                                @click="toggleRecurring(o.id)"
                            >
                                {{ o.treat_as_recurring ? 'opakuje sa' : 'jednorazovo' }}
                            </button>
                            <span class="sum">{{ eur(o.amount) }}</span>
                        </div>
                    </div>
                </section>

                <section v-if="showSettings" class="g-card">
                    <div class="g-head">
                        <h2>Nastavenie rezervy</h2>
                        <button type="button" class="g-btn primary save" :disabled="saving" @click="save">
                            {{ saving ? 'Ukladám…' : 'Uložiť' }}
                        </button>
                    </div>
                    <div class="fields">
                        <label>
                            <span class="gros-label">Odkiaľ sa ráta</span>
                            <select v-model="form.source" class="gros-select">
                                <option value="cash_minus_month">Hotovosť mínus jeden mesiac výdavkov</option>
                                <option value="account">Vyhradený účet</option>
                                <option value="all_cash">Všetka hotovosť na účtoch</option>
                            </select>
                        </label>
                        <label v-if="form.source === 'account'">
                            <span class="gros-label">Účet rezervy</span>
                            <select v-model.number="form.account_id" class="gros-select">
                                <option :value="null">Vyber účet</option>
                                <option v-for="a in accounts" :key="a.id" :value="a.id">{{ a.name }} ({{ eur(Number(a.balance)) }})</option>
                            </select>
                        </label>
                        <label>
                            <span class="gros-label">Počet mesiacov</span>
                            <input v-model.number="form.months" type="number" min="1" max="12" step="0.5" class="gros-input" />
                        </label>
                    </div>
                    <h3>Ktoré kategórie sú nevyhnutné</h3>
                    <p class="g-note">Bývanie, energie, potraviny, splátky, lieky. Reštaurácie a dovolenky sa v kríze škrtajú prvé.</p>
                    <div class="cats">
                        <div v-for="g in categoryGroups" :key="g.id">
                            <p class="gros-label">{{ g.icon }} {{ g.name }}</p>
                            <div class="g-chips">
                                <button
                                    v-for="c in [g, ...g.children]"
                                    :key="c.id"
                                    type="button"
                                    class="g-chip"
                                    :class="{ on: form.essential_category_ids.includes(c.id) }"
                                    :aria-pressed="form.essential_category_ids.includes(c.id)"
                                    @click="toggleCategory(c.id)"
                                >
                                    {{ c.id === g.id ? 'celá skupina' : c.name }}
                                </button>
                            </div>
                        </div>
                    </div>
                </section>

                <details class="g-card">
                    <summary><h2 class="g-h2">Z čoho sa to počíta</h2></summary>
                    <dl>
                        <div v-for="row in inputRows" :key="row.label">
                            <dt>
                                {{ row.label }} <span class="g-pill">{{ sourceLabel[row.source] }}</span>
                                <small>{{ row.note }}</small>
                            </dt>
                            <dd>{{ row.value }}</dd>
                        </div>
                    </dl>
                    <p class="g-note" style="margin-top: 14px">
                        Tri až šesť mesiacov je pravidlo palca, nie výsledok výpočtu. Podklady:
                        <template v-for="(s, i) in report.sources" :key="s.url"
                            ><template v-if="i">, </template><a :href="s.url" target="_blank" rel="noopener noreferrer">{{ s.label }}</a></template
                        >.
                    </p>
                </details>
            </div>
        </div>
    </GrosLayout>
</template>

<style scoped>
.say {
    max-width: 60ch;
    margin-top: 8px;
    font-size: 14px;
    line-height: 1.6;
    color: var(--g-ink-2);
}
b {
    font-weight: 600;
    color: var(--g-ink);
}
.stacks {
    margin-top: 24px;
}
.sums {
    margin-top: 20px;
    padding-top: 18px;
    border-top: 1px solid var(--g-line);
}
.steps {
    margin-top: 16px;
}
.steps li {
    position: relative;
    display: flex;
    gap: 13px;
    padding-bottom: 20px;
}
.steps li > div {
    flex: 1;
    min-width: 0;
}
.steps li:not(:last-child)::before {
    content: '';
    position: absolute;
    left: 11px;
    top: 24px;
    bottom: 0;
    width: 1.5px;
    background: var(--g-line-2);
}
.steps li.done:not(:last-child)::before {
    background: var(--g-good);
}
.dot {
    width: 23px;
    height: 23px;
    flex-shrink: 0;
    display: grid;
    place-items: center;
    border-radius: 50%;
    border: 1.5px solid var(--g-line-2);
    color: var(--g-card);
}
.done .dot {
    background: var(--g-good);
    border-color: var(--g-good);
}
.next .dot {
    border-color: var(--g-accent);
    box-shadow:
        inset 0 0 0 4px var(--g-card),
        inset 0 0 0 12px var(--g-accent);
}
.line {
    display: flex;
    justify-content: space-between;
    gap: 10px;
    font-size: 14px;
    font-variant-numeric: tabular-nums;
}
.track {
    display: block;
    height: 6px;
    margin: 7px 0;
    border-radius: 3px;
    background: var(--g-track);
}
.track i {
    display: block;
    height: 100%;
    border-radius: 3px;
    background: var(--g-accent);
}
summary {
    cursor: pointer;
    font-weight: 600;
    color: var(--g-ink-2);
}
summary h2 {
    display: inline;
    color: var(--g-ink);
}
details p {
    margin-top: 9px;
}
.costs {
    display: grid;
    gap: 12px;
    margin: 18px 0 14px;
}
.costs li {
    display: grid;
    grid-template-columns: 1fr auto;
    gap: 0 12px;
    font-variant-numeric: tabular-nums;
}
.costs .track {
    grid-column: 1 / -1;
    margin: 6px 0 0;
}
.offs {
    margin: 8px -10px 0;
}
.offs .name,
.offs .sub {
    display: block;
}
.fields {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
    gap: 14px;
    margin: 16px 0 24px;
}
h3 {
    font-size: 14.5px;
    font-weight: 600;
}
.cats {
    display: grid;
    gap: 16px;
    margin-top: 14px;
}
.g-head .save {
    font-size: 13px;
    color: #fff;
}
dl {
    margin-top: 12px;
}
dl div {
    display: flex;
    justify-content: space-between;
    gap: 20px;
    padding: 11px 0;
    border-bottom: 1px solid var(--g-line);
}
dt {
    font-weight: 600;
}
dt small {
    display: block;
    margin-top: 2px;
    font-size: 12px;
    font-weight: 500;
    line-height: 1.5;
    color: var(--g-ink-3);
}
dd {
    font-weight: 600;
    white-space: nowrap;
}
</style>
