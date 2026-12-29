<script setup lang="ts">
// Zoznam transakcií po dňoch aj so všetkým, čo sa dá s riadkom urobiť: doklad,
// rozdelenie, vrátenie peňazí, vylúčenie z analýzy, úprava a zmazanie.
import ConfirmDelete from '@/components/gros/ConfirmDelete.vue';
import ExclusionModal from '@/components/gros/ExclusionModal.vue';
import LedgerDays from '@/components/gros/LedgerDays.vue';
import ReceiptModal from '@/components/gros/ReceiptModal.vue';
import RefundModal from '@/components/gros/RefundModal.vue';
import SplitParts from '@/components/gros/SplitParts.vue';
import TransactionModal from '@/components/gros/TransactionModal.vue';
import TxnTags from '@/components/gros/TxnTags.vue';
import { useGros } from '@/composables/useGros';
import { effectOn, net, pieces, selectable, splittable, transferPath, type Txn } from '@/lib/txn';
import { router } from '@inertiajs/vue3';
import { ArrowLeftRight, Check, Ellipsis, Eye, EyeOff, ReceiptText, RotateCcw, Split } from 'lucide-vue-next';
import { computed, ref } from 'vue';

const props = defineProps<{
    /** Riadky, ktoré sa majú ukázať. */
    items: Txn[];
    /** Všetky načítané transakcie: hľadá sa v nich nákup k vráteniu aj príjmy na spárovanie. */
    all: Txn[];
    total?: (list: Txn[]) => string | null;
    /** Čo zoznam ukazuje (obdobie, filter); po zmene sa kreslí znova od začiatku. */
    scope?: string;
    /** Pohľad jedného účtu: suma je zmena jeho zostatku, nie cena nákupu. */
    accountId?: number;
    accounts: { id: number; name: string }[];
    receiptlessCategoryIds: number[];
    itemCategories: Record<string, string>;
    itemCategoryGroups: { label: string; options: { key: string; label: string }[] }[];
    /** Hromadný výber: klik na riadok ho označí namiesto otvorenia. */
    selecting?: boolean;
    selected?: Set<number>;
}>();
const emit = defineEmits<{ toggle: [t: Txn] }>();

const { eur, catName, catColor, catGlyph, formatDate, inkOf, tintOf } = useGros();

/** Na mobile sa akcie riadku rozbalia pod ním. */
const openRow = ref<number | null>(null);

// ── Okno transakcie ─────────────────────────────────────────────────────
const showModal = ref(false);
const editTxn = ref<Txn | null>(null);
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
defineExpose({ openNew });

function onRowClick(t: Txn) {
    if (props.selecting) emit('toggle', t);
    else editRow(t);
}

/** Doklad sa nečaká (investície, lízing…) — ikona bločku sa ukáže, len keď doklad naozaj je. */
const receiptlessIds = computed(() => new Set(props.receiptlessCategoryIds));
const wantsReceipt = (t: Txn) => !!t.receipt || t.category_id === null || !receiptlessIds.value.has(t.category_id);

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
    if (t.type === 'transfer') return t.note || 'Prevod';
    if (t.refund_for_id) return t.note || `Vrátenie: ${purchaseName(t)}`;
    return t.note || catName(t.category_id);
}
function rowSub(t: Txn): string {
    if (t.type === 'transfer') {
        if (!props.accountId) return transferPath(t);
        return t.account_id === props.accountId ? `Na účet ${t.to_account?.name ?? '—'}` : `Z účtu ${t.account?.name ?? '—'}`;
    }
    const category = t.note && !t.parts ? catName(t.category_id) : '';
    const account = props.accountId || props.accounts.length < 2 ? '' : (t.account?.name ?? '—');
    return [category, account].filter(Boolean).join(' · ');
}

/**
 * Ukáže nákup, ku ktorému vrátenie patrí: ak je v zozname, otvorí jeho okno
 * vrátení (nákup, čo sa vrátilo, čo reálne stál), inak prejde na jeho mesiac.
 */
function showPurchase(t: Txn) {
    const purchase = t.refund_for;
    if (!purchase) return;
    const row = props.all.find((x) => pieces(x).some((p) => p.id === purchase.id));
    if (row) {
        openRefund(row, row.parts ? purchase.id : null);
    } else {
        router.get('/transactions', { period: 'month', ref: purchase.date.slice(0, 7) }, { preserveScroll: true });
    }
}

