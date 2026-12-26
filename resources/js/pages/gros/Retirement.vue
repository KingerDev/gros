<script setup lang="ts">
import MonthlyBars from '@/components/gros/MonthlyBars.vue';
import RangeInput from '@/components/gros/RangeInput.vue';
import TimeChart from '@/components/gros/TimeChart.vue';
import { useGros } from '@/composables/useGros';
import GrosLayout from '@/layouts/GrosLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, onMounted, ref, watch } from 'vue';

interface Plan {
    year: number;
    birth_year: number | null;
    monthly: number;
    withdrawal: number | null;
    spending: number | null;
    housing: number | null;
    crypto_mode: CryptoMode;
}
type CryptoMode = 'exclude' | 'flat' | 'stocks';
interface Recommended {
    rate: number;
    duration: number | null;
    age: number | null;
}
/** Pravidlo vkladu, ako ho spočítal server. */
interface Rule {
    mode: 'fixed' | 'percent';
    pct: number;
    income: number;
    fixed: number;
    base: number;
    monthly: number;
    measured: number;
    later: { from: number; income: number | null; fixed: number; fixed_is_own: boolean; base: number | null; monthly: number | null } | null;
}
interface Freedom {
    monthly_spending: number;
    fire_number: number;
    progress_pct: number;
    earliest: number | null;
    year: number | null;
    latest: number | null;
    within_plan: boolean;
    required_monthly: number | null;
    required_extra: number | null;
    required_from: number | null;
    horizon_year: number;
}
interface Scenario {
    key: 'low' | 'mid' | 'high';
    label: string;
    real_return: number;
    final: number;
    income: number;
    freedom_year: number | null;
}
interface Projection {
    ok: boolean;
    params: {
        year: number;
        monthly: number;
        withdrawal: number;
        withdrawal_recommended: Recommended;
        withdrawal_is_recommended: boolean;
        spending: number | null;
    };
    rule: Rule;
    crypto: { value: number; mode: CryptoMode; counted: number };
    crypto_alternatives: Partial<Record<CryptoMode, { final: number; freedom_year: number | null }>>;
    years: number;
    start_value: number;
    contributed: number;
    series: { year: number; contributed: number; low: number; mid: number; high: number }[];
    scenarios: Scenario[];
    freedom: Freedom | null;
}

interface Profile {
    measured: {
        months: number;
        window: number;
        income: number;
        expense: number;
        savings_flow: number;
        consumption: number;
        savings: number;
        savings_rate: number | null;
        has_data: boolean;
    };
    assets: { portfolio: number; cash: number; debt: number; net_worth: number };
    investable_cash: number;
}

interface Contributions {
    has_data: boolean;
    months: number;
    series: { ym: string; label: string; amount: number }[];
    first_purchase?: string;
    total?: number;
    mean?: number;
    median?: number;
    recommended: number;
    recent3?: number;
    lumps?: { ym: string; label: string; amount: number }[];
    lump_total?: number;
    lump_share?: number;
    reconciliation?: {
        recorded: number;
        booked: number;
        difference: number;
        mismatch: boolean;
        stale: { id: number; ticker: string; name: string; last_purchase: string; months_since: number }[];
    };
}

interface SpendingBasis {
    consumption: number;
    housing_now: number;
    housing_later: number | null;
    auto: number;
    missing_housing: boolean;
    months: number;
}

const props = defineProps<{
    plan: Plan & { withdrawal_recommended: Recommended };
    rule: Rule;
    spending_basis: SpendingBasis;
    profile: Profile;
    contributions: Contributions;
    allocation: { other_pct: number; crypto_pct: number; stock_pct: number };
    averageWage: { year: number; gross: number; net_estimate: number; source: string; url: string };
}>();

const { eur, eurAbout, eurS, num } = useGros();

const form = ref<Plan>({
    year: props.plan.year,
    birth_year: props.plan.birth_year,
    monthly: props.plan.monthly,
    withdrawal: props.plan.withdrawal,
    spending: props.plan.spending,
    housing: props.plan.housing,
    crypto_mode: props.plan.crypto_mode,
});

const cryptoOptions: { key: CryptoMode; label: string; note: string }[] = [
    { key: 'exclude', label: 'Nerátať', note: 'Plán stojí len na ETF a vkladoch. Čokoľvek z krypta je bonus navyše.' },
    { key: 'flat', label: 'Dnešná hodnota', note: 'Krypto si udrží dnešnú kúpnu silu — bez rastu aj bez prepadu.' },
    { key: 'stocks', label: 'Ako akcie', note: 'Rovnaké 3 / 5 / 7 % ako zvyšok. Pre krypto optimistický predpoklad bez opory v dátach.' },
];
const cryptoValue = computed(() => projection.value?.crypto.value ?? 0);
const cryptoAlternatives = computed(() => projection.value?.crypto_alternatives ?? {});

/** Vyplní príjem neskôr odhadom čistej priemernej mzdy. */
function useAverageWage() {
    ruleForm.value.later_income = props.averageWage.net_estimate;
}

