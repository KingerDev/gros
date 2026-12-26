<script setup lang="ts">
import { useGros } from '@/composables/useGros';
import { useWrappedImage } from '@/composables/useWrappedImage';
import { changePct, SLIDE_BACKGROUNDS, type WrappedData } from '@/lib/wrapped';
import { Download, Pause, Play, X } from 'lucide-vue-next';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';

// Príbeh na celú obrazovku v štýle „Wrapped": slajdy idú samy, ťuknutie vľavo
// = späť, vpravo = ďalej, podržanie = pauza, šípky a Esc na klávesnici.
const props = defineProps<{ data: WrappedData; comment: string | null }>();
const emit = defineEmits<{ close: [] }>();

const { eur, eurS, num, formatDate } = useGros();
const { download, busy } = useWrappedImage();

const d = computed(() => props.data);

const slides = computed(() => {
    const x = d.value;
    const s: string[] = ['intro', 'money', 'rate'];
    if (x.categories.top.length) s.push('categories');
    if (x.categories.rise || x.categories.drop) s.push('change');
    if (x.months.max) s.push('months');
    if (x.weekday || x.biggestExpense) s.push('habits');
    if (x.days.tracked > 0) s.push('nospend');
    if (x.events.length) s.push('events');
    if (x.subscriptions) s.push('subscriptions');
    if (x.receipts) s.push('receipts');
    if (x.investments) s.push('investments');
    if (x.netWorth) s.push('networth');
    if (x.goals.length) s.push('goals');
    if (x.resolutions?.length) s.push('resolutions');
    s.push('persona');
    if (props.comment) s.push('comment');
    s.push('summary');
    return s;
});

const index = ref(0);
const current = computed(() => slides.value[index.value]);
const DURATION = 7000;
const elapsed = ref(0);
const paused = ref(false);
let last = 0;
let raf = 0;

// počítadlo pre veľké čísla — rozbehne sa pri každom slajde nanovo
const t = computed(() => Math.min(1, elapsed.value / 1300));
const eased = computed(() => 1 - Math.pow(1 - t.value, 3));
const up = (n: number) => n * eased.value;

function tick(now: number) {
    if (!last) last = now;
    if (!paused.value) {
        elapsed.value += now - last;
        // posledný slajd (súhrn) ostane, kým ho nezavrieš
        if (elapsed.value >= DURATION && index.value < slides.value.length - 1) next();
    }
    last = now;
    raf = requestAnimationFrame(tick);
}

function go(i: number) {
    index.value = Math.max(0, Math.min(slides.value.length - 1, i));
    elapsed.value = 0;
}
const next = () => go(index.value + 1);
const prev = () => go(index.value - 1);

let downAt = 0;
function onDown() {
    downAt = performance.now();
    paused.value = true;
}
function onUp(e: PointerEvent) {
    const held = performance.now() - downAt > 250;
    paused.value = false;
    if (held) return;
    const rect = (e.currentTarget as HTMLElement).getBoundingClientRect();
    if (e.clientX - rect.left < rect.width * 0.3) prev();
    else next();
}

function onKey(e: KeyboardEvent) {
    if (e.key === 'Escape') emit('close');
    else if (e.key === 'ArrowRight' || e.key === ' ') next();
    else if (e.key === 'ArrowLeft') prev();
}

onMounted(() => {
    raf = requestAnimationFrame(tick);
    window.addEventListener('keydown', onKey);
    document.body.style.overflow = 'hidden';
});
onBeforeUnmount(() => {
    cancelAnimationFrame(raf);
    window.removeEventListener('keydown', onKey);
    document.body.style.overflow = '';
});
watch(
    () => props.data,
    () => go(0),
);

const bg = computed(() => SLIDE_BACKGROUNDS[index.value % SLIDE_BACKGROUNDS.length]);

const prevLabel = computed(() => d.value.previous?.label ?? String(d.value.year - 1));

