<script setup lang="ts">
import AddButton from '@/components/gros/AddButton.vue';
import ConfirmDelete from '@/components/gros/ConfirmDelete.vue';
import ExclusionModal from '@/components/gros/ExclusionModal.vue';
import LedgerDays from '@/components/gros/LedgerDays.vue';
import MonthlyBars from '@/components/gros/MonthlyBars.vue';
import PeriodSelector from '@/components/gros/PeriodSelector.vue';
import ReceiptModal from '@/components/gros/ReceiptModal.vue';
import RefundModal from '@/components/gros/RefundModal.vue';
import SplitParts from '@/components/gros/SplitParts.vue';
import TransactionModal from '@/components/gros/TransactionModal.vue';
import TxnTags from '@/components/gros/TxnTags.vue';
import { useGros } from '@/composables/useGros';
import GrosLayout from '@/layouts/GrosLayout.vue';
import { dayName, daysBetween, parseDay, today as todayIso } from '@/lib/days';
import { isoDate } from '@/lib/quickEntry';
import type { ReturnableItem } from '@/lib/returnSuggestion';
import type { TxnPart } from '@/lib/split';
import { Head, Link, router } from '@inertiajs/vue3';
import { ArrowLeftRight, Check, Download, Ellipsis, Eye, EyeOff, ListChecks, ReceiptText, RotateCcw, Search, Split, X } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

interface AccountRef {
    id: number;
    name: string;
    color: string;
}
interface RefundRow {
    id: number;
    amount: number | string;
    date: string;
    note: string | null;
    account_id: number;
    receipt?: { id: number; is_image: boolean } | null;
}
interface Txn {
    id: number;
    type: string;
    category_id: number | null;
    event_id: number | null;
    amount: number | string;
    account_id: number;
    to_account_id: number | null;
    date: string;
    note: string | null;
    excluded_from_analytics: boolean;
    exclusion_reason: string | null;
    source: string | null;
    refund_for_id: number | null;
    /** Nákup, ku ktorému toto vrátenie patrí (len pri vráteniach). */
    refund_for?: {
        id: number;
        note: string | null;
        split_note: string | null;
        category_id: number | null;
        date: string;
        amount: number | string;
    } | null;
    /** Rozdelená platba: riadok je celá objednávka, tu sú jej časti. */
    parts?: TxnPart[];
    refunded_amount: number | string;
    net_amount: number;
    refunds?: RefundRow[];
    // bloček s položkami nákupu (detail typov je v ReceiptModal)
    // (pri vrátení je to dobropis: status 'attached', bez položiek)
    receipt?: {
        id: number;
        status: 'ok' | 'mismatch' | 'failed' | 'attached';
        is_image: boolean;
        items: (ReturnableItem & { raw_name: string })[];
    } | null;
    account: AccountRef | null;
    to_account: AccountRef | null;
}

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

const { eur, eurS, categoryById, catName, catColor, catGlyph, formatDate, events, eventById, inkOf, tintOf } = useGros();

const filter = ref<'all' | 'income' | 'expense' | 'transfer'>('all');
// hľadanie z príkazového poľa (⌘K) príde v adrese
const query = ref(new URLSearchParams(window.location.search).get('q') ?? '');

function transferPath(t: Txn): string {
    return `${t.account?.name ?? '—'} → ${t.to_account?.name ?? '—'}`;
}

const showModal = ref(false);
const editTxn = ref<Txn | null>(null);
/** Na mobile sa akcie riadku rozbalia pod ním. */
const openRow = ref<number | null>(null);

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

/** Časti rozdelenej platby, inak transakcia sama — každá má svoju kategóriu a sumu. */
const pieces = (t: Txn) => t.parts ?? [t];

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

/** Suma po odrátaní vrátení — to, čo transakcia reálne stála. */
function net(t: Txn): number {
    return Number(t.net_amount ?? Number(t.amount) - Number(t.refunded_amount ?? 0));
}

