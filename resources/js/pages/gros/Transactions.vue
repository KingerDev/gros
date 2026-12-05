<script setup lang="ts">
import AddButton from '@/components/gros/AddButton.vue';
import ExclusionModal from '@/components/gros/ExclusionModal.vue';
import PeriodSelector from '@/components/gros/PeriodSelector.vue';
import ReceiptModal from '@/components/gros/ReceiptModal.vue';
import RefundModal from '@/components/gros/RefundModal.vue';
import TransactionModal from '@/components/gros/TransactionModal.vue';
import TxnTags from '@/components/gros/TxnTags.vue';
import { useGros } from '@/composables/useGros';
import GrosLayout from '@/layouts/GrosLayout.vue';
import type { ReturnableItem } from '@/lib/returnSuggestion';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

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
    refund_for?: { id: number; note: string | null; category_id: number | null; date: string; amount: number | string } | null;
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

const { eur, primary, categoryById, catName, catColor, catGlyph, hexToRgba, formatDate, events, eventById } = useGros();

const filter = ref<'all' | 'income' | 'expense' | 'transfer'>('all');
const query = ref('');

function transferPath(t: Txn): string {
    return `${t.account?.name ?? '—'} → ${t.to_account?.name ?? '—'}`;
}

const showModal = ref(false);
const editTxn = ref<Txn | null>(null);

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
    const category = categoryById(t.category_id);
    const group = category?.parent_id ? catName(category.parent_id) : '';
    const amount = Number(t.amount);

    return normalize(
        [
            t.note ?? '',
            t.type === 'transfer' ? transferPath(t) : (category?.name ?? ''),
            group,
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
const inSum = computed(() => counted.value.filter((t) => t.type === 'income').reduce((s, t) => s + Number(t.amount), 0));

/** Kategórie, ktoré sú v skutočnosti presun do portfólia (server ich berie z rovnakého miesta ako analýzy). */
const savingsIds = computed(() => new Set(props.savingsCategoryIds));
const isSavings = (t: Txn) => t.category_id !== null && savingsIds.value.has(t.category_id);

/** Doklad sa nečaká (investície, lízing…) — ikona bločku sa ukáže, len keď doklad naozaj je. */
const receiptlessIds = computed(() => new Set(props.receiptlessCategoryIds));
const wantsReceipt = (t: Txn) => !!t.receipt || t.category_id === null || !receiptlessIds.value.has(t.category_id);

const expenses = computed(() => counted.value.filter((t) => t.type === 'expense'));
// Investície nie sú minuté peniaze — v súčte stoja vedľa výdavkov, nie v nich
const investedSum = computed(() => expenses.value.filter(isSavings).reduce((s, t) => s + net(t), 0));
const outSum = computed(() => expenses.value.filter((t) => !isSavings(t)).reduce((s, t) => s + net(t), 0));
const excludedCount = computed(() => filtered.value.filter((t) => t.excluded_from_analytics).length);

const refundedSum = computed(() => counted.value.reduce((s, t) => s + Number(t.refunded_amount ?? 0), 0));

/** Vysvetlivka pri súčte výdavkov — čo všetko v ňom nie je. */
const expenseTitle = computed(() => {
    const parts: string[] = [];
    if (refundedSum.value) parts.push('po odrátaní vrátení');
    if (investedSum.value) parts.push('bez investícií');
    return parts.length ? 'Výdavky ' + parts.join(', ') : undefined;
});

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
    return t.refund_for ? t.refund_for.note || catName(t.refund_for.category_id) : 'nákup';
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
    if (props.transactions.some((x) => x.id === purchase.id)) {
        refundTxnId.value = purchase.id;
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

function filterStyle(v: string) {
    const active = filter.value === v;
    return {
        padding: '9px 16px',
        borderRadius: '12px',
        fontSize: '13.5px',
        fontWeight: 700,
        color: active ? '#fff' : '#61637a',
        background: active ? primary.value : '#fff',
        boxShadow: active ? 'none' : '0 2px 8px rgba(60,55,40,.05)',
    };
}
function openNew() {
    editTxn.value = null;
    showModal.value = true;
}
function editRow(t: Txn) {
    editTxn.value = t;
    showModal.value = true;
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
        lines.push(
            [
                formatDate(t.date),
                t.refund_for_id ? 'Vrátenie' : t.type === 'income' ? 'Príjem' : t.type === 'transfer' ? 'Prevod' : 'Výdavok',
                t.type === 'transfer' ? '' : catName(t.category_id),
                t.note ?? '',
                t.type === 'transfer' ? transferPath(t) : (t.account?.name ?? ''),
                (t.type === 'expense' ? '-' : '') + Number(t.amount).toFixed(2).replace('.', ','),
                Number(t.refunded_amount ?? 0)
                    .toFixed(2)
                    .replace('.', ','),
                (t.type === 'expense' ? '-' : '') + net(t).toFixed(2).replace('.', ','),
            ]
                .map(csvEsc)
                .join(';'),
        );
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
    <GrosLayout title="Transakcie" subtitle="Príjmy a výdavky">
        <template #action>
            <AddButton label="Pridať transakciu" @click="openNew" />
        </template>

        <div class="gros-rise">
            <!-- Vyhľadávanie naprieč poznámkou, kategóriou, účtom, dátumom aj sumou -->
            <div style="position: relative; margin-bottom: 12px">
                <svg
                    width="17"
                    height="17"
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="#b0b2bd"
                    stroke-width="2.3"
                    stroke-linecap="round"
                    style="position: absolute; left: 16px; top: 50%; transform: translateY(-50%); pointer-events: none"
                >
                    <circle cx="11" cy="11" r="7" />
                    <path d="m20 20-3.5-3.5" />
                </svg>
                <input
                    v-model="query"
                    type="search"
                    placeholder="Hľadaj podľa poznámky, kategórie, účtu, dátumu alebo sumy…"
                    style="
                        width: 100%;
                        background: #fff;
                        border: none;
                        border-radius: 15px;
                        padding: 14px 44px;
                        font-size: 14.5px;
                        font-weight: 600;
                        color: #20212e;
                        outline: none;
                        box-shadow: 0 2px 8px rgba(60, 55, 40, 0.05);
                    "
                    @keydown.esc="query = ''"
                />
                <button
                    v-if="searching"
                    type="button"
                    style="
                        position: absolute;
                        right: 12px;
                        top: 50%;
                        transform: translateY(-50%);
                        width: 26px;
                        height: 26px;
                        border-radius: 9px;
                        background: #f1efe8;
                        color: #6a6c7a;
                        display: flex;
                        align-items: center;
                        justify-content: center;
                    "
                    title="Zrušiť hľadanie"
                    @click="query = ''"
                >
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round">
                        <path d="M18 6 6 18M6 6l12 12" />
                    </svg>
                </button>
            </div>

            <div
                v-if="searching"
                style="
                    display: flex;
                    align-items: center;
                    gap: 10px;
                    flex-wrap: wrap;
                    background: #eef6ff;
                    border-radius: 13px;
                    padding: 11px 15px;
                    margin-bottom: 12px;
                    font-size: 12.5px;
                    font-weight: 600;
                    color: #2a6ebd;
                "
            >
                <span>
                    <strong>{{ filtered.length }}</strong>
                    {{ filtered.length === 1 ? 'nájdená transakcia' : filtered.length < 5 ? 'nájdené transakcie' : 'nájdených transakcií' }} v období
                    {{ period.label.toLowerCase() }}
                </span>
                <button
                    v-if="period.key !== 'all'"
                    type="button"
                    style="margin-left: auto; font-weight: 800; text-decoration: underline; color: #2a6ebd"
                    @click="searchEverywhere"
                >
                    Hľadať v celom období →
                </button>
            </div>

            <div style="display: flex; align-items: center; justify-content: space-between; gap: 10px; margin-bottom: 14px; flex-wrap: wrap">
                <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap">
                    <button type="button" :style="filterStyle('all')" @click="filter = 'all'">Všetko</button>
                    <button type="button" :style="filterStyle('income')" @click="filter = 'income'">Príjmy</button>
                    <button type="button" :style="filterStyle('expense')" @click="filter = 'expense'">Výdavky</button>
                    <button type="button" :style="filterStyle('transfer')" @click="filter = 'transfer'">Prevody</button>
                </div>
                <div style="display: flex; align-items: center; gap: 8px">
                    <button
                        type="button"
                        style="
                            display: flex;
                            align-items: center;
                            gap: 7px;
                            font-weight: 700;
                            font-size: 13px;
                            padding: 9px 14px;
                            border-radius: 12px;
                            box-shadow: 0 2px 8px rgba(60, 55, 40, 0.06);
                            white-space: nowrap;
                        "
                        :style="selecting ? { background: primary, color: '#fff' } : { background: '#fff', color: '#20212e' }"
                        title="Vybrať viac výdavkov a priradiť ich k udalosti (napr. dovolenke)"
                        @click="toggleSelecting"
                    >
                        <svg
                            width="15"
                            height="15"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="2.2"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                        >
                            <rect x="3" y="3" width="18" height="18" rx="4" />
                            <path d="M8 12l3 3 5-6" />
                        </svg>
                        {{ selecting ? 'Zrušiť výber' : 'Vybrať' }}
                    </button>
                    <button
                        type="button"
                        style="
                            display: flex;
                            align-items: center;
                            gap: 7px;
                            background: #fff;
                            color: #20212e;
                            font-weight: 700;
                            font-size: 13px;
                            padding: 9px 14px;
                            border-radius: 12px;
                            box-shadow: 0 2px 8px rgba(60, 55, 40, 0.06);
                            white-space: nowrap;
                        "
                        @click="exportCsv"
                    >
                        <svg
                            width="15"
                            height="15"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="2.2"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                        >
                            <path d="M12 3v12M8 11l4 4 4-4" />
                            <path d="M4 17v2a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-2" />
                        </svg>
                        Export CSV
                    </button>
                </div>
            </div>

            <div
                style="background: #fff; border-radius: 16px; padding: 12px 14px; box-shadow: 0 4px 18px rgba(60, 55, 40, 0.05); margin-bottom: 16px"
            >
                <PeriodSelector :period="period" :data-range="dataRange" path="/transactions" />
            </div>

            <div style="display: flex; align-items: center; justify-content: space-between; gap: 12px; margin: 0 4px 12px; flex-wrap: wrap">
                <div style="font-size: 13px; font-weight: 600; color: #6a6c7a">
                    {{ filtered.length }} transakcií · {{ period.label }}
                    <span v-if="excludedCount" style="color: #a06a1e">· {{ excludedCount }} mimo analýzy</span>
                    <span v-if="refundedSum" style="color: #2ba35a">· {{ eur(refundedSum) }} vrátené</span>
                </div>
                <div style="display: flex; align-items: center; gap: 16px">
                    <span style="font-size: 13px; font-weight: 700; color: #2ba35a">+ {{ eur(inSum) }}</span>
                    <span v-if="investedSum" style="font-size: 13px; font-weight: 700; color: #5b6ee1" title="Do portfólia — nie je to minuté"
                        >↗ {{ eur(investedSum) }}</span
                    >
                    <span style="font-size: 13px; font-weight: 700; color: #e8544e" :title="expenseTitle">− {{ eur(outSum) }}</span>
                </div>
            </div>

            <!-- Hromadné priradenie k udalosti -->
            <div
                v-if="selecting"
                style="
                    position: sticky;
                    top: 8px;
                    z-index: 30;
                    display: flex;
                    align-items: center;
                    gap: 10px;
                    flex-wrap: wrap;
                    background: #20212e;
                    color: #fff;
                    border-radius: 16px;
                    padding: 12px 14px;
                    margin-bottom: 12px;
                    box-shadow: 0 12px 30px rgba(20, 18, 30, 0.25);
                "
            >
                <button type="button" style="font-size: 12.5px; font-weight: 700; text-decoration: underline; color: #d7d4c8" @click="toggleAll">
                    {{ allSelected ? 'Zrušiť všetky' : 'Vybrať všetky výdavky' }}
                </button>
                <span style="font-size: 13px; font-weight: 700">{{ selected.size }} vybraných · {{ eur(selectedSum) }}</span>
                <span style="flex: 1"></span>
                <template v-if="events.length">
                    <select
                        v-model="bulkEventId"
                        style="
                            background: #33354a;
                            color: #fff;
                            border: none;
                            border-radius: 10px;
                            padding: 8px 10px;
                            font-size: 13px;
                            font-weight: 700;
                        "
                    >
                        <option v-for="e in events" :key="e.id" :value="e.id">{{ (e.icon ? e.icon + ' ' : '') + e.name }}</option>
                    </select>
                    <button
                        type="button"
                        style="font-size: 13px; font-weight: 800; padding: 8px 13px; border-radius: 10px; color: #fff"
                        :style="{ background: primary, opacity: selected.size ? 1 : 0.5 }"
                        :disabled="!selected.size"
                        @click="applyEvent(bulkEventId)"
                    >
                        Priradiť
                    </button>
                    <button
                        type="button"
                        style="font-size: 13px; font-weight: 700; padding: 8px 12px; border-radius: 10px; background: #33354a; color: #d7d4c8"
                        :style="{ opacity: selected.size ? 1 : 0.5 }"
                        :disabled="!selected.size"
                        title="Vrátiť medzi bežné výdavky"
                        @click="applyEvent(null)"
                    >
                        Vybrať z udalosti
                    </button>
                </template>
                <Link
                    v-else
                    href="/events"
                    style="font-size: 13px; font-weight: 800; padding: 8px 13px; border-radius: 10px; color: #fff"
                    :style="{ background: primary }"
                >
                    Najprv vytvor udalosť →
                </Link>
            </div>

            <div style="background: #fff; border-radius: 20px; padding: 8px; box-shadow: 0 4px 18px rgba(60, 55, 40, 0.05)">
                <div
                    v-for="t in filtered"
                    :key="t.id"
                    style="display: flex; align-items: center; gap: 13px; padding: 13px 14px; border-radius: 14px; cursor: pointer"
                    :style="{
                        opacity: t.excluded_from_analytics || (selecting && !selectable(t)) ? 0.5 : 1,
                        background: selected.has(t.id) ? hexToRgba(primary, 0.08) : 'transparent',
                    }"
                    @click="onRowClick(t)"
                >
                    <span
                        v-if="selecting"
                        style="
                            width: 22px;
                            height: 22px;
                            border-radius: 7px;
                            flex-shrink: 0;
                            display: flex;
                            align-items: center;
                            justify-content: center;
                            border: 1.5px solid #d7d4c8;
                        "
                        :style="{
                            background: selected.has(t.id) ? primary : '#fff',
                            borderColor: selected.has(t.id) ? primary : '#d7d4c8',
                            visibility: selectable(t) ? 'visible' : 'hidden',
                        }"
                    >
                        <svg
                            v-if="selected.has(t.id)"
                            width="13"
                            height="13"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="#fff"
                            stroke-width="3.2"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                        >
                            <path d="M4 12l5 5L20 6" />
                        </svg>
                    </span>
                    <!-- Prevod -->
                    <template v-if="t.type === 'transfer'">
                        <span
                            style="
                                width: 42px;
                                height: 42px;
                                border-radius: 13px;
                                display: flex;
                                align-items: center;
                                justify-content: center;
                                flex-shrink: 0;
                                background: #eef1f6;
                                color: #64748b;
                            "
                        >
                            <svg
                                width="20"
                                height="20"
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="2.2"
                                stroke-linecap="round"
                                stroke-linejoin="round"
                            >
                                <path d="M7 8h13l-3-3M17 16H4l3 3" />
                            </svg>
                        </span>
                        <div style="flex: 1; min-width: 0">
                            <div style="font-size: 14.5px; font-weight: 700">{{ t.note || 'Prevod' }}</div>
                            <div style="font-size: 12px; color: #9a9cab; font-weight: 500">{{ transferPath(t) }} · {{ formatDate(t.date) }}</div>
                        </div>
                        <div style="font-size: 15px; font-weight: 800; white-space: nowrap; color: #64748b">{{ eur(Number(t.amount)) }}</div>
                    </template>
                    <!-- Príjem / výdavok -->
                    <template v-else>
                        <span
                            style="
                                width: 42px;
                                height: 42px;
                                border-radius: 13px;
                                display: flex;
                                align-items: center;
                                justify-content: center;
                                font-weight: 800;
                                font-size: 16px;
                                flex-shrink: 0;
                            "
                            :style="{ background: hexToRgba(catColor(iconCategory(t)), 0.14), color: catColor(iconCategory(t)) }"
                            >{{ catGlyph(iconCategory(t)) }}</span
                        >
                        <div style="flex: 1; min-width: 0">
                            <div style="display: flex; align-items: center; gap: 7px; flex-wrap: wrap">
                                <span style="font-size: 14.5px; font-weight: 700">{{ rowTitle(t) }}</span>
                                <TxnTags
                                    :event-id="t.event_id"
                                    :source="t.source"
                                    :excluded="t.excluded_from_analytics"
                                    :reason="t.exclusion_reason"
                                    :is-refund="!!t.refund_for_id"
                                    :refunded-amount="Number(t.refunded_amount ?? 0)"
                                    :amount="Number(t.amount)"
                                />
                            </div>
                            <div style="font-size: 12px; color: #9a9cab; font-weight: 500">
                                <template v-if="t.refund_for_id">
                                    Vrátenie k nákupu
                                    <button
                                        v-if="t.refund_for"
                                        type="button"
                                        style="font-weight: 700; color: #61637a; text-decoration: underline; text-underline-offset: 2px"
                                        title="Zobraziť nákup, ku ktorému vrátenie patrí"
                                        @click.stop="showPurchase(t)"
                                    >
                                        {{ purchaseName(t) }}</button
                                    ><template v-if="t.refund_for">
                                        ({{ eur(Number(t.refund_for.amount)) }}, {{ formatDate(t.refund_for.date) }})</template
                                    >
                                </template>
                                <template v-else>{{ catName(t.category_id) }}</template>
                                · {{ t.account?.name ?? '—' }} · {{ formatDate(t.date) }}
                            </div>
                            <div
                                v-if="Number(t.refunded_amount ?? 0) > 0"
                                style="font-size: 11.5px; color: #2ba35a; font-weight: 600; margin-top: 2px"
                            >
                                Vrátené {{ eur(Number(t.refunded_amount)) }} · reálne stálo {{ eur(net(t)) }}
                            </div>
                            <div
                                v-if="t.excluded_from_analytics && t.exclusion_reason"
                                style="font-size: 11.5px; color: #a06a1e; font-weight: 600; margin-top: 2px"
                            >
                                Dôvod: {{ t.exclusion_reason }}
                            </div>
                        </div>
                        <div style="white-space: nowrap; text-align: right">
                            <div style="font-size: 15px; font-weight: 800" :style="{ color: t.type === 'income' ? '#2ba35a' : '#e8544e' }">
                                {{ t.type === 'income' ? '+ ' : '− ' }}{{ eur(net(t)) }}
                            </div>
                            <div
                                v-if="Number(t.refunded_amount ?? 0) > 0"
                                style="font-size: 11.5px; font-weight: 600; color: #b0b2bd; text-decoration: line-through"
                            >
                                {{ eur(Number(t.amount)) }}
                            </div>
                        </div>
                        <a
                            v-if="t.refund_for_id && t.receipt && !selecting"
                            :href="`/receipts/${t.receipt.id}/file`"
                            target="_blank"
                            rel="noopener"
                            style="
                                width: 32px;
                                height: 32px;
                                border-radius: 10px;
                                display: flex;
                                align-items: center;
                                justify-content: center;
                                flex-shrink: 0;
                            "
                            :style="{ color: primary }"
                            title="Otvoriť dobropis"
                            @click.stop
                        >
                            <svg
                                width="16"
                                height="16"
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="2.2"
                                stroke-linecap="round"
                                stroke-linejoin="round"
                            >
                                <path d="M5 3v18l2.5-1.5L10 21l2-1.5 2 1.5 2.5-1.5L19 21V3l-2.5 1.5L14 3l-2 1.5L10 3 7.5 4.5z" />
                                <path d="M9 9h6M9 13h6" />
                            </svg>
                        </a>
                        <button
                            v-if="t.type === 'expense' && !t.refund_for_id && !selecting && wantsReceipt(t)"
                            type="button"
                            style="
                                width: 32px;
                                height: 32px;
                                border-radius: 10px;
                                background: transparent;
                                display: flex;
                                align-items: center;
                                justify-content: center;
                                flex-shrink: 0;
                            "
                            :style="{ color: !t.receipt ? '#c4c2ba' : t.receipt.status === 'ok' ? primary : '#e0a33d' }"
                            :title="t.receipt ? 'Bloček a položky nákupu' : 'Priložiť bloček'"
                            @click.stop="receiptTxnId = t.id"
                        >
                            <svg
                                width="16"
                                height="16"
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="2.2"
                                stroke-linecap="round"
                                stroke-linejoin="round"
                            >
                                <path d="M5 3v18l2.5-1.5L10 21l2-1.5 2 1.5 2.5-1.5L19 21V3l-2.5 1.5L14 3l-2 1.5L10 3 7.5 4.5z" />
                                <path d="M9 9h6M9 13h6" />
                            </svg>
                        </button>
                        <button
                            v-if="t.type === 'expense' && !selecting"
                            type="button"
                            style="
                                width: 32px;
                                height: 32px;
                                border-radius: 10px;
                                background: transparent;
                                display: flex;
                                align-items: center;
                                justify-content: center;
                                flex-shrink: 0;
                            "
                            :style="{ color: Number(t.refunded_amount ?? 0) > 0 ? '#2ba35a' : '#c4c2ba' }"
                            title="Vrátenie peňazí"
                            @click.stop="refundTxnId = t.id"
                        >
                            <svg
                                width="16"
                                height="16"
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="2.2"
                                stroke-linecap="round"
                                stroke-linejoin="round"
                            >
                                <path d="M3 12a9 9 0 1 0 3-6.7L3 8" />
                                <path d="M3 3v5h5" />
                            </svg>
                        </button>
                        <button
                            v-if="!selecting"
                            type="button"
                            style="
                                width: 32px;
                                height: 32px;
                                border-radius: 10px;
                                background: transparent;
                                display: flex;
                                align-items: center;
                                justify-content: center;
                                flex-shrink: 0;
                            "
                            :style="{ color: t.excluded_from_analytics ? '#e0a33d' : '#c4c2ba' }"
                            :title="t.excluded_from_analytics ? 'Vrátiť do analýzy' : 'Vylúčiť z analýzy'"
                            @click.stop="toggleExclusion(t)"
                        >
                            <svg
                                v-if="t.excluded_from_analytics"
                                width="16"
                                height="16"
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="2.2"
                                stroke-linecap="round"
                                stroke-linejoin="round"
                            >
                                <path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7-10-7-10-7z" />
                                <circle cx="12" cy="12" r="3" />
                                <path d="M3 3l18 18" />
                            </svg>
                            <svg
                                v-else
                                width="16"
                                height="16"
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="2.2"
                                stroke-linecap="round"
                                stroke-linejoin="round"
                            >
                                <path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7-10-7-10-7z" />
                                <circle cx="12" cy="12" r="3" />
                            </svg>
                        </button>
                    </template>
                    <button
                        v-if="!selecting"
                        type="button"
                        style="
                            width: 32px;
                            height: 32px;
                            border-radius: 10px;
                            background: transparent;
                            color: #c4c2ba;
                            display: flex;
                            align-items: center;
                            justify-content: center;
                            flex-shrink: 0;
                        "
                        title="Zmazať"
                        @click.stop="del(t)"
                    >
                        <svg
                            width="15"
                            height="15"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="2.2"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                        >
                            <path d="M3 6h18M8 6V4h8v2M6 6l1 14h10l1-14" />
                        </svg>
                    </button>
                </div>
                <div
                    v-if="!filtered.length"
                    style="padding: 40px 16px; text-align: center; color: #b0b2bd; font-weight: 600; font-size: 14px; line-height: 1.6"
                >
                    <template v-if="searching">
                        Pre „{{ query }}" sa nič nenašlo.
                        <template v-if="period.key !== 'all'">
                            <br />
                            <button
                                type="button"
                                style="color: #2a6ebd; font-weight: 700; text-decoration: underline; margin-top: 6px"
                                @click="searchEverywhere"
                            >
                                Skús hľadať v celom období
                            </button>
                        </template>
                    </template>
                    <template v-else>Žiadne transakcie v tomto období</template>
                </div>
            </div>
        </div>

        <TransactionModal v-if="showModal" :accounts="accounts" :transaction="editTxn" @close="showModal = false" />
        <ExclusionModal v-if="excludeTxn" :transaction-id="excludeTxn.id" :reason="excludeTxn.exclusion_reason" @close="excludeTxn = null" />
        <ReceiptModal
            v-if="receiptTxn"
            :transaction="receiptTxn"
            :item-categories="itemCategories"
            :item-category-groups="itemCategoryGroups"
            @close="receiptTxnId = null"
        />
        <RefundModal
            v-if="refundTxn"
            :transaction="refundTxn"
            :accounts="accounts"
            :candidates="transactions"
            @close="refundTxnId = null"
            @receipt="openReceiptFromRefund"
        />
    </GrosLayout>
</template>