function pctText(p: number | null, invert = false): string | null {
    if (p === null || !isFinite(p)) return null;
    const better = invert ? p <= 0 : p >= 0;
    return (p >= 0 ? '▲ ' : '▼ ') + num(Math.abs(p), Math.abs(p) >= 10 ? 0 : 1) + ' %' + (better ? ' 👍' : '');
}

const expenseChange = computed(() => pctText(changePct(d.value.totals.expense, d.value.previous?.expense), true));
const incomeChange = computed(() => pctText(changePct(d.value.totals.income, d.value.previous?.income)));
const rateDiff = computed(() => (d.value.previous ? d.value.totals.savingsRate - d.value.previous.savingsRate : null));
const maxCat = computed(() => Math.max(1, ...d.value.categories.top.map((c) => c.amount)));
const maxMonth = computed(() => Math.max(1, ...d.value.months.list.map((m) => m.expense)));
const maxDay = computed(() => Math.max(1, ...(d.value.weekday?.list.map((w) => w.amount) ?? [1])));
const noSpendPct = computed(() => (d.value.days.tracked ? (d.value.days.noSpend / d.value.days.tracked) * 100 : 0));
</script>

<template>
    <div class="wr-root" role="dialog" aria-label="Wrapped">
        <div class="wr-frame" :style="{ background: bg }">
            <!-- priebeh -->
            <div class="wr-progress">
                <div v-for="(s, i) in slides" :key="s" class="wr-bar">
                    <div
                        class="wr-bar-fill"
                        :style="{ width: (i < index ? 100 : i === index ? Math.min(100, (elapsed / DURATION) * 100) : 0) + '%' }"
                    />
                </div>
            </div>
            <div class="wr-top">
                <span class="wr-brand">GROŠ WRAPPED {{ d.year }}</span>
                <div style="display: flex; gap: 6px">
                    <button class="wr-icon" :aria-label="paused ? 'Pokračovať' : 'Pauza'" @click.stop="paused = !paused">
                        <Play v-if="paused" :size="18" /><Pause v-else :size="18" />
                    </button>
                    <button class="wr-icon" aria-label="Zavrieť" @click.stop="emit('close')"><X :size="20" /></button>
                </div>
            </div>

            <div class="wr-stage" @pointerdown="onDown" @pointerup="onUp" @pointercancel="paused = false">
                <Transition name="wr-slide" mode="out-in">
                    <div :key="current" class="wr-slide">
                        <!-- ÚVOD -->
                        <template v-if="current === 'intro'">
                            <div class="rise kicker" style="--d: 0">Tvoj rok v Groši</div>
                            <div class="rise mega font-display" style="--d: 1">{{ d.year }}</div>
                            <div class="rise lead" style="--d: 2">
                                {{ num(d.totals.count) }} transakcií, {{ num(d.days.tracked) }} dní. Poďme sa pozrieť, čo z toho vyšlo.
                            </div>
                            <div v-if="d.partial" class="rise pill" style="--d: 3">Predbežné — rok ešte beží (do {{ formatDate(d.to) }})</div>
                        </template>

                        <!-- PRÍJMY / VÝDAVKY -->
                        <template v-else-if="current === 'money'">
                            <div class="rise kicker" style="--d: 0">Tento rok si minul</div>
                            <div class="rise big font-display" style="--d: 1">{{ eur(up(d.totals.expense)) }}</div>
                            <div v-if="expenseChange" class="rise pill" style="--d: 2">{{ expenseChange }} oproti {{ prevLabel }}</div>
                            <div class="rise lead" style="--d: 3">
                                To je v priemere <b>{{ eur(d.totals.perDay) }}</b> denne.
                            </div>
                            <div class="rise row-box" style="--d: 4">
                                <div>
                                    <div class="muted">Zarobil si</div>
                                    <div class="mid font-display">{{ eur(d.totals.income) }}</div>
                                    <div v-if="incomeChange" class="muted small">{{ incomeChange }}</div>
                                </div>
                                <div>
                                    <div class="muted">Ostalo ti</div>
                                    <div class="mid font-display">{{ d.totals.saved < 0 ? '−' : '' }}{{ eur(d.totals.saved) }}</div>
                                </div>
                            </div>
                        </template>

                        <!-- MIERA ÚSPOR -->
                        <template v-else-if="current === 'rate'">
                            <div class="rise kicker" style="--d: 0">Z každého zarobeného eura si odložil</div>
                            <div class="rise mega font-display" style="--d: 1">{{ num(up(d.totals.savingsRate)) }} %</div>
                            <div v-if="rateDiff !== null" class="rise pill" style="--d: 2">
                                {{ rateDiff >= 0 ? '▲' : '▼' }} {{ num(Math.abs(rateDiff)) }} p. b. oproti {{ prevLabel }}
                            </div>
                            <div class="rise lead" style="--d: 3">
                                <template v-if="d.totals.savingsRate >= 30">Toto je úroveň, o ktorej väčšina ľudí len hovorí.</template>
                                <template v-else-if="d.totals.savingsRate >= 10">Solídny základ — každé percento navyše sa časom násobí.</template>
                                <template v-else-if="d.totals.savingsRate >= 0">Vyšlo to akurát. Budúci rok skúsime viac?</template>
                                <template v-else>Míňal si viac, než prišlo. Stáva sa — dôležité je vedieť to.</template>
                            </div>
                        </template>

                        <!-- TOP KATEGÓRIE -->
                        <template v-else-if="current === 'categories'">
                            <div class="rise kicker" style="--d: 0">Najviac peňazí išlo na</div>
                            <div class="rise big font-display" style="--d: 1">{{ d.categories.top[0].name }}</div>
                            <div class="rise lead" style="--d: 2">
                                {{ eur(d.categories.top[0].amount) }} · {{ num(d.categories.top[0].sharePct, 0) }} % všetkých výdavkov
                            </div>
                            <div class="bars">
                                <div v-for="(c, i) in d.categories.top" :key="c.id" class="rise bar-row" :style="{ '--d': 3 + i * 0.6 }">
                                    <div class="bar-label">
                                        <span>{{ i + 1 }}. {{ c.name }}</span
                                        ><b>{{ eur(c.amount) }}</b>
                                    </div>
                                    <div class="bar-track">
                                        <div class="bar-fill" :style="{ width: (c.amount / maxCat) * 100 + '%', background: c.color }" />
                                    </div>
                                </div>
                            </div>
                        </template>

                        <!-- ZMENA KATEGÓRIÍ -->
                        <template v-else-if="current === 'change'">
                            <div class="rise kicker" style="--d: 0">Oproti {{ prevLabel }}</div>
                            <div v-if="d.categories.rise" class="rise card" style="--d: 1">
                                <div class="muted">Najviac narástlo</div>
                                <div class="mid font-display">{{ d.categories.rise.name }}</div>
                                <div class="lead">
                                    +{{ eur(d.categories.rise.diff ?? 0) }}
                                    <span v-if="d.categories.rise.changePct !== null"> ({{ pctText(d.categories.rise.changePct, true) }})</span>
                                </div>
                            </div>
                            <div v-if="d.categories.drop" class="rise card" style="--d: 2.5">
                                <div class="muted">Najviac si ušetril na</div>
                                <div class="mid font-display">{{ d.categories.drop.name }}</div>
                                <div class="lead">
                                    −{{ eur(d.categories.drop.diff ?? 0) }}
                                    <span v-if="d.categories.drop.changePct !== null"> ({{ pctText(d.categories.drop.changePct, true) }})</span>
                                </div>
                            </div>
                        </template>

                        <!-- MESIACE -->
                        <template v-else-if="current === 'months' && d.months.max">
                            <div class="rise kicker" style="--d: 0">Najdrahší mesiac</div>
                            <div class="rise big font-display" style="--d: 1">{{ d.months.max.name }}</div>
                            <div class="rise lead" style="--d: 2">
                                {{ eur(d.months.max.expense) }} — o {{ eur(d.months.max.expense - d.months.average) }} viac než priemerný mesiac.
                                <template v-if="d.months.min"
                                    ><br />Najlacnejší bol <b>{{ d.months.min.name }}</b> ({{ eur(d.months.min.expense) }}).</template
                                >
                            </div>
                            <div class="rise months" style="--d: 3">
                                <div v-for="m in d.months.list" :key="m.month" class="month">
                                    <div
                                        class="month-bar"
                                        :class="{ hot: m.month === d.months.max.month }"
                                        :style="{ height: Math.max(3, (m.expense / maxMonth) * 100) * eased + '%' }"
                                    />
                                    <span>{{ m.label.slice(0, 1) }}</span>
                                </div>
                            </div>
                        </template>

                        <!-- ZVYKY -->
                        <template v-else-if="current === 'habits'">
                            <template v-if="d.weekday">
                                <div class="rise kicker" style="--d: 0">Deň, keď sa peňaženka otvára najčastejšie</div>
                                <div class="rise big font-display" style="--d: 1; text-transform: capitalize">{{ d.weekday.top.name }}</div>
                                <div class="rise days" style="--d: 2">
                                    <div v-for="w in d.weekday.list" :key="w.day" class="day">
                                        <div
                                            class="month-bar"
                                            :class="{ hot: w.day === d.weekday.top.day }"
                                            :style="{ height: Math.max(3, (w.amount / maxDay) * 100) * eased + '%' }"
                                        />
                                        <span>{{ w.name.slice(0, 2) }}</span>
                                    </div>
                                </div>
                            </template>
                            <div v-if="d.biggestExpense" class="rise card" style="--d: 3">
                                <div class="muted">Najväčší jednorazový výdavok</div>
                                <div class="mid font-display">{{ eur(d.biggestExpense.amount) }}</div>
                                <div class="lead">
                                    {{ d.biggestExpense.note || d.biggestExpense.category || 'Bez popisu' }} · {{ formatDate(d.biggestExpense.date) }}
                                </div>
                            </div>
                        </template>

                        <!-- DNI BEZ MÍŇANIA -->
                        <template v-else-if="current === 'nospend'">
                            <div class="rise kicker" style="--d: 0">Dni, keď si neminul ani cent</div>
                            <div class="rise mega font-display" style="--d: 1">{{ num(up(d.days.noSpend)) }}</div>
                            <div class="rise lead" style="--d: 2">To je {{ num(noSpendPct) }} % z {{ num(d.days.tracked) }} dní.</div>
                            <div v-if="d.days.longestStreak > 1" class="rise card" style="--d: 3">
                                <div class="muted">Najdlhšia séria</div>
                                <div class="mid font-display">{{ d.days.longestStreak }} dní po sebe</div>
                                <div v-if="d.days.streakFrom && d.days.streakTo" class="lead">
                                    {{ formatDate(d.days.streakFrom) }} – {{ formatDate(d.days.streakTo) }}
                                </div>
                            </div>
                        </template>

                        <!-- UDALOSTI -->
                        <template v-else-if="current === 'events'">
                            <div class="rise kicker" style="--d: 0">Zážitky roka</div>
                            <div class="rise big font-display" style="--d: 1">{{ eur(d.totals.events) }}</div>
                            <div class="rise lead" style="--d: 2">išlo na udalosti a výlety</div>
                            <div class="bars">
                                <div v-for="(e, i) in d.events" :key="e.name" class="rise list-row" :style="{ '--d': 3 + i * 0.6 }">
                                    <span class="dot" :style="{ background: e.color }" />
                                    <span style="flex: 1">{{ e.name }}</span>
                                    <b>{{ eur(e.amount) }}</b>
                                </div>
                            </div>
                        </template>

                        <!-- PREDPLATNÉ -->
                        <template v-else-if="current === 'subscriptions' && d.subscriptions">
                            <div class="rise kicker" style="--d: 0">Predplatné ťa ročne stoja</div>
                            <div class="rise big font-display" style="--d: 1">{{ eur(up(d.subscriptions.yearly)) }}</div>
                            <div class="rise lead" style="--d: 2">
                                {{ d.subscriptions.count }}
                                {{ d.subscriptions.count === 1 ? 'predplatné' : d.subscriptions.count < 5 ? 'predplatné' : 'predplatných' }} ·
                                {{ eur(d.subscriptions.yearly / 12) }} mesačne
                            </div>
                            <div class="bars">
                                <div v-for="(s, i) in d.subscriptions.top" :key="s.name" class="rise list-row" :style="{ '--d': 3 + i * 0.6 }">
                                    <span class="dot" :style="{ background: s.color }" />
                                    <span style="flex: 1">{{ s.name }}</span>
                                    <b>{{ eur(s.yearly) }}/rok</b>
                                </div>
                            </div>
                        </template>

                        <!-- BLOČKY -->
                        <template v-else-if="current === 'receipts' && d.receipts">
                            <div class="rise kicker" style="--d: 0">Z bločkov</div>
                            <div class="rise big font-display" style="--d: 1">{{ num(d.receipts.receipts) }} dokladov</div>
                            <div v-if="d.receipts.frequentItem" class="rise card" style="--d: 2">
                                <div class="muted">Najčastejšie v košíku</div>
                                <div class="mid font-display">{{ d.receipts.frequentItem.name }}</div>
                                <div class="lead">{{ d.receipts.frequentItem.purchases }}× · spolu {{ eur(d.receipts.frequentItem.spent) }}</div>
                            </div>
                            <div v-if="d.receipts.topMerchant" class="rise card" style="--d: 3">
                                <div class="muted">Obchod roka</div>
                                <div class="mid font-display">{{ d.receipts.topMerchant.merchant }}</div>
                                <div class="lead">{{ eur(d.receipts.topMerchant.spent) }} · {{ d.receipts.topMerchant.receipts }} nákupov</div>
                            </div>
                            <div v-if="d.receipts.discounts > 0" class="rise pill" style="--d: 4">
                                Na zľavách si ušetril {{ eur(d.receipts.discounts) }}
                            </div>
                        </template>

                        <!-- INVESTÍCIE -->
                        <template v-else-if="current === 'investments' && d.investments">
                            <div class="rise kicker" style="--d: 0">Do investícií si vložil</div>
                            <div class="rise big font-display" style="--d: 1">{{ eur(up(d.investments.bought)) }}</div>
                            <div v-if="d.investments.investedPct !== null" class="rise lead" style="--d: 2">
                                to je {{ num(d.investments.investedPct, 1) }} % príjmu
                            </div>
                            <div v-if="d.investments.gain !== null" class="rise card" style="--d: 3">
                                <div class="muted">Trh ti k tomu {{ d.investments.gain >= 0 ? 'pridal' : 'zobral' }}</div>
                                <div class="mid font-display">
                                    {{ d.investments.gain >= 0 ? '+' : '−' }}{{ eur(d.investments.gain) }}
                                    <span v-if="d.investments.gainPct !== null" style="font-size: 0.6em"
                                        >({{ num(d.investments.gainPct, 1) }} %)</span
                                    >
                                </div>
                                <div v-if="d.investments.endValue !== null" class="lead">Portfólio má teraz {{ eur(d.investments.endValue) }}</div>
                            </div>
                            <div v-if="d.investments.best && d.investments.best.gain > 0" class="rise pill" style="--d: 4">
                                Hviezda roka: {{ d.investments.best.ticker }} +{{ eur(d.investments.best.gain) }}
                            </div>
                        </template>

                        <!-- IMANIE -->
                        <template v-else-if="current === 'networth' && d.netWorth">
                            <div class="rise kicker" style="--d: 0">Čisté imanie</div>
                            <template v-if="d.netWorth.change !== null">
                                <div class="rise big font-display" style="--d: 1">
                                    {{ d.netWorth.change >= 0 ? '+' : '−' }}{{ eur(up(d.netWorth.change)) }}
                                </div>
                                <div class="rise lead" style="--d: 2">
                                    z {{ eurS(d.netWorth.start ?? 0) }} na <b>{{ eurS(d.netWorth.end) }}</b>
                                </div>
                            </template>
                            <template v-else>
                                <div class="rise big font-display" style="--d: 1">{{ eurS(up(d.netWorth.end)) }}</div>
                                <div class="rise lead" style="--d: 2">na konci roka</div>
                            </template>
                            <div v-if="d.netWorth.debtRepaid > 0" class="rise card" style="--d: 3">
                                <div class="muted">Splatený dlh</div>
                                <div class="mid font-display">{{ eur(d.netWorth.debtRepaid) }}</div>
                                <div v-if="d.netWorth.debtEnd > 0" class="lead">ostáva {{ eur(d.netWorth.debtEnd) }}</div>
                                <div v-if="d.netWorth.newDebt > 0" class="lead">nový úver tento rok {{ eur(d.netWorth.newDebt) }}</div>
                                <div v-else class="lead">a si bez dlhov 🎉</div>
                            </div>
                        </template>

                        <!-- CIELE -->
                        <template v-else-if="current === 'goals'">
                            <div class="rise kicker" style="--d: 0">Splnené ciele</div>
                            <div class="rise mega font-display" style="--d: 1">{{ d.goals.length }}</div>
                            <div class="bars">
                                <div v-for="(g, i) in d.goals" :key="g" class="rise list-row" :style="{ '--d': 2 + i * 0.6 }">✅ {{ g }}</div>
                            </div>
                        </template>

                        <!-- ROČNÉ CIELE -->
                        <template v-else-if="current === 'resolutions' && d.resolutions">
                            <div class="rise kicker" style="--d: 0">Tvoje ciele na rok {{ d.year }}</div>
                            <div class="rise mega font-display" style="--d: 1">
                                {{ d.resolutions.filter((r) => r.status === 'done').length }}/{{ d.resolutions.length }}
                            </div>
                            <div class="bars">
                                <div v-for="(r, i) in d.resolutions" :key="r.id" class="rise list-row" :style="{ '--d': 2 + i * 0.6 }">
                                    {{ r.status === 'done' ? '✅' : r.status === 'on_track' ? '🟢' : r.status === 'behind' ? '🟠' : '❌' }}
                                    {{ r.label }}
                                </div>
                            </div>
                        </template>

                        <!-- OSOBNOSŤ -->
                        <template v-else-if="current === 'persona'">
                            <div class="rise kicker" style="--d: 0">Tvoja finančná osobnosť roka</div>
                            <div class="rise emoji" style="--d: 1.5">{{ d.persona.emoji }}</div>
                            <div class="rise big font-display" style="--d: 2.5">{{ d.persona.title }}</div>
                            <div class="rise lead" style="--d: 3.5">{{ d.persona.reason }}</div>
                        </template>

                        <!-- KOMENTÁR -->
                        <template v-else-if="current === 'comment'">
                            <div class="rise kicker" style="--d: 0">Claude o tvojom roku</div>
                            <div class="rise quote" style="--d: 1">{{ comment }}</div>
                        </template>

                        <!-- SÚHRN -->
                        <template v-else-if="current === 'summary'">
                            <div class="rise kicker" style="--d: 0">Tvoj {{ d.year }} v skratke</div>
                            <div class="rise sum-grid" style="--d: 1">
                                <div>
                                    <span class="muted">Zarobil</span><b>{{ eur(d.totals.income) }}</b>
                                </div>
                                <div>
                                    <span class="muted">Minul</span><b>{{ eur(d.totals.expense) }}</b>
                                </div>
                                <div>
                                    <span class="muted">Odložil</span><b>{{ num(d.totals.savingsRate) }} %</b>
                                </div>
                                <div>
                                    <span class="muted">Bez míňania</span><b>{{ num(d.days.noSpend) }} dní</b>
                                </div>
                                <div v-if="d.categories.top[0]">
                                    <span class="muted">Top kategória</span><b>{{ d.categories.top[0].name }}</b>
                                </div>
                                <div>
                                    <span class="muted">Osobnosť</span><b>{{ d.persona.emoji }} {{ d.persona.title }}</b>
                                </div>
                            </div>
                            <div class="rise actions" style="--d: 2" @pointerdown.stop @pointerup.stop>
                                <button class="btn-light" :disabled="busy" @click="download(d)">
                                    <Download :size="18" /> {{ busy ? 'Pripravujem…' : 'Uložiť obrázok' }}
                                </button>
                                <button class="btn-ghost" @click="go(0)">Znova</button>
                                <button class="btn-ghost" @click="emit('close')">Hotovo</button>
                            </div>
                        </template>
                    </div>
                </Transition>
            </div>
        </div>
    </div>
