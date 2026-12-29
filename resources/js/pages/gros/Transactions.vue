<script setup lang="ts">
import AddButton from '@/components/gros/AddButton.vue';
import MonthlyBars from '@/components/gros/MonthlyBars.vue';
import PeriodSelector from '@/components/gros/PeriodSelector.vue';
import TxnLedger from '@/components/gros/TxnLedger.vue';
import { useGros } from '@/composables/useGros';
import GrosLayout from '@/layouts/GrosLayout.vue';
import { dayName, daysBetween, parseDay, today as todayIso } from '@/lib/days';
import { isoDate } from '@/lib/quickEntry';
import type { TxnPart } from '@/lib/split';
import { net, pieces, selectable, transferPath, type Txn } from '@/lib/txn';
import { Head, Link, router } from '@inertiajs/vue3';
import { Download, ListChecks, Search, X } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

const props = defineProps<{
    transactions: Txn[];
    accounts: { id: number; name: string }[];
    period: { key: string; ref: string | null; from: string | null; to: string | null; label: string };
    dataRange: { min: string | null; max: string | null };
    savingsCategoryIds: number[];
    receiptlessCategoryIds: number[];
    itemCategories: Record<string, string>;
    itemCategoryGroups: { label: string; options: { key: string; label: string }[] }[];
}>();

const { eur, eurS, categoryById, catName, formatDate, events, eventById } = useGros();

const filter = ref<'all' | 'income' | 'expense' | 'transfer'>('all');
// hľadanie z príkazového poľa (⌘K) príde v adrese
const query = ref(new URLSearchParams(window.location.search).get('q') ?? '');

const ledger = ref<InstanceType<typeof TxnLedger> | null>(null);

// ── Vyhľadávanie ────────────────────────────────────────────────────────
/** Bez diakritiky a malými — „restauracia" nájde „Reštaurácia". */
function normalize(s: string): string {
    return s
        .normalize('NFD')
        .replace(/\p{Diacritic}/gu, '')
        .toLowerCase();
}

function typeLabel(t: Txn): string {
    if (t.refund_for_id) return 'vrátenie refundácia';
    return t.type === 'income' ? 'príjem' : t.type === 'transfer' ? 'prevod' : 'výdavok';
}

/** Všetko, v čom sa dá transakciu nájsť, zlepené do jedného reťazca. */
function haystack(t: Txn): string {
    const amount = Number(t.amount);
    const categories = pieces(t).flatMap((p) => {
        const category = categoryById(p.category_id);
        return [category?.name ?? '', category?.parent_id ? catName(category.parent_id) : ''];
    });

    return normalize(
        [
            t.note ?? '',
            t.type === 'transfer' ? transferPath(t) : categories.join(' '),
            (t.parts ?? []).map((p) => `${p.split_note ?? ''} ${p.amount.toFixed(2).replace('.', ',')}`).join(' '),
            t.account?.name ?? '',
            t.to_account?.name ?? '',
            typeLabel(t),
            eventById(t.event_id)?.name ?? '',
            t.exclusion_reason ?? '',
            (t.refunds ?? []).map((r) => r.note ?? '').join(' '),
            // vrátenie sa dá nájsť aj podľa nákupu, ku ktorému patrí
            t.refund_for ? `${t.refund_for.note ?? ''} ${catName(t.refund_for.category_id)}` : '',
            (t.receipt?.items ?? []).map((i) => `${i.name} ${i.raw_name}`).join(' '),
            t.date,
            formatDate(t.date),
            amount.toFixed(2),
            amount.toFixed(2).replace('.', ','),
            String(amount),
        ].join(' '),
    );
}

/** Predpočítané reťazce — hľadá sa pri každom písmene, nech to netrhá. */
const haystacks = computed(() => {
    const map = new Map<number, string>();
    for (const t of props.transactions) map.set(t.id, haystack(t));
    return map;
});

/**
 * Jeden výraz z dopytu. Okrem textu rozumie aj sumám: `>100`, `<50`,
 * `100-200` a `=45`.
 */