/** Ako sa určuje mesačný vklad — pevná suma, alebo podiel z príjmu. */
const ruleForm = ref({
    mode: props.rule.mode,
    pct: props.rule.pct,
    later_on: props.rule.later !== null,
    later_from: props.rule.later?.from ?? new Date().getFullYear() + 3,
    later_income: props.rule.later?.income ?? null,
    later_fixed: props.rule.later?.fixed_is_own ? props.rule.later.fixed : null,
    later_monthly: props.rule.later?.monthly ?? null,
});

/** Prázdne pole z inputu príde ako '' — pre server je to „nezadané". */
const val = (v: unknown): string => (v === null || v === undefined || v === '' ? '' : String(v));

/** Parametre pravidla vkladu — posielajú sa vždy všetky, aj prázdne. */
function ruleParams(): Record<string, string> {
    const r = ruleForm.value;
    return {
        contribution_mode: r.mode,
        contribution_pct: val(r.pct),
        contribution_later_from: r.later_on ? val(r.later_from) : '',
        contribution_later_income: r.later_on ? val(r.later_income) : '',
        contribution_later_fixed: r.later_on ? val(r.later_fixed) : '',
        contribution_later_monthly: r.later_on ? val(r.later_monthly) : '',
    };
}
/** Započítať hotovosť nad cieľ rezervy do štartovacej sumy. */
const includeCash = ref(false);
const projection = ref<Projection | null>(null);
const loading = ref(true);
const saving = ref(false);

let timer: ReturnType<typeof setTimeout> | undefined;