// Súčty ignorujú vylúčené transakcie aj vrátenia — rovnako ako analýzy a rozpočty
const counted = computed(() => filtered.value.filter((t) => !t.excluded_from_analytics && !t.refund_for_id));

/** Kategórie, ktoré sú v skutočnosti presun do portfólia (server ich berie z rovnakého miesta ako analýzy). */
const savingsIds = computed(() => new Set(props.savingsCategoryIds));
const isSavings = (t: { category_id: number | null }) => t.category_id !== null && savingsIds.value.has(t.category_id);

/** Doklad sa nečaká (investície, lízing…) — ikona bločku sa ukáže, len keď doklad naozaj je. */
const receiptlessIds = computed(() => new Set(props.receiptlessCategoryIds));
const wantsReceipt = (t: Txn) => !!t.receipt || t.category_id === null || !receiptlessIds.value.has(t.category_id);

const excludedCount = computed(() => filtered.value.filter((t) => t.excluded_from_analytics).length);

const refundedSum = computed(() => counted.value.reduce((s, t) => s + Number(t.refunded_amount ?? 0), 0));

const excludeTxn = ref<Txn | null>(null);

// ── Hromadný výber → priradenie k udalosti ─────────────────────────────
const selecting = ref(false);
const selected = ref(new Set<number>());
const bulkEventId = ref<number | null>(null);

/** Do udalosti sa dá dať len výdavok (vrátenie ide so svojím nákupom). */
const selectable = (t: Txn) => t.type === 'expense' && !t.refund_for_id;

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

// ── Vrátenie peňazí: nemá vlastnú kategóriu, patrí k svojmu nákupu ───────
/** Kategória na ikonu — vrátenie si ju požičia od nákupu, ku ktorému patrí. */
function iconCategory(t: Txn): number | null {
    return t.refund_for_id ? (t.refund_for?.category_id ?? null) : t.category_id;
}
/** Názov nákupu, ku ktorému vrátenie patrí. */
function purchaseName(t: Txn): string {
    if (!t.refund_for) return 'nákup';
    const { note, split_note, category_id } = t.refund_for;
    return [note, split_note].filter(Boolean).join(' · ') || catName(category_id);
}
function rowTitle(t: Txn): string {
    if (t.refund_for_id) return t.note || `Vrátenie: ${purchaseName(t)}`;
    return t.note || catName(t.category_id);
}

/**
 * Ukáže nákup, ku ktorému vrátenie patrí: ak je v zozname, otvorí jeho okno
 * vrátení (nákup, čo sa vrátilo, čo reálne stál), inak prejde na jeho mesiac.
 */
function showPurchase(t: Txn) {
    const purchase = t.refund_for;
    if (!purchase) return;
    const row = props.transactions.find((x) => pieces(x).some((p) => p.id === purchase.id));
    if (row) {
        openRefund(row, row.parts ? purchase.id : null);
    } else {
        router.get('/transactions', { period: 'month', ref: purchase.date.slice(0, 7) }, { preserveScroll: true });
    }
}

function onRowClick(t: Txn) {
    if (selecting.value) toggleSelected(t);
    else editRow(t);
}

// Držíme id, nie objekt — po rozpárovaní vrátenia sa modal prekreslí z čerstvých props
const refundTxnId = ref<number | null>(null);
/** Pri rozdelenej platbe: ktorej časti sa vrátenie týka. */
const refundPartId = ref<number | null>(null);
function openRefund(t: Txn, partId: number | null = null) {
    refundTxnId.value = t.id;
    refundPartId.value = partId;
}
// cez id, nie objekt — po nahratí bločku sa modal prekreslí s čerstvými dátami
const receiptTxnId = ref<number | null>(null);
const receiptTxn = computed(() => props.transactions.find((t) => t.id === receiptTxnId.value) ?? null);
const refundTxn = computed(() => props.transactions.find((t) => t.id === refundTxnId.value) ?? null);

/** Z okna vrátení na doklad toho istého nákupu — ručné označenie vrátených položiek. */
function openReceiptFromRefund() {
    receiptTxnId.value = refundTxnId.value;
    refundTxnId.value = null;
}