function matchesTerm(t: Txn, term: string): boolean {
    const amount = Number(t.amount);
    const netAmount = net(t);

    // „2026-05" je dátum, nie rozsah súm — inak by pomlčka zmiatla výpočet
    if (/^\d{4}-\d{1,2}(-\d{1,2})?$/.test(term)) {
        return (haystacks.value.get(t.id) ?? '').includes(normalize(term));
    }

    const range = term.match(/^(\d+(?:[.,]\d+)?)-(\d+(?:[.,]\d+)?)$/);
    if (range) {
        const lo = Number(range[1].replace(',', '.'));
        const hi = Number(range[2].replace(',', '.'));
        return (amount >= lo && amount <= hi) || (netAmount >= lo && netAmount <= hi);
    }

    const compare = term.match(/^([<>]=?|=)(\d+(?:[.,]\d+)?)$/);
    if (compare) {
        const value = Number(compare[2].replace(',', '.'));
        switch (compare[1]) {
            case '>':
                return amount > value;
            case '>=':
                return amount >= value;
            case '<':
                return amount < value;
            case '<=':
                return amount <= value;
            default:
                return Math.abs(amount - value) < 0.005;
        }
    }

    return (haystacks.value.get(t.id) ?? '').includes(normalize(term));
}

const terms = computed(() => query.value.trim().split(/\s+/).filter(Boolean));

// Obdobie orezáva už server; tu ostáva filter typu a hľadanie
const filtered = computed(() =>
    props.transactions.filter((t) => (filter.value === 'all' || t.type === filter.value) && terms.value.every((term) => matchesTerm(t, term))),
);

const searching = computed(() => terms.value.length > 0);

// ── Pás dní / mesiacov ──────────────────────────────────────────────────
// Do dvoch mesiacov po dňoch (klik nechá len ten deň), dlhšie obdobie po
// mesiacoch (klik mesiac otvorí).
const day = ref<string | null>(null);
watch([() => props.period.label, query, filter], () => (day.value = null));

const fmtMonth = new Intl.DateTimeFormat('sk-SK', { month: 'long', year: 'numeric' });
const fmtMonthShort = new Intl.DateTimeFormat('sk-SK', { month: 'short' });
const today = todayIso();

interface Bucket {
    key: string;
    label: string;
    name: string;
}
const range = computed(() => {
    const dates = props.transactions.map((t) => t.date.slice(0, 10));
    const from = props.period.from?.slice(0, 10) ?? dates[dates.length - 1] ?? today;
    const to = props.period.to?.slice(0, 10) ?? (dates[0] > today ? dates[0] : today);
    return { from, to, daily: daysBetween(from, to) <= 62 };
});
const buckets = computed<Bucket[]>(() => {
    const { from, to, daily } = range.value;
    const out: Bucket[] = [];
    const end = parseDay(to);
    for (
        let d = parseDay(daily ? from : from.slice(0, 7) + '-01');
        d <= end;
        d = new Date(d.getFullYear(), d.getMonth() + (daily ? 0 : 1), daily ? d.getDate() + 1 : 1)
    ) {
        const iso = isoDate(d);
        out.push(
            daily
                ? { key: iso, label: String(d.getDate()) + '.', name: dayName(iso) }
                : {
                      key: iso.slice(0, 7),
                      label: fmtMonthShort.format(d) + (d.getMonth() === 0 ? ` ${d.getFullYear()}` : ''),
                      name: fmtMonth.format(d),
                  },
        );
    }
    return out;
});

