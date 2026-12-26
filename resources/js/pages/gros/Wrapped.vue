<script setup lang="ts">
import MonthlyBars from '@/components/gros/MonthlyBars.vue';
import RankList from '@/components/gros/RankList.vue';
import ResolutionList from '@/components/gros/ResolutionList.vue';
import WrappedAnalysis from '@/components/gros/WrappedAnalysis.vue';
import WrappedStories from '@/components/gros/WrappedStories.vue';
import { useGros } from '@/composables/useGros';
import { useWrappedImage } from '@/composables/useWrappedImage';
import GrosLayout from '@/layouts/GrosLayout.vue';
import { changePct, paragraphs, type NextResolution, type WrappedHistoryRow, type WrappedPayload } from '@/lib/wrapped';
import { Head, router, usePage } from '@inertiajs/vue3';
import { Download, Lock, LockOpen, Play, RefreshCw, Sparkles } from 'lucide-vue-next';
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';

const props = defineProps<{
    year: number | null;
    years: number[];
    wrapped: WrappedPayload | null;
    history: WrappedHistoryRow[];
    nextResolutions: NextResolution[];
}>();

const { eur, eurS, num, formatDate, primary, masked } = useGros();
const { download, busy: imageBusy } = useWrappedImage();
const page = usePage();

const d = computed(() => props.wrapped?.data ?? null);
const showStories = ref(false);
const confirmFinalize = ref(false);
const working = ref<'finalize' | 'reopen' | 'analysis' | null>(null);
const analysisError = computed(() => (page.props.errors as Record<string, string> | undefined)?.analysis ?? props.wrapped?.analysisError ?? null);
const analyzing = computed(() => props.wrapped?.analysisStatus === 'pending');

// analýza beží na serveri pár minút — stránka sa medzitým sama obnovuje
let poll: ReturnType<typeof setInterval> | null = null;
function stopPoll() {
    if (poll) clearInterval(poll);
    poll = null;
}
watch(
    analyzing,
    (on) => {
        stopPoll();
        if (on) poll = setInterval(() => router.reload({ only: ['wrapped', 'nextResolutions'] }), 5000);
    },
    { immediate: true },
);
onUnmounted(stopPoll);

// prvé otvorenie roka = rovno príbeh
onMounted(() => {
    if (props.wrapped && !props.wrapped.seen) showStories.value = true;
});
watch(
    () => props.year,
    () => {
        confirmFinalize.value = false;
        if (props.wrapped && !props.wrapped.seen) showStories.value = true;
    },
);

function closeStories() {
    showStories.value = false;
    if (props.wrapped && !props.wrapped.seen && props.year) {
        router.post('/wrapped/' + props.year + '/seen', {}, { preserveScroll: true, preserveState: true, only: ['wrapped'] });
    }
}

function selectYear(y: number) {
    router.get('/wrapped', { year: y }, { preserveScroll: true });
}

function finalize() {
    if (!props.year) return;
    working.value = 'finalize';
    router.post(
        '/wrapped/' + props.year + '/finalize',
        {},
        { preserveScroll: true, onFinish: () => ((working.value = null), (confirmFinalize.value = false)) },
    );
}
function reopen() {
    if (!props.year) return;
    working.value = 'reopen';
    router.delete('/wrapped/' + props.year + '/finalize', { preserveScroll: true, onFinish: () => (working.value = null) });
}
function analyze() {
    if (!props.year) return;
    working.value = 'analysis';
    router.post('/wrapped/' + props.year + '/analysis', {}, { preserveScroll: true, onFinish: () => (working.value = null) });
}

const prev = computed(() => d.value?.previous ?? null);
// do príbehu ide titulok a prvý odsek analýzy (alebo starší krátky komentár)
const storyComment = computed(() => {
    const a = props.wrapped?.analysis;
    if (a) return a.headline + ' ' + (paragraphs(a.summary)[0] ?? '');
    return props.wrapped?.comment ?? null;
});
const pctS = (n: number) => (n >= 0 ? '+' : '−') + num(Math.abs(n), Math.abs(n) >= 10 ? 0 : 1) + ' %';