/** Zaškrtnutie „vylúčiť" otvorí okienko s dôvodom; odškrtnutie vráti transakciu do analýzy hneď. */
function toggleExclusion(t: Txn) {
    if (t.excluded_from_analytics) {
        router.patch(`/transactions/${t.id}/exclusion`, { excluded_from_analytics: false }, { preserveScroll: true });
    } else {
        excludeTxn.value = t;
    }
}

const FILTERS = [
    { key: 'all', label: 'Všetko' },
    { key: 'expense', label: 'Výdavky' },
    { key: 'income', label: 'Príjmy' },
    { key: 'transfer', label: 'Prevody' },
] as const;
const plural = (n: number) => (n === 1 ? 'transakcia' : n > 1 && n < 5 ? 'transakcie' : 'transakcií');
const splitOnOpen = ref(false);
function openNew() {
    editTxn.value = null;
    splitOnOpen.value = false;
    showModal.value = true;
}
function editRow(t: Txn, split = false) {
    editTxn.value = t;
    splitOnOpen.value = split;
    showModal.value = true;
}
/** Rozdeliť na kategórie sa dá len výdavok, ktorý nezapísala appka sama. */
const splittable = (t: Txn) => t.type === 'expense' && !t.refund_for_id && !t.source;
function splitFromReceipt(t: Txn) {
    receiptTxnId.value = null;
    editRow(t, true);
}
function del(t: Txn) {
    router.delete(`/transactions/${t.id}`, { preserveScroll: true });
}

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
            <AddButton label="Pridať transakciu" @click="openNew" />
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

            <LedgerDays v-slot="{ item: t }" :items="shown" :total="daySum">
                <div
                    class="g-row click"
                    :class="{ faded: t.excluded_from_analytics || (selecting && !selectable(t)), picked: selected.has(t.id), open: openRow === t.id }"
                    tabindex="0"
                    role="button"
                    :aria-label="`${t.type === 'transfer' ? t.note || 'Prevod' : rowTitle(t)}, ${eur(net(t))}, upraviť`"
                    @click="onRowClick(t)"
                    @keydown.enter.self="onRowClick(t)"
                >
                    <span
                        v-if="selecting"
                        class="check"
                        :class="{ on: selected.has(t.id) }"
                        :style="{ visibility: selectable(t) ? 'visible' : 'hidden' }"
                    >
                        <Check v-if="selected.has(t.id)" :size="14" :stroke-width="3.2" />
                    </span>

                    <span v-if="t.parts" class="g-avatar" style="background: var(--g-track); color: var(--g-ink-2)">
                        <Split :size="18" :stroke-width="2.1" />
                    </span>
                    <span v-else-if="t.type === 'transfer'" class="g-avatar" style="background: var(--g-track); color: var(--g-ink-2)">
                        <ArrowLeftRight :size="18" :stroke-width="2.1" />
                    </span>
                    <span
                        v-else
                        class="g-avatar"
                        :style="{ background: tintOf(catColor(iconCategory(t))), color: inkOf(catColor(iconCategory(t))) }"
                        >{{ catGlyph(iconCategory(t)) }}</span
                    >

                    <div class="grow">
                        <div class="title">
                            <span class="name">{{ t.type === 'transfer' ? t.note || 'Prevod' : rowTitle(t) }}</span>
                            <TxnTags
                                v-if="t.type !== 'transfer'"
                                :event-id="t.event_id"
                                :source="t.source"
                                :excluded="t.excluded_from_analytics"
                                :reason="t.exclusion_reason"
                                :is-refund="!!t.refund_for_id"
                                :refunded-amount="Number(t.refunded_amount ?? 0)"
                                :amount="Number(t.amount)"
                            />
                        </div>
                        <div class="sub">
                            <template v-if="t.type === 'transfer'">{{ transferPath(t) }}</template>
                            <template v-else-if="t.refund_for_id">
                                Vrátenie k nákupu
                                <template v-if="t.refund_for">
                                    <button
                                        type="button"
                                        class="g-textlink"
                                        title="Zobraziť nákup, ku ktorému vrátenie patrí"
                                        @click.stop="showPurchase(t)"
                                    >
                                        {{ purchaseName(t) }}
                                    </button>
                                    ({{ eur(Number(t.refund_for.amount)) }}, {{ formatDate(t.refund_for.date) }})
                                </template>
                            </template>
                            <template v-else>
                                {{ t.note && !t.parts ? catName(t.category_id) : ''
                                }}<template v-if="accounts.length > 1">{{ t.note && !t.parts ? ' · ' : '' }}{{ t.account?.name ?? '—' }}</template>
                            </template>
                        </div>
                        <SplitParts v-if="t.parts" :parts="t.parts" />
                        <div v-if="Number(t.refunded_amount ?? 0) > 0" class="sub g-good">
                            Vrátené {{ eur(Number(t.refunded_amount)) }}, reálne stálo {{ eur(net(t)) }}
                        </div>
                        <div v-if="t.excluded_from_analytics && t.exclusion_reason" class="sub g-warn">Dôvod: {{ t.exclusion_reason }}</div>
                    </div>

                    <div v-if="!selecting" class="row-actions" @click.stop>
                        <a
                            v-if="t.refund_for_id && t.receipt"
                            :href="`/receipts/${t.receipt.id}/file`"
                            target="_blank"
                            rel="noopener"
                            class="g-icon-btn keep"
                            title="Otvoriť dobropis"
                            aria-label="Otvoriť dobropis"
                        >
                            <ReceiptText :size="16" :stroke-width="2.1" />
                        </a>
                        <template v-if="t.type === 'expense'">
                            <button
                                v-if="!t.refund_for_id && wantsReceipt(t)"
                                type="button"
                                class="g-icon-btn"
                                :class="{ keep: t.receipt, warn: t.receipt && t.receipt.status !== 'ok' }"
                                :title="t.receipt ? 'Bloček a položky nákupu' : 'Priložiť bloček'"
                                :aria-label="t.receipt ? 'Bloček a položky nákupu' : 'Priložiť bloček'"
                                @click="receiptTxnId = t.id"
                            >
                                <ReceiptText :size="16" :stroke-width="2.1" />
                            </button>
                            <button
                                v-if="splittable(t)"
                                type="button"
                                class="g-icon-btn"
                                :title="t.parts ? 'Upraviť rozdelenie' : 'Rozdeliť na kategórie'"
                                :aria-label="t.parts ? 'Upraviť rozdelenie' : 'Rozdeliť na kategórie'"
                                @click="editRow(t, true)"
                            >
                                <Split :size="16" :stroke-width="2.1" />
                            </button>
                            <button type="button" class="g-icon-btn" title="Vrátenie peňazí" aria-label="Vrátenie peňazí" @click="openRefund(t)">
                                <RotateCcw :size="16" :stroke-width="2.1" />
                            </button>
                        </template>
                        <button
                            v-if="t.type !== 'transfer'"
                            type="button"
                            class="g-icon-btn"
                            :title="t.excluded_from_analytics ? 'Vrátiť do analýzy' : 'Vylúčiť z analýzy'"
                            :aria-label="t.excluded_from_analytics ? 'Vrátiť do analýzy' : 'Vylúčiť z analýzy'"
                            @click="toggleExclusion(t)"
                        >
                            <component :is="t.excluded_from_analytics ? EyeOff : Eye" :size="16" :stroke-width="2.1" />
                        </button>
                        <ConfirmDelete @confirm="del(t)" />
                    </div>

                    <div class="sum" :class="{ 'g-good': t.type === 'income', muted: t.type === 'transfer' }">
                        {{ t.type === 'income' ? '+' : t.type === 'transfer' ? '' : '−' }}{{ eur(t.type === 'transfer' ? Number(t.amount) : net(t)) }}
                        <s v-if="Number(t.refunded_amount ?? 0) > 0">{{ eur(Number(t.amount)) }}</s>
                    </div>
                    <button
                        v-if="!selecting"
                        type="button"
                        class="g-icon-btn more"
                        aria-label="Ďalšie možnosti"
                        :aria-expanded="openRow === t.id"
                        @click.stop="openRow = openRow === t.id ? null : t.id"
                    >
                        <Ellipsis :size="17" :stroke-width="2.2" />
                    </button>
                </div>
            </LedgerDays>

            <div v-if="!shown.length" class="g-card g-empty">
                <template v-if="searching">
                    <strong>Pre „{{ query }}“ sa nič nenašlo</strong>
                    <p v-if="period.key !== 'all'">Hľadalo sa len v období {{ period.label }}.</p>
                    <button v-if="period.key !== 'all'" type="button" class="g-btn primary" @click="searchEverywhere">Hľadať v celej histórii</button>
                </template>
                <template v-else>
                    <strong>V tomto období nie sú žiadne transakcie</strong>
                    <p>Zapíš prvú tlačidlom Pridať, alebo odkiaľkoľvek cez ⌘K.</p>
                    <button type="button" class="g-btn primary" @click="openNew">Pridať transakciu</button>
                </template>
            </div>
        </div>

        <TransactionModal v-if="showModal" :accounts="accounts" :transaction="editTxn" :split="splitOnOpen" @close="showModal = false" />
        <ExclusionModal v-if="excludeTxn" :transaction-id="excludeTxn.id" :reason="excludeTxn.exclusion_reason" @close="excludeTxn = null" />
        <ReceiptModal
            v-if="receiptTxn"
            :transaction="receiptTxn"
            :item-categories="itemCategories"
            :item-category-groups="itemCategoryGroups"
            :splittable="splittable(receiptTxn)"
            @close="receiptTxnId = null"
            @split="splitFromReceipt(receiptTxn)"
        />
        <RefundModal
            v-if="refundTxn"
            :transaction="refundTxn"
            :part-id="refundPartId"
            :accounts="accounts"
            :candidates="transactions"
            @close="refundTxnId = null"
            @receipt="openReceiptFromRefund"
        />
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
.title {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 3px 8px;
}
.faded {
    opacity: 0.5;
}
.picked {
    background: var(--g-accent-bg);
}
.check {
    width: 22px;
    height: 22px;
    flex-shrink: 0;
    display: grid;
    place-items: center;
    border-radius: 7px;
    border: 1.5px solid var(--g-line-2);
    color: #fff;
}
.check.on {
    background: var(--g-primary);
    border-color: var(--g-primary);
}
.sum {
    min-width: 92px;
    text-align: right;
}
.sum.muted {
    color: var(--g-ink-2);
}
.sum s {
    display: block;
    font-size: 12px;
    font-weight: 500;
    color: var(--g-ink-4);
}
.row-actions {
    display: flex;
    gap: 2px;
}
.more {
    display: none;
}
.row-actions .keep {
    color: var(--g-accent);
}
.row-actions .warn {
    color: var(--g-warn);
}
/* myšou sa akcie ukážu až na riadku, doklad pri nákupe ostáva viditeľný */
@media (hover: hover) {
    .row-actions > :not(.keep, .armed) {
        opacity: 0;
    }
    .g-row:hover .row-actions > *,
    .g-row:focus-within .row-actions > * {
        opacity: 1;
    }
}
@container (max-width: 560px) {
    .g-row {
        flex-wrap: wrap;
        gap: 10px 12px;
        padding: 11px 8px;
    }
    .sum {
        order: 3;
        min-width: 0;
    }
    .more {
        display: grid;
        order: 4;
        margin: 0 -6px 0 -8px;
    }
    .row-actions {
        display: none;
        order: 5;
        flex-basis: 100%;
        justify-content: flex-end;
        gap: 6px;
    }
    .open .row-actions {
        display: flex;
    }
    .open .row-actions > * {
        opacity: 1 !important;
        background: var(--g-raise);
    }
    .tools {
        display: none;
    }
    .figures {
        margin: 16px 0;
    }
}
</style>