interface Sums {
    income: number;
    spent: number;
    invested: number;
    moved: number;
}
const sumsOf = (list: Txn[]): Sums => {
    const s = { income: 0, spent: 0, invested: 0, moved: 0 };
    for (const t of list) {
        if (t.type === 'transfer') s.moved += Number(t.amount);
        if (t.type === 'transfer' || t.excluded_from_analytics || t.refund_for_id) continue;
        if (t.type === 'income') s.income += Number(t.amount);
        else
            for (const p of pieces(t)) {
                if (isSavings(p)) s.invested += Number(p.net_amount);
                else s.spent += Number(p.net_amount);
            }
    }
    return s;
};
const byBucket = computed(() => {
    const len = range.value.daily ? 10 : 7;
    const map = new Map<string, Txn[]>();
    for (const t of filtered.value) {
        const k = t.date.slice(0, len);
        map.set(k, [...(map.get(k) ?? []), t]);
    }
    return buckets.value.map((b) => sumsOf(map.get(b.key) ?? []));
});
const bars = computed(() =>
    buckets.value.map((b, i) => {
        const s = byBucket.value[i];
        const value = filter.value === 'income' ? s.income : filter.value === 'transfer' ? s.moved : s.spent;
        return {
            label: b.label,
            name: b.name,
            bars: [{ value, color: filter.value === 'income' ? 'var(--g-silver)' : 'var(--g-accent)' }],
            mark: filter.value !== 'income' && s.income > 0 ? 'var(--g-silver)' : null,
        };
    }),
);
const hoverBar = ref<number | null>(null);
const activeBar = computed(() => (day.value ? buckets.value.findIndex((b) => b.key === day.value) : null));
function pickBar(i: number) {
    const key = buckets.value[i].key;
    if (range.value.daily) day.value = day.value === key ? null : key;
    else router.get('/transactions', { period: 'month', ref: key }, { preserveScroll: true, preserveState: true });
}

/** Čísla nad grafom patria dňu pod kurzorom, zvolenému dňu alebo celému obdobiu. */
const figures = computed(() => {
    const i = hoverBar.value ?? activeBar.value;
    if (i !== null && buckets.value[i]) return { name: buckets.value[i].name, ...byBucket.value[i] };
    return { name: props.period.label, ...sumsOf(filtered.value) };
});

// ── Zoznam po dňoch ─────────────────────────────────────────────────────
const shown = computed(() => (day.value ? filtered.value.filter((t) => t.date.slice(0, 10) === day.value) : filtered.value));
const daySum = (list: Txn[]) => {
    const { spent } = sumsOf(list);
    return spent ? eur(spent) : null;
};

/** Hľadanie beží len nad načítaným obdobím — inde treba prepnúť na celé. */
function searchEverywhere() {
    router.get('/transactions', { period: 'all' }, { preserveScroll: true, preserveState: true, replace: true });
}

// Súčty ignorujú vylúčené transakcie aj vrátenia — rovnako ako analýzy a rozpočty
const counted = computed(() => filtered.value.filter((t) => !t.excluded_from_analytics && !t.refund_for_id));

/** Kategórie, ktoré sú v skutočnosti presun do portfólia (server ich berie z rovnakého miesta ako analýzy). */
const savingsIds = computed(() => new Set(props.savingsCategoryIds));
const isSavings = (t: { category_id: number | null }) => t.category_id !== null && savingsIds.value.has(t.category_id);

const excludedCount = computed(() => filtered.value.filter((t) => t.excluded_from_analytics).length);

const refundedSum = computed(() => counted.value.reduce((s, t) => s + Number(t.refunded_amount ?? 0), 0));

// ── Hromadný výber → priradenie k udalosti ─────────────────────────────
const selecting = ref(false);
const selected = ref(new Set<number>());
const bulkEventId = ref<number | null>(null);

function toggleSelecting() {
    selecting.value = !selecting.value;
    selected.value = new Set();
    bulkEventId.value = events.value[0]?.id ?? null;
}

function toggleSelected(t: Txn) {
    if (!selectable(t)) return;
    const next = new Set(selected.value);
    if (next.has(t.id)) next.delete(t.id);
    else next.add(t.id);
    selected.value = next;
}

const selectableFiltered = computed(() => filtered.value.filter(selectable));
const allSelected = computed(() => selectableFiltered.value.length > 0 && selectableFiltered.value.every((t) => selected.value.has(t.id)));
function toggleAll() {
    selected.value = allSelected.value ? new Set() : new Set(selectableFiltered.value.map((t) => t.id));
}

const selectedSum = computed(() => props.transactions.filter((t) => selected.value.has(t.id)).reduce((s, t) => s + net(t), 0));

