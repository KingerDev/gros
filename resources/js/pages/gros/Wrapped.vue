<script setup lang="ts">
import Card from '@/components/gros/Card.vue';
import DeltaBadge from '@/components/gros/DeltaBadge.vue';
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

const { eur, eurS, num, formatDate, primary, primarySoft, grad } = useGros();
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
    router.post('/wrapped/' + props.year + '/finalize', {}, { preserveScroll: true, onFinish: () => ((working.value = null), (confirmFinalize.value = false)) });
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
const maxCat = computed(() => Math.max(1, ...(d.value?.categories.top.map((c) => c.amount) ?? [1])));
const maxMonth = computed(() => Math.max(1, ...(d.value?.months.list.map((m) => Math.max(m.expense, m.income)) ?? [1])));
const maxHistory = computed(() => Math.max(1, ...props.history.map((h) => Math.max(h.income, h.expense))));
</script>

<template>
    <Head :title="year ? 'Wrapped ' + year : 'Wrapped'" />
    <GrosLayout :title="year ? 'Wrapped ' + year : 'Wrapped'" subtitle="Tvoj rok v číslach — uložený, aby sa dal porovnať aj o rok">
        <template #action>
            <button
                v-if="d"
                style="display: inline-flex; align-items: center; gap: 8px; padding: 10px 16px; border-radius: 14px; color: #fff; font-weight: 700; font-size: 14px"
                :style="{ background: grad }"
                @click="showStories = true"
            >
                <Play :size="16" /> Prehrať príbeh
            </button>
        </template>

        <Card v-if="!d">
            <div style="padding: 30px 10px; text-align: center; color: #6b6d7b">
                Zatiaľ nie je z čoho skladať. Wrapped sa ukáže, keď budeš mať transakcie aspoň za jeden rok (aktuálny rok od decembra).
            </div>
        </Card>

        <div v-else style="display: flex; flex-direction: column; gap: 18px">
            <!-- roky + stav -->
            <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 10px; justify-content: space-between">
                <div style="display: flex; gap: 6px; flex-wrap: wrap">
                    <button
                        v-for="y in years"
                        :key="y"
                        style="padding: 8px 14px; border-radius: 12px; font-weight: 700; font-size: 14px"
                        :style="y === year ? { background: primary, color: '#fff' } : { background: '#fff', color: '#3a3c4a' }"
                        @click="selectYear(y)"
                    >
                        {{ y }}
                    </button>
                </div>
                <div style="display: flex; flex-wrap: wrap; gap: 8px; align-items: center">
                    <span
                        style="display: inline-flex; align-items: center; gap: 6px; font-size: 12px; font-weight: 700; padding: 6px 10px; border-radius: 999px"
                        :style="wrapped!.final ? { background: '#e6f7ec', color: '#2ba35a' } : { background: '#fff4e0', color: '#b46b00' }"
                    >
                        <Lock v-if="wrapped!.final" :size="13" />
                        {{ wrapped!.final ? 'Uzavreté ' + formatDate(wrapped!.finalizedAt!.slice(0, 10)) : d.partial ? 'Predbežné — rok ešte beží' : 'Neuzavreté — čísla sa ešte prepočítavajú' }}
                    </span>
                    <button class="wr-btn" :disabled="imageBusy" @click="download(d)"><Download :size="15" /> Obrázok</button>
                    <template v-if="wrapped!.final">
                        <button class="wr-btn" :disabled="working !== null" @click="reopen"><LockOpen :size="15" /> Znova otvoriť</button>
                    </template>
                    <template v-else-if="wrapped!.canFinalize">
                        <button v-if="!confirmFinalize" class="wr-btn" @click="confirmFinalize = true"><Lock :size="15" /> Uzavrieť rok</button>
                        <template v-else>
                            <span style="font-size: 13px; color: #6b6d7b">Už nič nepridáš za {{ year }}?</span>
                            <button class="wr-btn" :style="{ background: primary, color: '#fff' }" :disabled="working !== null" @click="finalize">
                                {{ working === 'finalize' ? 'Uzatváram…' : 'Áno, uzavrieť' }}
                            </button>
                            <button class="wr-btn" @click="confirmFinalize = false">Nie</button>
                        </template>
                    </template>
                </div>
            </div>
            <div v-if="!wrapped!.final && wrapped!.canFinalize" style="font-size: 13px; color: #6b6d7b; margin-top: -8px">
                Keď rok uzavrieš, čísla sa zmrazia (neskoršie úpravy ich nezmenia) a Claude k nemu napíše podrobnú analýzu s cieľmi na ďalší rok.
            </div>

            <!-- osobnosť + komentár -->
            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 18px">
                <div style="border-radius: 20px; padding: 24px; color: #fff; background: linear-gradient(160deg, #1b1446 0%, #5b2bd6 55%, #f0568c 100%)">
                    <div style="font-size: 13px; font-weight: 700; opacity: 0.8">Osobnosť roka</div>
                    <div style="display: flex; align-items: center; gap: 14px; margin-top: 10px">
                        <span style="font-size: 52px; line-height: 1">{{ d.persona.emoji }}</span>
                        <div>
                            <div class="font-display" style="font-size: 28px; font-weight: 800; letter-spacing: -0.6px">{{ d.persona.title }}</div>
                            <div style="font-size: 14px; opacity: 0.9">{{ d.persona.reason }}</div>
                        </div>
                    </div>
                </div>
                <Card title="Analýza od Clauda">
                    <template #right>
                        <button class="wr-btn" :disabled="working !== null || analyzing" @click="analyze">
                            <RefreshCw v-if="analyzing || wrapped!.analysis" :size="14" :class="{ spin: analyzing || working === 'analysis' }" />
                            <Sparkles v-else :size="14" />
                            {{ analyzing ? 'Analyzujem…' : wrapped!.analysis ? 'Prepracovať' : 'Spraviť analýzu' }}
                        </button>
                    </template>
                    <template v-if="analyzing">
                        <p style="margin-top: 12px; font-size: 14px; color: #6b6d7b; line-height: 1.5">
                            Claude prechádza celý rok — kategórie, mesiace, investície, minulé roky. Trvá to zvyčajne 1–3 minúty, stránka sa obnoví sama.
                        </p>
                    </template>
                    <template v-else-if="wrapped!.analysis">
                        <div class="font-display" style="margin-top: 12px; font-size: 18px; font-weight: 800; line-height: 1.3">{{ wrapped!.analysis.headline }}</div>
                        <p style="margin-top: 8px; font-size: 14px; line-height: 1.55; color: #3a3c4a">{{ paragraphs(wrapped!.analysis.summary)[0] }}</p>
                        <a href="#analyza" style="display: inline-block; margin-top: 8px; font-size: 13px; font-weight: 700" :style="{ color: primary }">Celá analýza a ciele ↓</a>
                    </template>
                    <p v-else-if="wrapped!.comment" style="margin-top: 12px; font-size: 15px; line-height: 1.55; color: #3a3c4a">{{ wrapped!.comment }}</p>
                    <p v-else style="margin-top: 12px; font-size: 14px; color: #9a9cab">
                        Podrobná analýza s odporúčaniami a cieľmi na ďalší rok sa spraví sama pri uzavretí roka. Môžeš si ju vypýtať aj teraz.
                    </p>
                    <p v-if="analysisError && !analyzing" style="margin-top: 8px; font-size: 13px; color: #e8544e">{{ analysisError }}</p>
                </Card>
            </div>

            <!-- hlavné čísla -->
            <div class="wr-stats">
                <Card>
                    <div class="wr-label">Príjmy</div>
                    <div class="wr-value font-display">{{ eur(d.totals.income) }}</div>
                    <DeltaBadge :pct="changePct(d.totals.income, prev?.income)" :label="prev ? 'vs ' + prev.label : undefined" />
                </Card>
                <Card>
                    <div class="wr-label">Výdavky</div>
                    <div class="wr-value font-display">{{ eur(d.totals.expense) }}</div>
                    <DeltaBadge :pct="changePct(d.totals.expense, prev?.expense)" invert :label="prev ? 'vs ' + prev.label : undefined" />
                </Card>
                <Card>
                    <div class="wr-label">Ušetrené</div>
                    <div class="wr-value font-display">{{ eurS(d.totals.saved) }}</div>
                    <DeltaBadge :pct="prev ? d.totals.saved - prev.saved : null" eur :label="prev ? 'vs ' + prev.label : undefined" />
                </Card>
                <Card>
                    <div class="wr-label">Miera úspor</div>
                    <div class="wr-value font-display">{{ num(d.totals.savingsRate) }} %</div>
                    <div v-if="prev" style="font-size: 12px; color: #9a9cab; font-weight: 600; margin-top: 8px">
                        {{ prev.label }}: {{ num(prev.savingsRate) }} %
                    </div>
                </Card>
                <Card>
                    <div class="wr-label">Denne v priemere</div>
                    <div class="wr-value font-display">{{ eur(d.totals.perDay) }}</div>
                    <div style="font-size: 12px; color: #9a9cab; font-weight: 600; margin-top: 8px">{{ num(d.totals.count) }} transakcií</div>
                </Card>
                <Card>
                    <div class="wr-label">Dni bez míňania</div>
                    <div class="wr-value font-display">{{ num(d.days.noSpend) }}</div>
                    <div style="font-size: 12px; color: #9a9cab; font-weight: 600; margin-top: 8px">
                        z {{ num(d.days.tracked) }} · séria {{ d.days.longestStreak }} dní
                    </div>
                </Card>
            </div>

            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap: 18px">
                <!-- kategórie -->
                <Card title="Kam išli peniaze">
                    <div style="display: flex; flex-direction: column; gap: 12px; margin-top: 14px">
                        <div v-for="(c, i) in d.categories.top" :key="c.id">
                            <div style="display: flex; justify-content: space-between; gap: 8px; font-size: 14px; margin-bottom: 5px">
                                <span style="font-weight: 600">{{ i + 1 }}. {{ c.name }}</span>
                                <span>
                                    <b>{{ eur(c.amount) }}</b>
                                    <span v-if="c.changePct !== null" style="font-size: 12px; font-weight: 700; margin-left: 6px" :style="{ color: c.changePct <= 0 ? '#2ba35a' : '#e8544e' }">
                                        {{ c.changePct >= 0 ? '▲' : '▼' }} {{ num(Math.abs(c.changePct), 0) }} %
                                    </span>
                                </span>
                            </div>
                            <div style="height: 8px; border-radius: 8px; background: #f1f0ec; overflow: hidden">
                                <div style="height: 100%; border-radius: 8px" :style="{ width: (c.amount / maxCat) * 100 + '%', background: c.color }" />
                            </div>
                        </div>
                    </div>
                    <div v-if="d.categories.rise || d.categories.drop" style="display: flex; gap: 10px; flex-wrap: wrap; margin-top: 16px; font-size: 13px">
                        <span v-if="d.categories.rise" class="wr-chip" style="background: #fdeaea; color: #c0392b">
                            Najviac narástlo: <b>{{ d.categories.rise.name }}</b> +{{ eur(d.categories.rise.diff ?? 0) }}
                        </span>
                        <span v-if="d.categories.drop" class="wr-chip" style="background: #e6f7ec; color: #1e8449">
                            Najviac kleslo: <b>{{ d.categories.drop.name }}</b> −{{ eur(d.categories.drop.diff ?? 0) }}
                        </span>
                    </div>
                </Card>

                <!-- mesiace -->
                <Card title="Po mesiacoch">
                    <div style="display: flex; align-items: flex-end; gap: 6px; height: 170px; margin-top: 16px">
                        <div
                            v-for="m in d.months.list"
                            :key="m.month"
                            style="flex: 1; height: 100%; display: flex; flex-direction: column; justify-content: flex-end; align-items: center; gap: 6px"
                            :title="m.name + ': príjmy ' + eur(m.income) + ', výdavky ' + eur(m.expense)"
                        >
                            <div style="display: flex; align-items: flex-end; gap: 2px; width: 100%; height: 100%">
                                <div style="flex: 1; border-radius: 4px 4px 0 0; background: #2ba35a; opacity: 0.35" :style="{ height: (m.income / maxMonth) * 100 + '%' }" />
                                <div
                                    style="flex: 1; border-radius: 4px 4px 0 0"
                                    :style="{ height: (m.expense / maxMonth) * 100 + '%', background: d.months.max?.month === m.month ? '#e8544e' : primary }"
                                />
                            </div>
                            <span style="font-size: 11px; color: #9a9cab; font-weight: 600">{{ m.label }}</span>
                        </div>
                    </div>
                    <div style="font-size: 13px; color: #6b6d7b; margin-top: 12px; line-height: 1.5">
                        <template v-if="d.months.max">Najdrahší: <b>{{ d.months.max.name }}</b> ({{ eur(d.months.max.expense) }}).</template>
                        <template v-if="d.months.min"> Najlacnejší: <b>{{ d.months.min.name }}</b> ({{ eur(d.months.min.expense) }}).</template>
                        Priemer {{ eur(d.months.average) }}.
                    </div>
                </Card>

                <!-- zvyky -->
                <Card title="Zvyky">
                    <div style="display: flex; flex-direction: column; gap: 12px; margin-top: 14px; font-size: 14px">
                        <div v-if="d.weekday" class="wr-line">
                            <span>Najdrahší deň v týždni</span><b style="text-transform: capitalize">{{ d.weekday.top.name }} ({{ eur(d.weekday.top.amount) }})</b>
                        </div>
                        <div v-if="d.biggestExpense" class="wr-line">
                            <span>Najväčší výdavok</span>
                            <b>{{ eur(d.biggestExpense.amount) }} · {{ d.biggestExpense.note || d.biggestExpense.category || 'bez popisu' }}</b>
                        </div>
                        <div v-if="d.days.streakFrom && d.days.streakTo" class="wr-line">
                            <span>Najdlhšie bez míňania</span>
                            <b>{{ d.days.longestStreak }} dní ({{ formatDate(d.days.streakFrom) }} – {{ formatDate(d.days.streakTo) }})</b>
                        </div>
                        <div v-if="d.subscriptions" class="wr-line">
                            <span>Predplatné ({{ d.subscriptions.count }})</span><b>{{ eur(d.subscriptions.yearly) }} ročne</b>
                        </div>
                        <div v-if="d.totals.events > 0" class="wr-line"><span>Udalosti a výlety</span><b>{{ eur(d.totals.events) }}</b></div>
                        <div v-for="e in d.events" :key="e.name" class="wr-line" style="padding-left: 14px; color: #6b6d7b">
                            <span>· {{ e.name }}</span><span>{{ eur(e.amount) }}</span>
                        </div>
                    </div>
                </Card>

                <!-- majetok -->
                <Card v-if="d.investments || d.netWorth || d.goals.length" title="Majetok">
                    <div style="display: flex; flex-direction: column; gap: 12px; margin-top: 14px; font-size: 14px">
                        <template v-if="d.netWorth">
                            <div class="wr-line">
                                <span>Čisté imanie na konci</span><b>{{ eurS(d.netWorth.end) }}</b>
                            </div>
                            <div v-if="d.netWorth.change !== null" class="wr-line">
                                <span>Zmena za rok</span>
                                <b :style="{ color: d.netWorth.change >= 0 ? '#2ba35a' : '#e8544e' }">{{ d.netWorth.change >= 0 ? '+' : '−' }}{{ eur(d.netWorth.change) }}</b>
                            </div>
                            <div v-if="d.netWorth.newDebt > 0" class="wr-line"><span>Nový úver</span><b>{{ eur(d.netWorth.newDebt) }}</b></div>
                            <div v-if="d.netWorth.debtRepaid > 0" class="wr-line"><span>Splatený dlh</span><b>{{ eur(d.netWorth.debtRepaid) }}</b></div>
                        </template>
                        <template v-if="d.investments">
                            <div class="wr-line">
                                <span>Investované</span>
                                <b>{{ eur(d.investments.bought) }}<template v-if="d.investments.investedPct !== null"> ({{ num(d.investments.investedPct, 1) }} % príjmu)</template></b>
                            </div>
                            <div v-if="d.investments.sold > 0" class="wr-line"><span>Predané</span><b>{{ eur(d.investments.sold) }}</b></div>
                            <div v-if="d.investments.gain !== null" class="wr-line">
                                <span>Zhodnotenie trhom</span>
                                <b :style="{ color: d.investments.gain >= 0 ? '#2ba35a' : '#e8544e' }">
                                    {{ d.investments.gain >= 0 ? '+' : '−' }}{{ eur(d.investments.gain) }}
                                    <template v-if="d.investments.gainPct !== null"> ({{ num(d.investments.gainPct, 1) }} %)</template>
                                </b>
                            </div>
                            <div v-if="d.investments.best" class="wr-line">
                                <span>Najlepšia pozícia</span><b>{{ d.investments.best.ticker }} {{ eurS(d.investments.best.gain) }}</b>
                            </div>
                        </template>
                        <div v-if="d.goals.length" class="wr-line"><span>Splnené ciele</span><b>{{ d.goals.join(', ') }}</b></div>
                    </div>
                </Card>

                <!-- bločky -->
                <Card v-if="d.receipts" title="Z bločkov">
                    <div style="display: flex; flex-direction: column; gap: 12px; margin-top: 14px; font-size: 14px">
                        <div class="wr-line"><span>Dokladov</span><b>{{ num(d.receipts.receipts) }} · {{ eur(d.receipts.spent) }}</b></div>
                        <div v-if="d.receipts.frequentItem" class="wr-line">
                            <span>Najčastejšie</span><b>{{ d.receipts.frequentItem.name }} ({{ d.receipts.frequentItem.purchases }}×)</b>
                        </div>
                        <div v-if="d.receipts.topItem" class="wr-line">
                            <span>Najviac peňazí</span><b>{{ d.receipts.topItem.name }} ({{ eur(d.receipts.topItem.spent) }})</b>
                        </div>
                        <div v-if="d.receipts.topMerchant" class="wr-line">
                            <span>Obchod roka</span><b>{{ d.receipts.topMerchant.merchant }} ({{ eur(d.receipts.topMerchant.spent) }})</b>
                        </div>
                        <div v-if="d.receipts.discounts > 0" class="wr-line"><span>Ušetrené na zľavách</span><b>{{ eur(d.receipts.discounts) }}</b></div>
                    </div>
                </Card>
            </div>

            <!-- ciele na tento rok (keď ešte nie je analýza, ktorá ich ukáže) -->
            <Card v-if="d.resolutions?.length && !wrapped!.analysis" :title="'Ciele na rok ' + year">
                <div style="margin-top: 14px"><ResolutionList :items="d.resolutions" /></div>
            </Card>

            <div v-if="wrapped!.analysis" id="analyza" style="scroll-margin-top: 20px">
                <WrappedAnalysis :year="year!" :data="d" :history="history" :analysis="wrapped!.analysis" :next-resolutions="nextResolutions" />
            </div>

            <!-- porovnanie rokov -->
            <Card v-if="history.length > 1" title="Rok po roku">
                <div style="overflow-x: auto; margin-top: 14px">
                    <table style="width: 100%; border-collapse: collapse; font-size: 14px; min-width: 560px">
                        <thead>
                            <tr style="color: #9a9cab; font-size: 12px; text-align: right">
                                <th style="text-align: left; padding: 6px 8px">Rok</th>
                                <th style="padding: 6px 8px">Príjmy</th>
                                <th style="padding: 6px 8px">Výdavky</th>
                                <th style="padding: 6px 8px">Ušetrené</th>
                                <th style="padding: 6px 8px">Miera</th>
                                <th style="padding: 6px 8px">Investované</th>
                                <th style="text-align: left; padding: 6px 8px">Osobnosť</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="h in [...history].reverse()"
                                :key="h.year"
                                style="border-top: 1px solid #f1f0ec; text-align: right; cursor: pointer"
                                :style="h.year === year ? { background: primarySoft } : {}"
                                @click="selectYear(h.year)"
                            >
                                <td style="text-align: left; padding: 10px 8px; font-weight: 700">
                                    {{ h.year }} <Lock v-if="h.final" :size="12" style="display: inline; color: #2ba35a" />
                                </td>
                                <td style="padding: 10px 8px">{{ eur(h.income) }}</td>
                                <td style="padding: 10px 8px">{{ eur(h.expense) }}</td>
                                <td style="padding: 10px 8px">{{ eurS(h.saved) }}</td>
                                <td style="padding: 10px 8px">{{ num(h.savingsRate) }} %</td>
                                <td style="padding: 10px 8px">{{ eur(h.invested) }}</td>
                                <td style="text-align: left; padding: 10px 8px; color: #6b6d7b">{{ h.persona ?? '—' }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div style="display: flex; align-items: flex-end; gap: 14px; height: 140px; margin-top: 18px">
                    <div v-for="h in history" :key="h.year" style="flex: 1; display: flex; flex-direction: column; align-items: center; gap: 6px; height: 100%">
                        <div style="display: flex; align-items: flex-end; gap: 4px; width: 100%; max-width: 90px; flex: 1">
                            <div style="flex: 1; border-radius: 6px 6px 0 0; background: #2ba35a" :style="{ height: (h.income / maxHistory) * 100 + '%' }" :title="'Príjmy ' + eur(h.income)" />
                            <div style="flex: 1; border-radius: 6px 6px 0 0" :style="{ height: (h.expense / maxHistory) * 100 + '%', background: primary }" :title="'Výdavky ' + eur(h.expense)" />
                        </div>
                        <span style="font-size: 12px; font-weight: 700; color: #6b6d7b">{{ h.year }}</span>
                    </div>
                </div>
                <div style="font-size: 12px; color: #9a9cab; margin-top: 10px">
                    Zelená = príjmy, farebná = výdavky. Uzavreté roky (🔒) ukazujú zmrazené čísla, ostatné sa počítajú naživo.
                </div>
            </Card>

            <div style="font-size: 12px; color: #9a9cab">
                Obdobie {{ formatDate(d.from) }} – {{ formatDate(d.to) }}. Počíta sa rovnako ako v Analýzach: bez prevodov a vkladov do portfólia, výdavky po odrátaní
                vrátení. Rozbehnutý rok sa porovnáva s rovnakými dňami minulého roka.
            </div>
        </div>

        <WrappedStories v-if="showStories && d" :data="d" :comment="storyComment" @close="closeStories" />
    </GrosLayout>
</template>

<style scoped>
.wr-btn {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 8px 12px;
    border-radius: 12px;
    background: #fff;
    color: #3a3c4a;
    font-weight: 700;
    font-size: 13px;
    box-shadow: 0 2px 8px rgba(60, 55, 40, 0.06);
}
.wr-btn:disabled {
    opacity: 0.6;
}
.wr-stats {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(140px, 1fr));
    gap: 14px;
}
.wr-label {
    font-size: 13px;
    color: #9a9cab;
    font-weight: 600;
}
.wr-value {
    font-size: 24px;
    font-weight: 800;
    letter-spacing: -0.5px;
    margin-top: 4px;
}
.wr-line {
    display: flex;
    justify-content: space-between;
    gap: 12px;
}
.wr-line > :last-child {
    text-align: right;
}
.wr-chip {
    padding: 6px 10px;
    border-radius: 10px;
}
.spin {
    animation: spin 1s linear infinite;
}
@keyframes spin {
    to {
        transform: rotate(360deg);
    }
}
</style>