/** Zmena oproti rovnakým dňom minulého roka, pri výdavkoch je rast zlý. */
const changes = computed(() => {
    const p = prev.value;
    const t = d.value?.totals;
    if (!p || !t) return null;
    const row = (now: number, before: number, goodUp: boolean) => {
        const pct = changePct(now, before);
        // násobky nič nehovoria (napr. minulý rok začal na jeseň), vtedy radšej predošlá suma
        if (pct === null || Math.abs(pct) > 100) return { text: `predtým ${eur(before)}`, tone: '' };
        return { text: pctS(pct), tone: (goodUp ? pct >= 0 : pct <= 0) ? 'g-good' : 'g-bad' };
    };
    return { income: row(t.income, p.income, true), expense: row(t.expense, p.expense, false) };
});
const categories = computed(() =>
    (d.value?.categories.top ?? []).map((c) => ({
        label: c.name,
        note:
            c.changePct === null ? undefined : Math.abs(c.changePct) > 100 && c.previous !== null ? `predtým ${eur(c.previous)}` : pctS(c.changePct),
        amount: c.amount,
        color: c.color,
    })),
);
const monthHover = ref<number | null>(null);
const monthBars = computed(() =>
    (d.value?.months.list ?? []).map((m) => ({
        label: m.label,
        name: m.name,
        bars: [
            { value: m.income, color: 'var(--g-good-fill)', title: `Príjmy ${eur(m.income)}` },
            { value: m.expense, color: 'var(--g-silver)', title: `Výdavky ${eur(m.expense)}` },
        ],
    })),
);
const shownMonth = computed(() => (monthHover.value === null ? null : (d.value?.months.list[monthHover.value] ?? null)));
const openMonth = (i: number) =>
    router.get('/analytics', { period: 'month', ref: `${props.year}-${String(d.value!.months.list[i].month).padStart(2, '0')}` });
const hasWealth = computed(() => !!d.value && !!(d.value.investments || d.value.netWorth || d.value.goals.length));
/** Zvyky, majetok a bločky vyplnia riadok, nech ich je koľko chce. */
const trio = computed(() => (hasWealth.value && d.value?.receipts ? 'third' : hasWealth.value || d.value?.receipts ? 'half' : ''));
const maxHistory = computed(() => Math.max(1, ...props.history.map((h) => Math.max(h.income, h.expense))));
</script>