function applyEvent(eventId: number | null) {
    router.patch(
        '/transactions/event',
        { ids: [...selected.value], event_id: eventId },
        {
            preserveScroll: true,
            onSuccess: () => {
                selecting.value = false;
                selected.value = new Set();
            },
        },
    );
}

const FILTERS = [
    { key: 'all', label: 'Všetko' },
    { key: 'expense', label: 'Výdavky' },
    { key: 'income', label: 'Príjmy' },
    { key: 'transfer', label: 'Prevody' },
] as const;
const plural = (n: number) => (n === 1 ? 'transakcia' : n > 1 && n < 5 ? 'transakcie' : 'transakcií');
function csvEsc(v: string): string {
    const s = String(v ?? '');
    return /[",;\n]/.test(s) ? '"' + s.replace(/"/g, '""') + '"' : s;
}
function exportCsv() {
    const head = ['Dátum', 'Typ', 'Kategória', 'Poznámka', 'Účet', 'Suma (EUR)', 'Vrátené (EUR)', 'Čistá suma (EUR)'];
    const lines = [head.join(';')];
    filtered.value.forEach((t) => {
        // rozdelená platba má v tabuľke riadok za každú časť, aby sedeli súčty po kategóriách
        for (const p of pieces(t)) {
            const part = t.parts ? (p as TxnPart) : null;
            lines.push(
                [
                    formatDate(t.date),
                    t.refund_for_id ? 'Vrátenie' : t.type === 'income' ? 'Príjem' : t.type === 'transfer' ? 'Prevod' : 'Výdavok',
                    t.type === 'transfer' ? '' : catName(p.category_id),
                    [t.note, part?.split_note].filter(Boolean).join(' · '),
                    t.type === 'transfer' ? transferPath(t) : (t.account?.name ?? ''),
                    (t.type === 'expense' ? '-' : '') + Number(p.amount).toFixed(2).replace('.', ','),
                    Number(p.refunded_amount ?? 0)
                        .toFixed(2)
                        .replace('.', ','),
                    (t.type === 'expense' ? '-' : '') + (part ? part.net_amount : net(t)).toFixed(2).replace('.', ','),
                ]
                    .map(csvEsc)
                    .join(';'),
            );
        }
    });
    const csv = '﻿' + lines.join('\r\n');
    const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    // Export je za zvolené obdobie — nech je to vidieť aj na názve súboru
    a.download = `gros-transakcie-${props.period.label.replace(/[^\p{L}\p{N}]+/gu, '-').toLowerCase()}.csv`;
    document.body.appendChild(a);
    a.click();
    setTimeout(() => {
        document.body.removeChild(a);
        URL.revokeObjectURL(url);
    }, 100);
}
</script>

<template>
    <Head title="Transakcie" />
    <GrosLayout title="Transakcie" subtitle="Čo sa dialo s peniazmi, deň po dni">
        <template #action>
            <AddButton label="Pridať transakciu" @click="ledger?.openNew()" />
        </template>

        <div class="g-page gros-rise">
            <section class="g-card">
                <div class="top">
                    <PeriodSelector :period="period" :data-range="dataRange" path="/transactions" />
                    <div class="tools">
                        <button
                            type="button"
                            class="g-btn"
                            :class="{ primary: selecting }"
                            title="Vybrať viac výdavkov a priradiť ich k udalosti (napr. dovolenke)"
                            @click="toggleSelecting"
                        >
                            <ListChecks :size="16" :stroke-width="2.2" /> {{ selecting ? 'Zrušiť výber' : 'Vybrať' }}
                        </button>
                        <button type="button" class="g-btn" title="Stiahnuť zobrazené transakcie ako CSV" @click="exportCsv">
                            <Download :size="16" :stroke-width="2.2" /> CSV
                        </button>
                    </div>
                </div>

                <div class="figures" aria-live="off">
                    <div>
                        <p class="g-lead">{{ filter === 'income' ? 'Príjmy' : filter === 'transfer' ? 'Prevody' : 'Minuté' }} · {{ figures.name }}</p>
                        <p class="g-hero">{{ eur(filter === 'income' ? figures.income : filter === 'transfer' ? figures.moved : figures.spent) }}</p>
                    </div>
                    <dl v-if="searching">
                        <div>
                            <dt>Počet</dt>
                            <dd class="g-figure">{{ shown.length }}×</dd>
                        </div>
                        <div v-if="shown.length">
                            <dt>V priemere</dt>
                            <dd class="g-figure">{{ eur(shown.reduce((s, t) => s + net(t), 0) / shown.length) }}</dd>
                        </div>
                    </dl>
                    <dl v-else-if="filter === 'all'">
                        <div>
                            <dt><i style="background: var(--g-silver)"></i>Príjmy</dt>
                            <dd class="g-figure">{{ eur(figures.income) }}</dd>
                        </div>
                        <div v-if="figures.invested" title="Do portfólia — nie je to minuté">
                            <dt>Do portfólia</dt>
                            <dd class="g-figure">{{ eur(figures.invested) }}</dd>
                        </div>
                        <div>
                            <dt>Zostalo</dt>
                            <dd class="g-figure" :class="{ 'g-bad': figures.income - figures.spent - figures.invested < 0 }">
                                {{ eurS(figures.income - figures.spent - figures.invested) }}
                            </dd>
                        </div>
                    </dl>
                </div>

                <MonthlyBars
                    v-if="buckets.length > 1"
                    v-model:hover="hoverBar"
                    :items="bars"
                    :height="132"
                    :bar-max="26"
                    :active="activeBar"
                    :tooltip="false"
                    pickable
                    @pick="pickBar"
                />
            </section>

            <div class="bar">
                <label class="search">
                    <Search :size="17" :stroke-width="2.2" />
                    <input
                        v-model="query"
                        type="search"
                        placeholder="Lidl, reštaurácia, >100, 45,90…"
                        aria-label="Hľadať v transakciách"
                        @keydown.esc="query = ''"
                    />
                    <button v-if="searching" type="button" class="g-icon-btn" aria-label="Zrušiť hľadanie" @click="query = ''">
                        <X :size="16" :stroke-width="2.4" />
                    </button>
                </label>
                <div class="g-chips">
                    <button v-for="f in FILTERS" :key="f.key" type="button" class="g-chip" :class="{ on: filter === f.key }" @click="filter = f.key">
                        {{ f.label }}
                    </button>
                </div>
            </div>

            <p class="summary g-note">
                {{ shown.length }} {{ plural(shown.length) }}
                <template v-if="day">
                    za {{ dayName(day).toLowerCase() }}.
                    <button type="button" class="g-textlink" @click="day = null">Ukázať celé obdobie</button>
                </template>
                <template v-else-if="searching && period.key !== 'all'">
                    v období {{ period.label }}. <button type="button" class="g-textlink" @click="searchEverywhere">Hľadať v celej histórii</button>
                </template>
                <span v-if="excludedCount">· {{ excludedCount }} mimo analýzy</span>
                <span v-if="refundedSum">· vrátené {{ eur(refundedSum) }}</span>
            </p>

            <!-- Hromadné priradenie k udalosti -->
            <div v-if="selecting" class="bulk">
                <button type="button" class="g-textlink" @click="toggleAll">{{ allSelected ? 'Zrušiť všetky' : 'Vybrať všetky výdavky' }}</button>
                <span>{{ selected.size }} vybraných · {{ eur(selectedSum) }}</span>
                <template v-if="events.length">
                    <select v-model="bulkEventId" aria-label="Udalosť">
                        <option v-for="e in events" :key="e.id" :value="e.id">{{ (e.icon ? e.icon + ' ' : '') + e.name }}</option>
                    </select>
                    <button type="button" class="g-btn primary" :disabled="!selected.size" @click="applyEvent(bulkEventId)">Priradiť</button>
                    <button type="button" class="plain" :disabled="!selected.size" title="Vrátiť medzi bežné výdavky" @click="applyEvent(null)">
                        Vybrať z udalosti
                    </button>
                </template>
                <Link v-else href="/events" class="g-btn primary">Najprv vytvor udalosť</Link>
            </div>

            <TxnLedger
                ref="ledger"
                :items="shown"
                :all="transactions"
                :total="daySum"
                :scope="[period.label, query, filter, day].join('|')"
                :accounts="accounts"
                :receiptless-category-ids="receiptlessCategoryIds"
                :item-categories="itemCategories"
                :item-category-groups="itemCategoryGroups"
                :selecting="selecting"
                :selected="selected"
                @toggle="toggleSelected"
            />

            <div v-if="!shown.length" class="g-card g-empty">
                <template v-if="searching">
                    <strong>Pre „{{ query }}“ sa nič nenašlo</strong>
                    <p v-if="period.key !== 'all'">Hľadalo sa len v období {{ period.label }}.</p>
                    <button v-if="period.key !== 'all'" type="button" class="g-btn primary" @click="searchEverywhere">Hľadať v celej histórii</button>
                </template>
                <template v-else>
                    <strong>V tomto období nie sú žiadne transakcie</strong>
                    <p>Zapíš prvú tlačidlom Pridať, alebo odkiaľkoľvek cez ⌘K.</p>
                    <button type="button" class="g-btn primary" @click="ledger?.openNew()">Pridať transakciu</button>
                </template>
            </div>
        </div>
    </GrosLayout>
</template>

<style scoped>
.top {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
}
.tools {
    display: flex;
    gap: 7px;
}
.tools .g-btn {
    padding: 9px 13px;
    font-size: 13px;
}
.figures {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-end;
    justify-content: space-between;
    gap: 12px 32px;
    margin: 20px 0 18px;
}
.figures dl {
    display: flex;
    flex-wrap: wrap;
    gap: 10px 30px;
}
.figures dt {
    display: flex;
    align-items: center;
    gap: 7px;
    font-size: 12.5px;
    color: var(--g-ink-3);
}
.figures dt i {
    width: 8px;
    height: 8px;
    border-radius: 50%;
}
.figures dd {
    font-size: 19px;
    font-variant-numeric: tabular-nums;
}
.bar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
    margin-top: 16px;
}
.search {
    flex: 1 1 260px;
    display: flex;
    align-items: center;
    gap: 10px;
    height: 44px;
    padding: 0 6px 0 14px;
    border-radius: 13px;
    background: var(--g-card);
    box-shadow: var(--g-shadow-sm);
    color: var(--g-ink-3);
}
.search:focus-within {
    outline: 2px solid var(--g-accent);
}
.search input {
    flex: 1;
    min-width: 0;
    border: 0;
    padding: 0;
    background: none;
    color: var(--g-ink);
    font-size: 14px;
    font-weight: 500;
    outline: none;
    box-shadow: none;
}
.search input::placeholder {
    color: var(--g-ink-4);
}
.search input::-webkit-search-cancel-button {
    display: none;
}
.bar .g-chip:not(.on) {
    background: var(--g-card);
    box-shadow: var(--g-shadow-sm);
}
.bar .g-chip {
    padding: 11px 15px;
}
.summary {
    margin: 14px 4px 0;
}
.bulk {
    position: sticky;
    top: 8px;
    z-index: 30;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 12px;
    margin-top: 12px;
    padding: 11px 14px;
    border-radius: 16px;
    background: var(--g-pop);
    color: #fff;
    font-size: 13px;
    font-weight: 600;
    box-shadow: 0 12px 30px rgba(20, 18, 30, 0.25);
}
.bulk span {
    flex: 1;
}
.bulk .g-textlink:hover {
    color: #fff;
}
.bulk select,
.bulk .plain {
    border: 0;
    border-radius: 10px;
    background-color: var(--g-pop-2);
    color: #fff;
    font-size: 13px;
    font-weight: 500;
}
.bulk .plain {
    padding: 9px 13px;
}
.bulk .plain:disabled {
    opacity: 0.5;
}
@container (max-width: 560px) {
    .tools {
        display: none;
    }
    .figures {
        margin: 16px 0;
    }
}
</style>