async function load() {
    loading.value = true;
    const q = new URLSearchParams({
        year: String(form.value.year),
        birth_year: val(form.value.birth_year),
        monthly: String(form.value.monthly || 0),
        withdrawal: val(form.value.withdrawal),
        include_cash: includeCash.value ? '1' : '0',
        crypto_mode: form.value.crypto_mode,
        ...ruleParams(),
    });
    if (form.value.spending) q.set('spending', String(form.value.spending));
    if (form.value.housing !== null && (form.value.housing as unknown) !== '') q.set('housing', String(form.value.housing));

    try {
        const r = await fetch('/retirement/simulate?' + q.toString(), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        projection.value = await r.json();
    } catch {
        projection.value = null;
    } finally {
        loading.value = false;
    }
}

onMounted(load);

watch(
    [form, ruleForm, includeCash],
    () => {
        clearTimeout(timer);
        timer = setTimeout(load, 120);
    },
    { deep: true },
);

function save() {
    saving.value = true;
    router.post(
        '/retirement',
        {
            ...form.value,
            monthly: form.value.monthly || 0,
            birth_year: val(form.value.birth_year) || null,
            withdrawal: val(form.value.withdrawal) || null,
            spending: form.value.spending || null,
            housing: val(form.value.housing) || null,
            ...Object.fromEntries(Object.entries(ruleParams()).map(([k, v]) => [k, v === '' ? null : v])),
        },
        { preserveScroll: true, onSuccess: () => (savedPlan.value = snapshot()), onFinish: () => (saving.value = false) },
    );
}

const freedom = computed(() => projection.value?.freedom ?? null);
const byKey = computed(() => Object.fromEntries((projection.value?.scenarios ?? []).map((s) => [s.key, s])) as Record<string, Scenario>);
const mid = computed(() => byKey.value.mid ?? null);
const low = computed(() => byKey.value.low ?? null);
const high = computed(() => byKey.value.high ?? null);

// ── Graf ────────────────────────────────────────────────────────────────
const points = computed(() => (projection.value?.series ?? []).map((p) => ({ label: String(p.year), value: p.mid })));
const band = computed(() => ({
    lo: (projection.value?.series ?? []).map((p) => p.low),
    hi: (projection.value?.series ?? []).map((p) => p.high),
}));
const contributed = computed(() => [{ values: (projection.value?.series ?? []).map((p) => p.contributed) }]);
const markers = computed(() => {
    const i = (projection.value?.series ?? []).findIndex((p) => p.year === freedom.value?.year);
    return i > 0 ? [{ index: i, label: `Sloboda ${freedom.value!.year}` }] : [];
});
function describe(i: number): string {
    const p = projection.value!.series[i];
    return `${p.year}\nOkolo ${eurAbout(p.mid)}\n${eurAbout(p.low)} až ${eurAbout(p.high)}\nTvoje vklady ${eurAbout(p.contributed)}`;
}

// ── Posuvníky ───────────────────────────────────────────────────────────
const thisYear = new Date().getFullYear();
const monthlyMax = computed(() => Math.max(1000, Math.ceil((Math.max(props.plan.monthly, props.profile.measured.savings) * 1.5) / 100) * 100));
const spendingMax = computed(() => Math.max(3000, Math.ceil((autoSpending.value * 2) / 100) * 100));
/** Bez vlastnej sumy stojí posuvník na dnešnej spotrebe. */
const spendingSlider = computed({
    get: () => Number(form.value.spending) || Math.round(autoSpending.value),
    set: (v: number) => (form.value.spending = v),
});

// ── Rozpracované zmeny ──────────────────────────────────────────────────
const snapshot = () => JSON.stringify([form.value, ruleForm.value]);
const savedPlan = ref(snapshot());
const dirty = computed(() => snapshot() !== savedPlan.value);
function revert() {
    [form.value, ruleForm.value] = JSON.parse(savedPlan.value);
}
/** Prevezme vklad, pri ktorom to v plánovanom roku vyjde. */
function useRequired() {
    form.value.monthly = Math.ceil(freedom.value?.required_monthly ?? 0);
}

/** Rozpätie rokov slobody — od priaznivého po opatrný scenár. */
const freedomRange = computed(() => {
    const f = freedom.value;
    if (!f || f.earliest === null) return null;
    if (f.latest === null) return `${f.earliest} – po ${f.horizon_year}`;
    return f.earliest === f.latest ? String(f.earliest) : `${f.earliest} – ${f.latest}`;
});

/** Meraný vklad sa líši od toho v pláne — ponúkni prepnutie. */
const contributionMismatch = computed(() => {
    const c = props.contributions;
    if (!c.has_data || !c.recommended) return false;
    return Math.abs(c.recommended - form.value.monthly) > 5;
});

function useMeasuredContribution() {
    form.value.monthly = props.contributions.recommended;
}

const lumpMonths = computed(() => new Set((props.contributions.lumps ?? []).map((l) => l.ym)));
const contributionBars = computed(() =>
    props.contributions.series.map((m) => ({
        label: m.label,
        bars: [{ value: Math.max(0, m.amount), color: lumpMonths.value.has(m.ym) ? 'var(--g-slate)' : 'var(--g-accent)', title: eurS(m.amount) }],
    })),
);

/** Pozície, do ktorých sa možno stále prispieva, ale nákupy sa nezapisujú. */
const staleHoldings = computed(() => props.contributions.reconciliation?.stale ?? []);

/** Priznanie, že do pozície sa už neprispieva — upozornenie potom zmizne. */
function stopTracking(id: number) {
    router.patch(`/investments/${id}/contributing`, { contributing: false }, { preserveScroll: true });
}

/** Pravidlo vkladu po poslednom prepočte (server) — pred ním to, čo prišlo so stránkou. */
const rule = computed<Rule>(() => projection.value?.rule ?? props.rule);
/** Vklad, s ktorým projekcia naozaj počíta. */
const effectiveMonthly = computed(() => rule.value.monthly);

/** Odporúčaná miera výberu a s akou sa naozaj počíta. */
const recommended = computed<Recommended>(() => projection.value?.params.withdrawal_recommended ?? props.plan.withdrawal_recommended);
const withdrawalUsed = computed(() => projection.value?.params.withdrawal ?? form.value.withdrawal ?? recommended.value.rate);

/** Plánovaný vklad oproti tomu, čo ti po spotrebe naozaj ostáva. */
const contributionGap = computed(() => {
    const m = props.profile.measured;
    if (!m.has_data) return null;
    return { available: m.savings, planned: effectiveMonthly.value, delta: m.savings - effectiveMonthly.value };
});

/** Rozpis automatických výdavkov v dôchodku — prepočíta sa hneď, ako zmeníš bývanie. */
const spendingBasis = computed(() => {
    const b = props.spending_basis;
    const later = form.value.housing === null || (form.value.housing as unknown) === '' ? null : Number(form.value.housing);
    const auto = later === null ? b.consumption : Math.max(0, b.consumption - b.housing_now) + later;
    return { ...b, housing_later: later, auto, missing_housing: later === null && b.housing_now < 50 };
});
const autoSpending = computed(() => spendingBasis.value.auto);

/** Odkiaľ je mesačný vklad — zmeraný z nákupov, alebo vlastný. */
const monthlySource = computed<'measured' | 'own'>(() =>
    ruleForm.value.mode === 'fixed' && props.contributions.has_data && Math.abs(props.contributions.recommended - form.value.monthly) <= 5
        ? 'measured'
        : 'own',
);

type Source = 'measured' | 'own' | 'assumption';
const sourceLabel: Record<Source, string> = { measured: 'namerané', own: 'tvoje nastavenie', assumption: 'predpoklad' };

/** Každý vstup projekcie: hodnota a odkiaľ je. */
const inputRows = computed(() => {
    const b = spendingBasis.value;
    const m = props.profile.measured;
    const rows: { label: string; value: string; source: Source; note: string }[] = [
        {
            label: 'Štartovacia suma',
            value: eur(projection.value?.start_value ?? props.profile.assets.portfolio),
            source: 'measured',
            note:
                `Portfólio ${eur(props.profile.assets.portfolio)} podľa stránky Investície` +
                (cryptoValue.value > 0 && form.value.crypto_mode === 'exclude' ? `, bez krypta ${eur(cryptoValue.value)}` : '') +
                (includeCash.value ? ` + hotovosť nad cieľ rezervy ${eur(props.profile.investable_cash)}` : '') +
                '. Dlhy sa nerátajú.',
        },
        ...(cryptoValue.value > 0
            ? [
                  {
                      label: 'Krypto',
                      value: cryptoOptions.find((o) => o.key === form.value.crypto_mode)?.label ?? '',
                      source: 'own' as Source,
                      note: `${eur(cryptoValue.value)} — ${cryptoOptions.find((o) => o.key === form.value.crypto_mode)?.note ?? ''}`,
                  },
              ]
            : []),
        {
            label: 'Mesačný vklad',
            value: eur(effectiveMonthly.value) + '/mes.',
            source: monthlySource.value,
            note:
                rule.value.mode === 'percent'
                    ? `${num(rule.value.pct, 0)} % z príjmu ${eur(rule.value.income)} po povinných platbách ${eur(rule.value.fixed)} (splátky z Úverov).`
                    : monthlySource.value === 'measured'
                      ? `Medián tvojich nákupov za posledných ${props.contributions.months} mesiacov.`
                      : props.contributions.has_data
                        ? `Vlastná suma; podľa nákupov reálne posielaš ${eur(props.contributions.recommended)}/mes.`
                        : 'Vlastná suma, v portfóliu zatiaľ nie sú nákupy, z ktorých by sa dal zmerať.',
        },
        ...(rule.value.later
            ? [
                  {
                      label: `Vklad od roku ${rule.value.later.from}`,
                      value: rule.value.later.monthly === null ? 'nezadané' : eur(rule.value.later.monthly) + '/mes.',
                      source: 'own' as Source,
                      note:
                          rule.value.mode === 'percent'
                              ? rule.value.later.income === null
                                  ? 'Doplň čistý príjem po škole.'
                                  : `${num(rule.value.pct, 0)} % z príjmu ${eur(rule.value.later.income)} po povinných platbách ${eur(rule.value.later.fixed)}${rule.value.later.fixed_is_own ? '' : ' (splátky + bývanie neskôr)'}.` +
                                    (rule.value.later.income === props.averageWage.net_estimate
                                        ? ` Príjem je odhad čistej priemernej mzdy — hrubá ${eur(props.averageWage.gross)} za rok ${props.averageWage.year} (${props.averageWage.source}).`
                                        : '')
                              : 'Vlastné nastavenie.',
                  },
              ]
            : []),
        {
            label: 'Výdavky v dôchodku',
            value: eur(form.value.spending || b.auto) + '/mes.',
            source: form.value.spending ? 'own' : 'measured',
            note: form.value.spending
                ? 'Vlastné nastavenie.'
                : b.housing_later === null
                  ? `Dnešná spotreba za ${b.months} mes. (bez vkladov do portfólia, s jednorazovkami aj dovolenkami).`
                  : `Spotreba ${eur(b.consumption)} − dnešné bývanie ${eur(b.housing_now)} + bývanie neskôr ${eur(b.housing_later)}.`,
        },
        {
            label: 'Dnešné bývanie',
            value: eur(b.housing_now) + '/mes.',
            source: 'measured',
            note: 'Priemer kategórie Bývanie a jej podkategórií.',
        },
        {
            label: 'Bývanie neskôr',
            value: b.housing_later === null ? 'nezadané' : eur(b.housing_later) + '/mes.',
            source: 'own',
            note: 'Nahradí dnešné bývanie vo výdavkoch v dôchodku.',
        },
        { label: 'Rok odchodu', value: String(form.value.year), source: 'own', note: `O ${yearsLeft.value} rokov.` },
        {
            label: 'Miera výberu',
            value: num(withdrawalUsed.value, 2) + ' %',
            source: val(form.value.withdrawal) === '' ? 'assumption' : 'own',
            note:
                val(form.value.withdrawal) !== ''
                    ? 'Vlastné nastavenie.'
                    : recommended.value.duration === null
                      ? 'Bežné pravidlo pre 30-ročný dôchodok. Doplň rok narodenia, nech sa prispôsobí dĺžke tvojho dôchodku.'
                      : `Odporúčaná pre dôchodok od ${recommended.value.age} do 90 rokov (${recommended.value.duration} r.).`,
        },
        {
            label: 'Výnos',
            value: '3 / 5 / 7 %',
            source: 'assumption',
            note: 'Ročne po inflácii aj poplatkoch — opatrný, stredný a priaznivý scenár.',
        },
        { label: 'Štátny dôchodok', value: 'neráta sa', source: 'own', note: 'Na desaťročia dopredu sa naň nespoliehame.' },
        {
            label: 'Dane z výnosov',
            value: 'nerátajú sa',
            source: 'assumption',
            note: 'Zjednodušenie — prípadná daň pri predaji investícií sa neodráta.',
        },
    ];
    if (m.has_data) {
        rows.push({
            label: 'Príjem',
            value: eur(m.income) + '/mes.',
            source: 'measured',
            note: `Priemer za ${m.months} mes. bez prijatých pôžičiek. Do projekcie nevstupuje, slúži na porovnanie s vkladom.`,
        });
    }
    return rows;
});

const yearsLeft = computed(() => projection.value?.years ?? Math.max(0, form.value.year - new Date().getFullYear()));
</script>

<template>
    <Head title="Dôchodok" />
    <GrosLayout title="Dôchodok" subtitle="Kedy môžeš prestať pracovať a od čoho to závisí">
        <div class="g-page gros-rise">
            <div class="g-grid">
                <section class="g-card c8">
                    <template v-if="projection?.ok && mid && low && high">
                        <template v-if="freedom">
                            <p class="g-lead">Pracovať nemusíš asi od roku</p>
                            <p class="g-hero">{{ freedom.year ?? `po ${freedom.horizon_year}` }}</p>
                            <p class="say">
                                <template v-if="freedomRange && freedom.year !== null">
                                    Podľa trhu to vyjde v rokoch {{ freedomRange }}, pri výdavkoch {{ eur(freedom.monthly_spending) }} mesačne.
                                </template>
                                <template v-else>Pri tomto tempe to v strednom scenári nevyjde ani do roku {{ freedom.horizon_year }}.</template>
                                <template v-if="!freedom.within_plan && freedom.required_monthly !== null">
                                    Aby to vyšlo už v {{ form.year }}, treba<template v-if="freedom.required_from">
                                        od roku {{ freedom.required_from }}</template
                                    >
                                    vkladať <b>{{ eur(freedom.required_monthly) }}</b> mesačne<template v-if="(freedom.required_extra ?? 0) > 0"
                                        >, o {{ eur(freedom.required_extra ?? 0) }} viac</template
                                    >.
                                    <button
                                        v-if="ruleForm.mode === 'fixed' && !freedom.required_from"
                                        type="button"
                                        class="g-textlink"
                                        @click="useRequired"
                                    >
                                        Vyskúšať
                                    </button>
                                </template>
                            </p>
                        </template>
                        <template v-else>
                            <p class="g-lead">V roku {{ form.year }} budeš mať okolo</p>
                            <p class="g-hero">{{ eurAbout(mid.final) }}</p>
                        </template>
                        <TimeChart
                            style="margin-top: 14px"
                            :points="points"
                            :band="band"
                            :lines="contributed"
                            :markers="markers"
                            :height="270"
                            from-zero
                            name="Vývoj úspor do dôchodku"
                            :describe="describe"
                        />
                        <p class="keys g-note">
                            <span><i style="background: var(--g-accent)"></i>{{ num(mid.real_return, 0) }} % ročne</span>
                            <span><i class="wide"></i>{{ num(low.real_return, 0) }} až {{ num(high.real_return, 0) }} %</span>
                            <span><i style="background: var(--g-silver)"></i>tvoje vklady</span>
                            <span>po inflácii, v dnešných cenách</span>
                        </p>
                    </template>
                    <p v-else class="g-lead">{{ loading ? 'Počítam…' : 'Projekciu sa nepodarilo spočítať.' }}</p>
                </section>

                <section class="g-card c4 levers">
                    <h2 class="g-h2">Skús to posunúť</h2>
                    <div v-if="ruleForm.mode === 'fixed'">
                        <p class="lever">
                            <span>Vklad mesačne</span><b>{{ eur(Number(form.monthly) || 0) }}</b>
                        </p>
                        <RangeInput v-model="form.monthly" :max="monthlyMax" :step="10" label="Mesačný vklad" />
                        <p v-if="contributions.has_data" class="g-note">
                            Podľa nákupov posielaš {{ eur(contributions.recommended) }}.
                            <button v-if="contributionMismatch" type="button" class="g-textlink" @click="useMeasuredContribution">Použiť</button>
                        </p>
                    </div>
                    <div v-else>
                        <p class="lever">
                            <span>Vklad z voľného príjmu</span><b>{{ num(ruleForm.pct, 0) }} %</b>
                        </p>
                        <RangeInput v-model="ruleForm.pct" :max="100" label="Podiel z príjmu" />
                        <p class="g-note">Teraz {{ eur(rule.monthly) }} mesačne.</p>
                    </div>
                    <div>
                        <p class="lever">
                            <span>Výdavky v dôchodku</span><b>{{ eur(spendingSlider) }}</b>
                        </p>
                        <RangeInput v-model="spendingSlider" :min="200" :max="spendingMax" :step="10" label="Výdavky v dôchodku mesačne" />
                        <p class="g-note">
                            <template v-if="form.spending">
                                Dnes to vychádza na {{ eur(autoSpending) }}.
                                <button type="button" class="g-textlink" @click="form.spending = null">Vrátiť</button>
                            </template>
                            <template v-else>Podľa toho, čo míňaš dnes.</template>
                        </p>
                    </div>
                    <div>
                        <p class="lever">
                            <span>Rok odchodu</span><b>{{ form.year }}</b>
                        </p>
                        <RangeInput
                            v-model="form.year"
                            :min="thisYear + 1"
                            :max="Math.max(thisYear + 55, plan.year)"
                            label="Rok odchodu do dôchodku"
                        />
                        <p class="g-note">
                            O {{ yearsLeft }} rokov<template v-if="form.birth_year">, vo veku {{ form.year - form.birth_year }}</template
                            >.
                        </p>
                    </div>
                    <div class="actions">
                        <button type="button" class="g-btn primary" :disabled="saving || !dirty" @click="save">
                            {{ saving ? 'Ukladám…' : dirty ? 'Uložiť plán' : 'Plán je uložený' }}
                        </button>
                        <button v-if="dirty && !saving" type="button" class="g-btn" @click="revert">Zahodiť</button>
                    </div>
                </section>

                <p v-if="spendingBasis.auto <= 0 && !form.spending" class="g-card">
                    Zatiaľ nie sú zapísané žiadne výdavky, z ktorých by sa dal odhadnúť život v dôchodku. Dovtedy ich nastav posuvníkom.
                </p>
                <p v-else-if="spendingBasis.missing_housing && !form.spending" class="g-card warn">
                    Dnes za bývanie {{ spendingBasis.housing_now > 0 ? `platíš len ${eur(spendingBasis.housing_now)} mesačne` : 'neplatíš' }}, takže
                    výdavky v dôchodku vychádzajú podozrivo nízko ({{ eur(spendingBasis.auto) }}) a výsledok je príliš optimistický. Doplň nižšie
                    bývanie neskôr. Priemerná ponuková cena nájmu bytu je 736 € na Slovensku a 948 € v Bratislave (Deloitte Rent Index, Q1 2026).
                </p>

                <section v-if="projection?.ok && mid && low && high" class="g-card">
                    <div class="g-stats wide-stats">
                        <div>
                            <p>V roku {{ form.year }} budeš mať</p>
                            <p class="g-figure">{{ eurAbout(low.final) }} až {{ eurAbout(high.final) }}</p>
                            <p class="g-note">z toho vklady {{ eurAbout(projection.contributed) }}</p>
                        </div>
                        <div>
                            <p>Z toho mesačne</p>
                            <p class="g-figure">{{ eurAbout(low.income) }} až {{ eurAbout(high.income) }}</p>
                            <p class="g-note">pri výbere {{ num(withdrawalUsed, 2) }} % ročne</p>
                        </div>
                        <div v-if="freedom">
                            <p>Na slobodu treba</p>
                            <p class="g-figure">{{ eurAbout(freedom.fire_number) }}</p>
                            <div class="track"><i :style="{ width: Math.min(100, freedom.progress_pct) + '%' }"></i></div>
                            <p class="g-note">máš {{ num(freedom.progress_pct, 1) }} %</p>
                        </div>
                    </div>
                </section>

                <details class="g-card" :open="spendingBasis.missing_housing">
                    <summary><h2 class="g-h2">Presnejšie nastavenie</h2></summary>
                    <div class="fields">
                        <label>
                            <span class="gros-label">Rok narodenia</span>
                            <input v-model.number="form.birth_year" type="number" min="1920" max="2025" placeholder="napr. 1996" class="gros-input" />
                            <span class="g-note">určuje dĺžku dôchodku a mieru výberu</span>
                        </label>
                        <label>
                            <span class="gros-label">Bývanie neskôr, € mesačne</span>
                            <input v-model.number="form.housing" type="number" min="0" step="50" placeholder="napr. 700" class="gros-input" />
                            <span class="g-note">dnes platíš {{ eur(spendingBasis.housing_now) }}</span>
                        </label>
                        <label>
                            <span class="gros-label">Miera výberu, % ročne</span>
                            <input
                                v-model.number="form.withdrawal"
                                type="number"
                                min="0.5"
                                max="10"
                                step="0.05"
                                :placeholder="'odporúčané ' + num(recommended.rate, 2)"
                                class="gros-input"
                            />
                            <span class="g-note">
                                <template v-if="recommended.duration !== null">dôchodok na {{ recommended.duration }} rokov</template>
                                <template v-else>4 % platí pre 30-ročný dôchodok</template>
                            </span>
                        </label>
                    </div>

                    <div class="g-tile">
                        <div class="g-head">
                            <h3>Ako sa určuje vklad</h3>
                            <div class="g-chips">
                                <button type="button" class="g-chip" :class="{ on: ruleForm.mode === 'fixed' }" @click="ruleForm.mode = 'fixed'">
                                    Pevná suma
                                </button>
                                <button type="button" class="g-chip" :class="{ on: ruleForm.mode === 'percent' }" @click="ruleForm.mode = 'percent'">
                                    % z príjmu
                                </button>
                            </div>
                        </div>
                        <p v-if="ruleForm.mode === 'percent'" class="g-note" style="margin-top: 10px">
                            Príjem {{ eur(rule.income) }} mínus povinné platby {{ eur(rule.fixed) }} je {{ eur(rule.base) }}, z toho
                            {{ num(ruleForm.pct, 0) }} % je {{ eur(rule.monthly) }}.
                        </p>
                        <label class="check">
                            <input v-model="ruleForm.later_on" type="checkbox" />
                            <span>Od istého roku sa zmení príjem, napríklad po škole</span>
                        </label>
                        <div v-if="ruleForm.later_on" class="fields">
                            <label>
                                <span class="gros-label">Od roku</span>
                                <input v-model.number="ruleForm.later_from" type="number" min="2026" max="2120" class="gros-input" />
                            </label>
                            <template v-if="ruleForm.mode === 'percent'">
                                <div>
                                    <label for="later-income" class="gros-label">Čistý príjem, € mesačne</label>
                                    <input
                                        id="later-income"
                                        v-model.number="ruleForm.later_income"
                                        type="number"
                                        min="0"
                                        step="50"
                                        placeholder="napr. 1300"
                                        class="gros-input"
                                    />
                                    <button type="button" class="g-note g-textlink" @click="useAverageWage">
                                        priemerná mzda, asi {{ eur(averageWage.net_estimate) }} v čistom
                                    </button>
                                </div>
                                <label>
                                    <span class="gros-label">Povinné platby, € mesačne</span>
                                    <input
                                        v-model.number="ruleForm.later_fixed"
                                        type="number"
                                        min="0"
                                        step="50"
                                        :placeholder="'automaticky ' + eur(rule.later?.fixed ?? rule.fixed)"
                                        class="gros-input"
                                    />
                                </label>
                            </template>
                            <label v-else>
                                <span class="gros-label">Vklad od toho roku, € mesačne</span>
                                <input v-model.number="ruleForm.later_monthly" type="number" min="0" step="10" class="gros-input" />
                            </label>
                        </div>
                        <p v-if="ruleForm.later_on && rule.later" class="g-note">
                            <template v-if="rule.mode === 'percent' && rule.later.base !== null">
                                Od {{ rule.later.from }}: príjem {{ eur(rule.later.income ?? 0) }} mínus povinné platby {{ eur(rule.later.fixed)
                                }}<template v-if="!rule.later.fixed_is_own"> (splátky a bývanie neskôr)</template>, vklad
                                <b>{{ eur(rule.later.monthly ?? 0) }}</b
                                >.
                            </template>
                            <template v-else-if="rule.later.monthly === null">
                                Doplň {{ rule.mode === 'percent' ? 'príjem' : 'vklad' }} od roku {{ rule.later.from }}.
                            </template>
                            <template v-else>Od {{ rule.later.from }} vklad {{ eur(rule.later.monthly) }} mesačne.</template>
                        </p>
                    </div>

                    <label v-if="profile.investable_cash > 0" class="check">
                        <input v-model="includeCash" type="checkbox" />
                        <span>Započítať aj {{ eur(profile.investable_cash) }} hotovosti nad cieľ rezervy</span>
                    </label>
                    <p class="g-note" style="margin-top: 12px">
                        Štartuje sa z portfólia {{ eur(profile.assets.portfolio) }}. Hotovosť {{ eur(profile.assets.cash)
                        }}<template v-if="profile.assets.debt > 0"> a dlhy {{ eur(profile.assets.debt) }}</template> do projekcie nevstupujú.
                    </p>
                </details>

                <section v-if="contributions.has_data" class="g-card" :class="{ c7: profile.measured.has_data }">
                    <div class="g-head">
                        <h2>Čo naozaj posielaš</h2>
                        <span>{{ eur(contributions.recommended) }} v bežnom mesiaci</span>
                    </div>
                    <MonthlyBars style="margin-top: 50px" :items="contributionBars" :height="140" :bar-max="38" />
                    <p v-if="contributions.lumps?.length" class="g-note" style="margin-top: 12px">
                        Sivé stĺpce sú jednorazové vklady. Plán počíta s bežným mesiacom, nie s priemerom {{ eur(contributions.mean ?? 0) }}, inak by
                        predpokladal, že ich posielaš stále.
                    </p>
                    <div v-if="staleHoldings.length" class="stale">
                        <p class="g-note">
                            Do týchto pozícií dlho nepribudol nákup. Ak do nich stále prispievaš, <Link href="/investments">doplň ho</Link>.
                        </p>
                        <p v-for="s in staleHoldings" :key="s.id" class="lever">
                            <span
                                ><b>{{ s.ticker }}</b> pred {{ s.months_since }} mesiacmi</span
                            >
                            <button type="button" class="g-btn" @click="stopTracking(s.id)">Už neprispievam</button>
                        </p>
                    </div>
                    <p v-else-if="contributions.reconciliation?.mismatch" class="g-note g-warn" style="margin-top: 12px">
                        Nákupov je zapísaných {{ eur(contributions.reconciliation.recorded) }}, no v kategórii Investície je
                        {{ eur(contributions.reconciliation.booked) }}. Jeden zo záznamov nie je úplný.
                    </p>
                </section>

                <section v-if="profile.measured.has_data" class="g-card" :class="{ c5: contributions.has_data }">
                    <div class="g-head">
                        <h2>Zmestí sa to do mesiaca?</h2>
                        <span>priemer za {{ profile.measured.months }} mes.</span>
                    </div>
                    <dl>
                        <div>
                            <dt>Príjem</dt>
                            <dd>{{ eur(profile.measured.income) }}</dd>
                        </div>
                        <div>
                            <dt>Spotreba</dt>
                            <dd>−{{ eur(profile.measured.consumption) }}</dd>
                        </div>
                        <div>
                            <dt>Zostáva</dt>
                            <dd :class="{ 'g-bad': profile.measured.savings < 0 }">{{ eurS(profile.measured.savings) }}</dd>
                        </div>
                        <div>
                            <dt>Vklad podľa plánu</dt>
                            <dd>−{{ eur(effectiveMonthly) }}</dd>
                        </div>
                    </dl>
                    <p v-if="contributionGap" class="say">
                        <template v-if="contributionGap.delta > 20"
                            >Po vklade ešte zostane {{ eur(contributionGap.delta) }}, je z čoho pridať.</template
                        >
                        <template v-else-if="contributionGap.delta < -20">
                            Na vklad mesačne chýba {{ eur(contributionGap.delta) }}. Projekcia ráta s plánom, nie s realitou.
                        </template>
                        <template v-else>Vklad sedí s tým, čo zostáva.</template>
                    </p>
                </section>

                <section v-if="cryptoValue > 0" class="g-card">
                    <div class="g-head">
                        <h2>Krypto v pláne</h2>
                        <span>{{ eur(cryptoValue) }}, {{ num(allocation.crypto_pct, 0) }} % portfólia</span>
                    </div>
                    <p class="g-note" style="margin-top: 4px">
                        Dlhodobý výnos preň nikto nepozná. Rozdiel medzi voľbami ukazuje, koľko z plánu na ňom stojí.
                    </p>
                    <div class="options">
                        <button
                            v-for="o in cryptoOptions"
                            :key="o.key"
                            type="button"
                            class="g-tile"
                            :class="{ on: form.crypto_mode === o.key }"
                            :aria-pressed="form.crypto_mode === o.key"
                            @click="form.crypto_mode = o.key"
                        >
                            <b>{{ o.label }}</b>
                            <span class="g-note">{{ o.note }}</span>
                            <span v-if="cryptoAlternatives[o.key]">
                                Sloboda {{ cryptoAlternatives[o.key]?.freedom_year ?? '—' }}, v {{ form.year }}
                                {{ eurAbout(cryptoAlternatives[o.key]?.final ?? 0) }}
                            </span>
                        </button>
                    </div>
                </section>

                <p v-if="allocation.stock_pct >= 20" class="g-card warn">
                    Jednotlivé akcie tvoria {{ num(allocation.stock_pct, 0) }} % portfólia. Výnosy 3 až 7 % platia pre rozložené ETF, jedna firma môže
                    dopadnúť výrazne lepšie aj horšie.
                </p>

                <details class="g-card">
                    <summary><h2 class="g-h2">Z čoho sa to počíta</h2></summary>
                    <dl class="inputs">
                        <div v-for="row in inputRows" :key="row.label">
                            <dt>
                                {{ row.label }} <span class="g-pill">{{ sourceLabel[row.source] }}</span>
                                <small>{{ row.note }}</small>
                            </dt>
                            <dd>{{ row.value }}</dd>
                        </div>
                    </dl>
                    <p class="say">
                        Aký výnos prinesie trh za 30 až 40 rokov, nevie nikto, a práve od toho výsledok závisí najviac. Preto tri predpoklady: 3, 5 a
                        7 % ročne po inflácii aj poplatkoch. Stredných 5 % zodpovedá dlhodobému reálnemu výnosu svetových akcií za vyše sto rokov
                        (Dimson, Marsh, Staunton).
                    </p>
                    <p class="say">
                        Suma potrebná na slobodu sú ročné výdavky delené mierou výberu. Štátny dôchodok sa neráta, ak príde, je to rezerva navyše. Nie
                        je to predpoveď ani záruka: model neráta s daňami, s prepadom trhu tesne pred odchodom ani so zmenou príjmu či výdavkov.
                    </p>
                </details>
            </div>
        </div>
    </GrosLayout>
</template>

<style scoped>
.say {
    max-width: 76ch;
    margin-top: 8px;
    font-size: 13.5px;
    line-height: 1.6;
    color: var(--g-ink-2);
}
b {
    font-weight: 600;
    color: var(--g-ink);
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
.wide-stats {
    grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
}
.wide-stats .g-figure {
    white-space: normal;
}
.levers {
    display: flex;
    flex-direction: column;
    gap: 22px;
}
.lever {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 12px;
    color: var(--g-ink-2);
}
.levers .lever b {
    font-family: 'Bricolage Grotesque', ui-sans-serif, system-ui, sans-serif;
    font-size: 21px;
    font-weight: 700;
    letter-spacing: -0.5px;
    font-variant-numeric: tabular-nums;
}
.actions {
    display: flex;
    gap: 8px;
    margin-top: auto;
}
.actions .primary {
    flex: 1;
}
.warn {
    background: var(--g-warn-bg);
    color: var(--g-warn);
    line-height: 1.6;
}
.track {
    height: 6px;
    margin: 7px 0 5px;
    border-radius: 3px;
    background: var(--g-track);
}
.track i {
    display: block;
    height: 100%;
    min-width: 4px;
    border-radius: 3px;
    background: var(--g-accent);
}
summary {
    cursor: pointer;
}
summary h2 {
    display: inline;
}
h3 {
    font-size: 14px;
    font-weight: 600;
}
.fields {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
    gap: 14px;
    margin: 18px 0;
}
.fields .g-note {
    display: block;
    margin-top: 5px;
}
.check {
    display: flex;
    align-items: center;
    gap: 9px;
    margin-top: 14px;
    cursor: pointer;
}
.check input {
    width: 18px;
    height: 18px;
    border-radius: 5px;
    accent-color: var(--g-primary);
}
.stale {
    display: grid;
    gap: 8px;
    margin-top: 14px;
}
.stale .lever {
    align-items: center;
}
dl {
    margin-top: 12px;
}
dl div {
    display: flex;
    justify-content: space-between;
    gap: 20px;
    padding: 10px 0;
    border-bottom: 1px solid var(--g-line);
}
dt {
    color: var(--g-ink-2);
}
dd {
    font-weight: 600;
    white-space: nowrap;
    font-variant-numeric: tabular-nums;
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
.options {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
    gap: 10px;
    margin-top: 14px;
}
.options button {
    display: flex;
    flex-direction: column;
    gap: 5px;
    text-align: left;
}
.options button > :last-child {
    margin-top: auto;
}
.options .on {
    background: var(--g-accent-bg);
    box-shadow: inset 0 0 0 1.5px var(--g-accent);
}
</style>