</template>

<style scoped>
.wr-root {
    position: fixed;
    inset: 0;
    z-index: 100;
    background: rgba(8, 6, 20, 0.92);
    display: flex;
    align-items: center;
    justify-content: center;
}
.wr-frame {
    position: relative;
    width: min(100vw, calc(100dvh * 9 / 16));
    height: 100dvh;
    max-height: 100dvh;
    color: #fff;
    overflow: hidden;
    transition: background 0.6s ease;
    display: flex;
    flex-direction: column;
}
@media (min-width: 700px) {
    .wr-frame {
        height: min(92dvh, 860px);
        width: calc(min(92dvh, 860px) * 9 / 16);
        border-radius: 28px;
        box-shadow: 0 30px 80px rgba(0, 0, 0, 0.5);
    }
}
.wr-progress {
    display: flex;
    gap: 4px;
    padding: 14px 14px 0;
}
.wr-bar {
    flex: 1;
    height: 3px;
    border-radius: 3px;
    background: rgba(255, 255, 255, 0.3);
    overflow: hidden;
}
.wr-bar-fill {
    height: 100%;
    background: #fff;
}
.wr-top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 10px 14px 0;
}
.wr-brand {
    font-size: 12px;
    font-weight: 800;
    letter-spacing: 1.5px;
    opacity: 0.85;
}
.wr-icon {
    width: 34px;
    height: 34px;
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
    background: rgba(255, 255, 255, 0.15);
    color: #fff;
}
.wr-stage {
    flex: 1;
    position: relative;
    cursor: pointer;
    user-select: none;
    -webkit-user-select: none;
    touch-action: manipulation;
}
.wr-slide {
    position: absolute;
    inset: 0;
    padding: 28px 28px 40px;
    display: flex;
    flex-direction: column;
    justify-content: center;
    gap: 14px;
}
.kicker {
    font-size: 17px;
    font-weight: 700;
    opacity: 0.9;
}
.mega {
    font-size: clamp(72px, 22vw, 120px);
    font-weight: 800;
    line-height: 0.95;
    letter-spacing: -3px;
}
.big {
    font-size: clamp(38px, 11vw, 56px);
    font-weight: 800;
    line-height: 1.02;
    letter-spacing: -1.5px;
    word-break: break-word;
}
.mid {
    font-size: 28px;
    font-weight: 800;
    letter-spacing: -0.6px;
    line-height: 1.1;
}
.lead {
    font-size: 16px;
    line-height: 1.45;
    opacity: 0.92;
}
.muted {
    font-size: 13px;
    font-weight: 600;
    opacity: 0.75;
}
.small {
    font-size: 12px;
}
.pill {
    align-self: flex-start;
    font-size: 13px;
    font-weight: 700;
    padding: 7px 12px;
    border-radius: 999px;
    background: rgba(255, 255, 255, 0.18);
}
.card {
    padding: 16px 18px;
    border-radius: 20px;
    background: rgba(255, 255, 255, 0.13);
    backdrop-filter: blur(6px);
    display: flex;
    flex-direction: column;
    gap: 4px;
}
.row-box {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 12px;
    padding: 16px 18px;
    border-radius: 20px;
    background: rgba(255, 255, 255, 0.13);
}
.bars {
    display: flex;
    flex-direction: column;
    gap: 10px;
    margin-top: 6px;
}
.bar-label {
    display: flex;
    justify-content: space-between;
    gap: 10px;
    font-size: 14px;
    margin-bottom: 4px;
}
.bar-track {
    height: 10px;
    border-radius: 10px;
    background: rgba(255, 255, 255, 0.15);
    overflow: hidden;
}
.bar-fill {
    height: 100%;
    border-radius: 10px;
    box-shadow: 0 0 0 1px rgba(255, 255, 255, 0.4) inset;
    animation: grow 1.1s cubic-bezier(0.2, 0.8, 0.2, 1) both;
    animation-delay: calc(var(--d, 0) * 0.18s);
    transform-origin: left;
}
.list-row {
    display: flex;
    align-items: center;
    gap: 10px;
    font-size: 15px;
    padding: 10px 14px;
    border-radius: 14px;
    background: rgba(255, 255, 255, 0.12);
}
.dot {
    width: 10px;
    height: 10px;
    border-radius: 50%;
    box-shadow: 0 0 0 2px rgba(255, 255, 255, 0.6);
}
.months,
.days {
    display: flex;
    align-items: flex-end;
    gap: 6px;
    height: 150px;
    margin-top: 8px;
}
.month,
.day {
    flex: 1;
    height: 100%;
    display: flex;
    flex-direction: column;
    justify-content: flex-end;
    align-items: center;
    gap: 6px;
    font-size: 11px;
    font-weight: 700;
    opacity: 0.95;
}
.month-bar {
    width: 100%;
    border-radius: 6px;
    background: rgba(255, 255, 255, 0.35);
}
.month-bar.hot {
    background: #fff;
}
.emoji {
    font-size: 96px;
    line-height: 1;
}
.quote {
    font-size: 19px;
    line-height: 1.5;
    font-weight: 500;
    padding: 20px;
    border-radius: 22px;
    background: rgba(255, 255, 255, 0.13);
}
.sum-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 10px;
}
.sum-grid > div {
    display: flex;
    flex-direction: column;
    gap: 4px;
    padding: 14px;
    border-radius: 16px;
    background: rgba(255, 255, 255, 0.13);
    font-size: 17px;
    min-width: 0;
}
.sum-grid b {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.actions {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-top: 6px;
}
.btn-light,
.btn-ghost {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 11px 16px;
    border-radius: 999px;
    font-weight: 700;
    font-size: 14px;
}
.btn-light {
    background: #fff;
    color: #1b1446;
}
.btn-ghost {
    background: rgba(255, 255, 255, 0.16);
    color: #fff;
}
.rise {
    animation: rise 0.7s cubic-bezier(0.2, 0.8, 0.2, 1) both;
    animation-delay: calc(var(--d, 0) * 0.18s);
}
@keyframes rise {
    from {
        opacity: 0;
        transform: translateY(22px) scale(0.98);
    }
    to {
        opacity: 1;
        transform: none;
    }
}
@keyframes grow {
    from {
        transform: scaleX(0);
    }
    to {
        transform: scaleX(1);
    }
}
.wr-slide-enter-active,
.wr-slide-leave-active {
    transition:
        opacity 0.25s ease,
        transform 0.25s ease;
}
.wr-slide-enter-from {
    opacity: 0;
    transform: translateX(24px);
}
.wr-slide-leave-to {
    opacity: 0;
    transform: translateX(-24px);
}
@media (prefers-reduced-motion: reduce) {
    .rise,
    .bar-fill {
        animation: none;
    }
}
</style>