// Držíme id, nie objekt — po rozpárovaní vrátenia či nahratí bločku sa okno
// prekreslí z čerstvých props
const refundTxnId = ref<number | null>(null);
const refundTxn = computed(() => props.all.find((t) => t.id === refundTxnId.value) ?? null);
/** Pri rozdelenej platbe: ktorej časti sa vrátenie týka. */
const refundPartId = ref<number | null>(null);
function openRefund(t: Txn, partId: number | null = null) {
    refundTxnId.value = t.id;
    refundPartId.value = partId;
}

const receiptTxnId = ref<number | null>(null);
const receiptTxn = computed(() => props.all.find((t) => t.id === receiptTxnId.value) ?? null);
/** Z okna vrátení na doklad toho istého nákupu — ručné označenie vrátených položiek. */
function openReceiptFromRefund() {
    receiptTxnId.value = refundTxnId.value;
    refundTxnId.value = null;
}
function splitFromReceipt(t: Txn) {
    receiptTxnId.value = null;
    editRow(t, true);
}

/** Zaškrtnutie „vylúčiť" otvorí okienko s dôvodom; odškrtnutie vráti transakciu do analýzy hneď. */
const excludeTxn = ref<Txn | null>(null);
function toggleExclusion(t: Txn) {
    if (t.excluded_from_analytics) {
        router.patch(`/transactions/${t.id}/exclusion`, { excluded_from_analytics: false }, { preserveScroll: true });
    } else {
        excludeTxn.value = t;
    }
}

function del(t: Txn) {
    router.delete(`/transactions/${t.id}`, { preserveScroll: true });
}
</script>

<template>
    <LedgerDays v-slot="{ item: t }" :items="items" :total="total" :scope="scope">
        <div
            class="g-row click"
            :class="{
                faded: (t.excluded_from_analytics && !accountId) || (selecting && !selectable(t)),
                picked: selected?.has(t.id),
                open: openRow === t.id,
            }"
            tabindex="0"
            role="button"
            :aria-label="`${rowTitle(t)}, ${eur(accountId ? Number(t.amount) : net(t))}, upraviť`"
            @click="onRowClick(t)"
            @keydown.enter.self="onRowClick(t)"
        >
            <span v-if="selecting" class="check" :class="{ on: selected?.has(t.id) }" :style="{ visibility: selectable(t) ? 'visible' : 'hidden' }">
                <Check v-if="selected?.has(t.id)" :size="14" :stroke-width="3.2" />
            </span>

            <span v-if="t.parts" class="g-avatar" style="background: var(--g-track); color: var(--g-ink-2)">
                <Split :size="18" :stroke-width="2.1" />
            </span>
            <span v-else-if="t.type === 'transfer'" class="g-avatar" style="background: var(--g-track); color: var(--g-ink-2)">
                <ArrowLeftRight :size="18" :stroke-width="2.1" />
            </span>
            <span v-else class="g-avatar" :style="{ background: tintOf(catColor(iconCategory(t))), color: inkOf(catColor(iconCategory(t))) }">{{
                catGlyph(iconCategory(t))
            }}</span>

            <div class="grow">
                <div class="title">
                    <span class="name">{{ rowTitle(t) }}</span>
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
                <div v-if="t.refund_for_id" class="sub">
                    Vrátenie k nákupu
                    <template v-if="t.refund_for">
                        <button type="button" class="g-textlink" title="Zobraziť nákup, ku ktorému vrátenie patrí" @click.stop="showPurchase(t)">
                            {{ purchaseName(t) }}
                        </button>
                        ({{ eur(Number(t.refund_for.amount)) }}, {{ formatDate(t.refund_for.date) }})
                    </template>
                </div>
                <div v-else-if="rowSub(t)" class="sub">{{ rowSub(t) }}</div>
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

            <div v-if="accountId" class="sum" :class="{ 'g-good': effectOn(t, accountId) > 0 }">
                {{ effectOn(t, accountId) > 0 ? '+' : '−' }}{{ eur(effectOn(t, accountId)) }}
            </div>
            <div v-else class="sum" :class="{ 'g-good': t.type === 'income', muted: t.type === 'transfer' }">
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

    <TransactionModal
        v-if="showModal"
        :accounts="accounts"
        :preset-account-id="accountId"
        :transaction="editTxn"
        :split="splitOnOpen"
        @close="showModal = false"
    />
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
        :candidates="all"
        @close="refundTxnId = null"
        @receipt="openReceiptFromRefund"
    />
</template>

<style scoped>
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
}
</style>