<template>
    <Head :title="year ? 'Wrapped ' + year : 'Wrapped'" />
    <GrosLayout :title="year ? 'Wrapped ' + year : 'Wrapped'" subtitle="Rok v číslach, uložený na porovnanie">
        <template #action>
            <button v-if="d" type="button" class="g-btn primary play" @click="showStories = true">
                <Play :size="16" /> <span>Prehrať príbeh</span>
            </button>
        </template>

        <div class="g-page gros-rise">
            <div v-if="!d" class="g-card g-empty">
                <strong>Zatiaľ nie je z čoho skladať</strong>
                <p>Wrapped sa ukáže, keď budú zapísané transakcie aspoň za jeden rok. Bežiaci rok sa otvára v decembri.</p>
                <a href="/transactions" class="g-btn primary">Prejsť na transakcie</a>
            </div>

            <template v-else>
                <div class="bar">
                    <div class="g-chips">
                        <button v-for="y in years" :key="y" type="button" class="g-chip" :class="{ on: y === year }" @click="selectYear(y)">
                            {{ y }}
                        </button>
                    </div>
                    <div class="tools">
                        <span class="g-note state">
                            <Lock v-if="wrapped!.final" :size="13" />
                            {{
                                wrapped!.final
                                    ? 'Uzavreté ' + formatDate(wrapped!.finalizedAt!.slice(0, 10))
                                    : d.partial
                                      ? 'Predbežné, rok ešte beží'
                                      : 'Neuzavreté, čísla sa ešte môžu zmeniť'
                            }}
                        </span>
                        <button type="button" class="g-btn" :disabled="imageBusy" @click="download(d)"><Download :size="15" /> Obrázok</button>
                        <button v-if="wrapped!.final" type="button" class="g-btn" :disabled="working !== null" @click="reopen">
                            <LockOpen :size="15" /> Znova otvoriť
                        </button>
                        <template v-else-if="wrapped!.canFinalize">
                            <button v-if="!confirmFinalize" type="button" class="g-btn" @click="confirmFinalize = true">
                                <Lock :size="15" /> Uzavrieť rok
                            </button>
                            <template v-else>
                                <button type="button" class="g-btn primary" :disabled="working !== null" @click="finalize">
                                    {{ working === 'finalize' ? 'Uzatváram…' : `Áno, za ${year} už nič nepribudne` }}
                                </button>
                                <button type="button" class="g-btn" @click="confirmFinalize = false">Nie</button>
                            </template>
                        </template>
                    </div>
                </div>
                <p v-if="!wrapped!.final && wrapped!.canFinalize" class="g-note hint">
                    Uzavretím sa čísla zmrazia, neskoršie úpravy ich nezmenia. Claude k roku napíše analýzu s cieľmi na ďalší.
                </p>

                <div class="g-grid">
                    <section class="g-card c7 persona" :style="{ '--p': primary }">
                        <span class="emoji">{{ d.persona.emoji }}</span>
                        <div>
                            <p>Osobnosť roka</p>
                            <h2 class="font-display">{{ d.persona.title }}</h2>
                            <p>{{ d.persona.reason }}</p>
                        </div>
                    </section>

                    <section class="g-card c5 analysis">
                        <div class="g-head">
                            <h2>Analýza od Clauda</h2>
                            <button type="button" class="ask" :disabled="working !== null || analyzing" @click="analyze">
                                <RefreshCw v-if="analyzing || wrapped!.analysis" :size="14" :class="{ spin: analyzing || working === 'analysis' }" />
                                <Sparkles v-else :size="14" />
                                {{ analyzing ? 'Pracuje' : wrapped!.analysis ? 'Prepracovať' : 'Spraviť teraz' }}
                            </button>
                        </div>
                        <p v-if="analyzing" class="say">
                            Claude prechádza celý rok, kategórie, mesiace, investície aj minulé roky. Trvá to minútu až tri, stránka sa obnoví sama.
                        </p>
                        <template v-else-if="wrapped!.analysis">
                            <p class="headline font-display">{{ masked(wrapped!.analysis.headline) }}</p>
                            <p class="say">{{ masked(paragraphs(wrapped!.analysis.summary)[0] ?? '') }}</p>
                            <a href="#analyza" class="g-note g-textlink">Celá analýza a ciele</a>
                        </template>
                        <p v-else-if="wrapped!.comment" class="say">{{ masked(wrapped!.comment) }}</p>
                        <p v-else class="say">Zhrnutie roka s odporúčaniami a cieľmi na ďalší. Pri uzavretí roka sa spraví samo.</p>
                        <p v-if="analysisError && !analyzing" class="g-note g-bad">{{ analysisError }}</p>
                    </section>

                    <section class="g-card">
                        <div class="figures">
                            <div>
                                <p class="g-lead">Za rok zostalo</p>
                                <p class="g-hero">{{ eurS(d.totals.saved) }}</p>
                                <p class="g-note">
                                    {{ num(d.totals.savingsRate) }} % z príjmu<template v-if="prev"
                                        >, rok predtým {{ num(prev.savingsRate) }} %</template
                                    >
                                </p>
                            </div>
                            <div class="g-stats">
                                <div>
                                    <p>Príjmy</p>
                                    <p class="g-figure">{{ eur(d.totals.income) }}</p>
                                    <p v-if="changes" class="g-note" :class="changes.income.tone">
                                        {{ changes.income.text }}
                                    </p>
                                </div>
                                <div>
                                    <p>Výdavky</p>
                                    <p class="g-figure">{{ eur(d.totals.expense) }}</p>
                                    <p v-if="changes" class="g-note" :class="changes.expense.tone">
                                        {{ changes.expense.text }}
                                    </p>
                                </div>
                                <div>
                                    <p>Denne v priemere</p>
                                    <p class="g-figure">{{ eur(d.totals.perDay) }}</p>
                                    <p class="g-note">{{ num(d.totals.count) }} transakcií</p>
                                </div>
                                <div>
                                    <p>Dni bez míňania</p>
                                    <p class="g-figure">{{ num(d.days.noSpend) }}</p>
                                    <p class="g-note">z {{ num(d.days.tracked) }}, najviac {{ d.days.longestStreak }} za sebou</p>
                                </div>
                            </div>
                        </div>
                        <p v-if="prev" class="g-note" style="margin-top: 14px">Porovnáva sa s obdobím {{ prev.label }}.</p>
                    </section>

                    <section class="g-card c7">
                        <div class="g-head">
                            <h2>{{ shownMonth ? shownMonth.name : 'Po mesiacoch' }}</h2>
                            <span v-if="shownMonth">príjmy {{ eur(shownMonth.income) }}, výdavky {{ eur(shownMonth.expense) }}</span>
                            <span v-else>v priemere {{ eur(d.months.average) }} výdavkov</span>
                        </div>
                        <MonthlyBars
                            v-model:hover="monthHover"
                            style="margin-top: 20px"
                            :items="monthBars"
                            :height="210"
                            :bar-max="16"
                            :tooltip="false"
                            pickable
                            @pick="openMonth"
                        />
                        <p v-if="d.months.max || d.months.min" class="say">
                            <template v-if="d.months.max"
                                >Najdrahší bol {{ d.months.max.name.toLowerCase() }}, {{ eur(d.months.max.expense) }}.
                            </template>
                            <template v-if="d.months.min"
                                >Najlacnejší {{ d.months.min.name.toLowerCase() }}, {{ eur(d.months.min.expense) }}.</template
                            >
                        </p>
                    </section>

                    <section class="g-card c5">
                        <h2 class="g-h2">Kam išli peniaze</h2>
                        <RankList :rows="categories" />
                        <p v-if="d.categories.rise || d.categories.drop" class="say">
                            <template v-if="d.categories.rise"
                                >Najviac narástlo: {{ d.categories.rise.name }}, o {{ eur(d.categories.rise.diff ?? 0) }}.
                            </template>
                            <template v-if="d.categories.drop"
                                >Najviac kleslo: {{ d.categories.drop.name }}, o {{ eur(Math.abs(d.categories.drop.diff ?? 0)) }}.</template
                            >
                        </p>
                    </section>

                    <section class="g-card" :class="trio">
                        <h2 class="g-h2">Zvyky</h2>
                        <dl>
                            <div v-if="d.weekday">
                                <dt>Najdrahší deň v týždni</dt>
                                <dd>
                                    {{ d.weekday.top.name }} <small>{{ eur(d.weekday.top.amount) }}</small>
                                </dd>
                            </div>
                            <div v-if="d.biggestExpense">
                                <dt>Najväčší výdavok</dt>
                                <dd>
                                    {{ d.biggestExpense.note || d.biggestExpense.category || 'bez popisu' }}
                                    <small>{{ eur(d.biggestExpense.amount) }}</small>
                                </dd>
                            </div>
                            <div v-if="d.days.streakFrom && d.days.streakTo">
                                <dt>Najdlhšie bez míňania</dt>
                                <dd>
                                    {{ d.days.longestStreak }} dní
                                    <small>{{ formatDate(d.days.streakFrom) }} až {{ formatDate(d.days.streakTo) }}</small>
                                </dd>
                            </div>
                            <div v-if="d.subscriptions">
                                <dt>Predplatné</dt>
                                <dd>
                                    {{ eur(d.subscriptions.yearly) }} <small>{{ d.subscriptions.count }} služieb</small>
                                </dd>
                            </div>
                            <div v-for="e in d.events" :key="e.name">
                                <dt>{{ e.name }}</dt>
                                <dd>{{ eur(e.amount) }}</dd>
                            </div>
                        </dl>
                    </section>

                    <section v-if="hasWealth" class="g-card" :class="trio">
                        <h2 class="g-h2">Majetok</h2>
                        <dl>
                            <template v-if="d.netWorth">
                                <div>
                                    <dt>Čisté imanie na konci</dt>
                                    <dd>
                                        {{ eurS(d.netWorth.end) }}
                                        <small v-if="d.netWorth.change !== null" :class="d.netWorth.change >= 0 ? 'g-good' : 'g-bad'"
                                            >{{ d.netWorth.change >= 0 ? '+' : '−' }}{{ eur(Math.abs(d.netWorth.change)) }}</small
                                        >
                                    </dd>
                                </div>
                                <div v-if="d.netWorth.newDebt > 0">
                                    <dt>Nový úver</dt>
                                    <dd>{{ eur(d.netWorth.newDebt) }}</dd>
                                </div>
                                <div v-if="d.netWorth.debtRepaid > 0">
                                    <dt>Splatený dlh</dt>
                                    <dd>{{ eur(d.netWorth.debtRepaid) }}</dd>
                                </div>
                            </template>
                            <template v-if="d.investments">
                                <div>
                                    <dt>Investované</dt>
                                    <dd>
                                        {{ eur(d.investments.bought) }}
                                        <small v-if="d.investments.investedPct !== null">{{ num(d.investments.investedPct, 1) }} % príjmu</small>
                                    </dd>
                                </div>
                                <div v-if="d.investments.sold > 0">
                                    <dt>Predané</dt>
                                    <dd>{{ eur(d.investments.sold) }}</dd>
                                </div>
                                <div v-if="d.investments.gain !== null">
                                    <dt>Zhodnotenie trhom</dt>
                                    <dd :class="d.investments.gain >= 0 ? 'g-good' : 'g-bad'">
                                        {{ d.investments.gain >= 0 ? '+' : '−' }}{{ eur(Math.abs(d.investments.gain)) }}
                                        <small v-if="d.investments.gainPct !== null">{{ pctS(d.investments.gainPct) }}</small>
                                    </dd>
                                </div>
                                <div v-if="d.investments.best">
                                    <dt>Najlepšia pozícia</dt>
                                    <dd>
                                        {{ d.investments.best.ticker }} <small>{{ eurS(d.investments.best.gain) }}</small>
                                    </dd>
                                </div>
                            </template>
                            <div v-if="d.goals.length">
                                <dt>Splnené ciele</dt>
                                <dd>{{ d.goals.join(', ') }}</dd>
                            </div>
                        </dl>
                    </section>

                    <section v-if="d.receipts" class="g-card" :class="trio">
                        <h2 class="g-h2">Z bločkov</h2>
                        <dl>
                            <div>
                                <dt>Dokladov</dt>
                                <dd>
                                    {{ num(d.receipts.receipts) }} <small>{{ eur(d.receipts.spent) }}</small>
                                </dd>
                            </div>
                            <div v-if="d.receipts.frequentItem">
                                <dt>Najčastejšie</dt>
                                <dd>
                                    {{ d.receipts.frequentItem.name }} <small>{{ d.receipts.frequentItem.purchases }}×</small>
                                </dd>
                            </div>
                            <div v-if="d.receipts.topItem">
                                <dt>Najviac peňazí</dt>
                                <dd>
                                    {{ d.receipts.topItem.name }} <small>{{ eur(d.receipts.topItem.spent) }}</small>
                                </dd>
                            </div>
                            <div v-if="d.receipts.topMerchant">
                                <dt>Obchod roka</dt>
                                <dd>
                                    {{ d.receipts.topMerchant.merchant }} <small>{{ eur(d.receipts.topMerchant.spent) }}</small>
                                </dd>
                            </div>
                            <div v-if="d.receipts.discounts > 0">
                                <dt>Ušetrené na zľavách</dt>
                                <dd>{{ eur(d.receipts.discounts) }}</dd>
                            </div>
                        </dl>
                    </section>

                    <!-- s analýzou ciele ukáže ona -->
                    <section v-if="d.resolutions?.length && !wrapped!.analysis" class="g-card">
                        <h2 class="g-h2">Ciele na rok {{ year }}</h2>
                        <div style="margin-top: 14px"><ResolutionList :items="d.resolutions" /></div>
                    </section>
                </div>

                <div v-if="wrapped!.analysis" id="analyza">
                    <WrappedAnalysis :year="year!" :data="d" :history="history" :analysis="wrapped!.analysis" :next-resolutions="nextResolutions" />
                </div>

                <section v-if="history.length > 1" class="g-card years">
                    <h2 class="g-h2">Rok po roku</h2>
                    <div class="scroll">
                        <table>
                            <thead>
                                <tr>
                                    <th>Rok</th>
                                    <th class="wide">Príjmy a výdavky</th>
                                    <th>Príjmy</th>
                                    <th>Výdavky</th>
                                    <th>Zostalo</th>
                                    <th>Z príjmu</th>
                                    <th>Investované</th>
                                    <th class="text">Osobnosť</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="h in [...history].reverse()" :key="h.year" :class="{ now: h.year === year }">
                                    <th>
                                        <button type="button" class="font-display" @click="selectYear(h.year)">
                                            {{ h.year }} <Lock v-if="h.final" :size="12" aria-label="uzavretý" />
                                        </button>
                                    </th>
                                    <td class="wide">
                                        <span class="pair">
                                            <i :style="{ width: (h.income / maxHistory) * 100 + '%', background: 'var(--g-good-fill)' }"></i>
                                            <i :style="{ width: (h.expense / maxHistory) * 100 + '%', background: 'var(--g-silver)' }"></i>
                                        </span>
                                    </td>
                                    <td>{{ eur(h.income) }}</td>
                                    <td>{{ eur(h.expense) }}</td>
                                    <td :class="{ 'g-bad': h.saved < 0 }">{{ eurS(h.saved) }}</td>
                                    <td>{{ num(h.savingsRate) }} %</td>
                                    <td>{{ eur(h.invested) }}</td>
                                    <td class="text">{{ h.persona ?? '—' }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>

                <p class="g-note hint">
                    Obdobie {{ formatDate(d.from) }} až {{ formatDate(d.to) }}. Počíta sa ako v Analýzach: bez prevodov a vkladov do portfólia,
                    výdavky po odrátaní vrátení. Rozbehnutý rok sa porovnáva s rovnakými dňami minulého.
                </p>
            </template>
        </div>

        <WrappedStories v-if="showStories && d" :data="d" :comment="storyComment && masked(storyComment)" @close="closeStories" />
    </GrosLayout>
</template>

<style scoped>
.bar,
.tools {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
}
.bar {
    justify-content: space-between;
    margin-bottom: 14px;
}
.state {
    display: flex;
    align-items: center;
    gap: 5px;
    margin-right: 4px;
}
.hint {
    max-width: 90ch;
    margin-bottom: 14px;
}
.persona {
    display: flex;
    min-height: 190px;
    align-items: center;
    gap: 22px;
    background: radial-gradient(120% 160% at 100% 100%, #f0557d 0%, transparent 46%), linear-gradient(150deg, #17122f, var(--p));
    color: #fff;
}
.persona .emoji {
    font-size: clamp(52px, 9cqi, 84px);
    line-height: 1;
}
.persona h2 {
    margin: 3px 0 7px;
    font-size: clamp(26px, 4.4cqi, 42px);
    font-weight: 700;
    line-height: 1.05;
    letter-spacing: -1px;
    text-wrap: balance;
}
.persona p {
    opacity: 0.86;
}
.analysis {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
}
.analysis .g-head {
    width: 100%;
}
.ask {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 7px 12px;
    border-radius: 11px;
    background: var(--g-raise);
    font-size: 13px;
    font-weight: 600;
    color: var(--g-ink);
}
.ask:disabled {
    opacity: 0.6;
}
.headline {
    margin-top: 12px;
    font-size: 19px;
    font-weight: 700;
    line-height: 1.3;
}
.say {
    margin-top: 10px;
    font-size: 13.5px;
    line-height: 1.6;
    color: var(--g-ink-2);
}
.analysis > a {
    margin-top: 10px;
}
.figures {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-start;
    justify-content: space-between;
    gap: 18px 44px;
}
.figures .g-stats {
    flex: 1 1 260px;
    grid-template-columns: repeat(4, 1fr);
    min-width: 0;
    gap: 16px 24px;
    max-width: 720px;
}
dl {
    margin-top: 8px;
}
dl div {
    display: flex;
    justify-content: space-between;
    gap: 16px;
    padding: 10px 0;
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
    text-align: right;
    font-variant-numeric: tabular-nums;
}
dd small {
    display: block;
    font-size: 12.5px;
    font-weight: 400;
    color: var(--g-ink-3);
}
dd small.g-good {
    color: var(--g-good);
}
dd small.g-bad {
    color: var(--g-bad);
}
#analyza,
.years {
    margin-top: 14px;
}
.years + .hint {
    margin-top: 14px;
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
    text-align: left;
}
tbody th button {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    font-size: 16px;
    font-weight: 700;
}
.now th button {
    color: var(--g-accent);
}
.wide {
    width: 26%;
    min-width: 110px;
}
.wide,
.text {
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
.spin {
    animation: spin 1s linear infinite;
}
@keyframes spin {
    to {
        transform: rotate(360deg);
    }
}
@container (max-width: 960px) {
    .figures .g-stats {
        grid-template-columns: repeat(2, 1fr);
    }
}
@media (max-width: 859.9px) {
    .play {
        width: 38px;
        height: 38px;
        padding: 0;
    }
    .play span {
        display: none;
    }
}
@media (max-width: 560px) {
    .state {
        width: 100%;
    }
}
</style>
