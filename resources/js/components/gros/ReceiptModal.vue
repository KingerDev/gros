<script setup lang="ts">
import ConfirmDelete from '@/components/gros/ConfirmDelete.vue';
import Modal from '@/components/gros/Modal.vue';
import { useGros } from '@/composables/useGros';
import { suggestReturn } from '@/lib/returnSuggestion';
import { partsLabel, type TxnPart } from '@/lib/split';
import { router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

interface ReceiptItem {
    id: number;
    raw_name: string;
    name: string;
    category: string;
    kind: 'item' | 'deposit' | 'discount';
    quantity: number | string;
    /** Koľko kusov sa vrátilo do obchodu (značí sa ručne). */
    returned_quantity: number | string;
    unit: string | null;
    unit_price: number | string;
    discount: number | string;
    total: number | string;
}
interface Receipt {
    id: number;
    status: 'ok' | 'mismatch' | 'failed';
    error: string | null;
    merchant: string | null;
    issued_at: string | null;
    total: number | string | null;
    original_name: string | null;
    /** Doklad je fotka (uložená ako JPEG), nie PDF. */
    is_image: boolean;
    items: ReceiptItem[];
}
interface Txn {
    id: number;
    category_id: number | null;
    amount: number | string;
    date: string;
    note: string | null;
    refunded_amount?: number | string;
    parts?: TxnPart[];
    receipt?: Receipt | null;
}

const props = defineProps<{
    transaction: Txn;
    /** Názvy kategórií položiek (kľúč → názov), vrátane starých, do ktorých sa už nezaraďuje. */
    itemCategories: Record<string, string>;
    /** Kategórie na výber, zoskupené; prvá skupina sú vlastné (navrhnuté AI), ak nejaké sú. */
    itemCategoryGroups: { label: string; options: { key: string; label: string }[] }[];
    /** Platba sa dá rozdeliť na viac kategórií. */
    splittable?: boolean;
}>();
const emit = defineEmits<{ close: []; split: [] }>();

const { eur, eurS, num, catName, formatDate } = useGros();

const receipt = computed(() => props.transaction.receipt ?? null);
const items = computed(() => receipt.value?.items ?? []);
const itemsSum = computed(() => items.value.reduce((s, i) => s + Number(i.total), 0));

/** Suma na bločku sa líši od zapísanej transakcie (napr. platba stravnými lístkami, preklep). */
const amountDiffers = computed(
    () => receipt.value?.total != null && Math.abs(Number(receipt.value.total) - Number(props.transaction.amount)) > 0.005,
);

// ── Vrátené položky ─────────────────────────────────────────────────────
const returnedOf = (i: ReceiptItem) => Number(i.returned_quantity ?? 0);
const fullyReturned = (i: ReceiptItem) => returnedOf(i) > 0 && returnedOf(i) >= Number(i.quantity) - 0.0005;
/** Časť sumy položky pripadajúca na vrátené kusy. */
const returnedValue = (i: ReceiptItem) => (Number(i.quantity) > 0 ? (Number(i.total) * returnedOf(i)) / Number(i.quantity) : 0);
/** Kusy sa dajú vracať po jednom len pri celom počte nad 1 — inak je to všetko alebo nič. */
const countable = (i: ReceiptItem) => Number.isInteger(Number(i.quantity)) && Number(i.quantity) > 1;

const refunded = computed(() => Number(props.transaction.refunded_amount ?? 0));
const returnedSum = computed(() => items.value.reduce((s, i) => s + returnedValue(i), 0));
const returnDiff = computed(() => refunded.value - returnedSum.value);

/** Keď vrátená suma sedí na ceny položiek jediným spôsobom, ponúkne sa označenie na jedno kliknutie. */
const suggestion = computed(() => {
    const s = returnDiff.value > 0.011 ? suggestReturn(items.value, returnDiff.value) : null;
    return s && !s.ambiguous ? s : null;
});

function applySuggestion() {
    if (!receipt.value || !suggestion.value) return;
    router.patch(
        `/receipts/${receipt.value.id}/returned`,
        { items: suggestion.value.picks.map((p) => ({ id: p.id, returned_quantity: p.returned_quantity })) },
        { preserveScroll: true },
    );
}

function setReturned(item: ReceiptItem, quantity: number) {
    const value = Math.min(Math.max(quantity, 0), Number(item.quantity));
    if (value === returnedOf(item)) return;
    router.patch(`/receipt-items/${item.id}/returned`, { returned_quantity: value }, { preserveScroll: true });
}

const selectable = computed(() => new Set(props.itemCategoryGroups.flatMap((g) => g.options.map((o) => o.key))));
/** Kategóriu navrhol model, lebo sa nehodila žiadna zabudovaná. */
const proposed = (i: ReceiptItem) => i.category.startsWith('x_');

const form = useForm<{ file: File | null }>({ file: null });
const fileInput = ref<HTMLInputElement | null>(null);
const busy = ref(false);

function pick() {
    fileInput.value?.click();
}

function onFile(e: Event) {
    const file = (e.target as HTMLInputElement).files?.[0] ?? null;
    if (!file) return;
    form.file = file;
    form.post(`/transactions/${props.transaction.id}/receipt`, {
        preserveScroll: true,
        forceFormData: true,
        onFinish: () => {
            form.reset();
            if (fileInput.value) fileInput.value.value = '';
        },
    });
}

function reprocess() {
    if (!receipt.value) return;
    busy.value = true;
    router.post(`/receipts/${receipt.value.id}/reprocess`, {}, { preserveScroll: true, onFinish: () => (busy.value = false) });
}

function remove() {
    if (!receipt.value) return;
    router.delete(`/receipts/${receipt.value.id}`, { preserveScroll: true });
}

function saveItem(item: ReceiptItem, patch: Partial<Pick<ReceiptItem, 'name' | 'category'>>) {
    const name = (patch.name ?? item.name).trim();
    const category = patch.category ?? item.category;
    if (!name || (name === item.name && category === item.category)) return;
    router.patch(`/receipt-items/${item.id}`, { name, category }, { preserveScroll: true });
}

function qty(i: ReceiptItem): string {
    const q = Number(i.quantity);
    return `${num(q, Number.isInteger(q) ? 0 : 3)} ${i.unit ?? 'ks'} × ${eur(Number(i.unit_price))}`;
}

const working = computed(() => form.processing || busy.value);
</script>

<template>
    <Modal title="Bloček" wide @close="emit('close')">
        <input ref="fileInput" type="file" accept="application/pdf,.pdf,image/jpeg,image/png,image/webp" hidden @change="onFile" />

        <div class="g-tile txn">
            <span>
                <b>{{ transaction.note || catName(transaction.category_id) }}</b>
                <small
                    >{{ transaction.parts ? partsLabel(transaction.parts.length) : catName(transaction.category_id) }},
                    {{ formatDate(transaction.date) }}</small
                >
            </span>
            <b>{{ eur(Number(transaction.amount)) }}</b>
        </div>

        <p v-if="form.errors.file" class="msg bad">{{ form.errors.file }}</p>

        <p v-if="working" class="g-note wait">Čítam bloček, môže to trvať pár sekúnd…</p>

        <template v-else-if="!receipt">
            <p class="text">
                Nahraj bloček alebo faktúru ako PDF (napríklad z appky eBločky) alebo ako fotku. Prečítajú sa z neho položky a uvidíš ich aj na
                stránke Položky.
            </p>
            <button type="button" class="gros-submit" @click="pick">Vybrať PDF alebo fotku</button>
        </template>

        <template v-else-if="receipt.status === 'failed'">
            <p class="msg bad">{{ receipt.error || 'Bloček sa nepodarilo prečítať.' }}</p>
            <div class="tools">
                <button type="button" class="g-btn primary" @click="reprocess">Skúsiť znova</button>
                <button type="button" class="g-btn" @click="pick">Nahrať iný súbor</button>
                <ConfirmDelete label="Odstrániť bloček" question="Odstrániť?" @confirm="remove" />
            </div>
        </template>

        <template v-else>
            <div class="g-head" style="margin-top: 20px">
                <h2>{{ receipt.merchant || 'Doklad' }}</h2>
                <b class="total">{{ receipt.total != null ? eur(Number(receipt.total)) : '—' }}</b>
            </div>
            <p class="g-note">
                <template v-if="receipt.issued_at"
                    >{{ formatDate(receipt.issued_at.slice(0, 10)) }} o {{ receipt.issued_at.slice(11, 16) }},
                </template>
                {{ items.length }} {{ items.length === 1 ? 'riadok' : items.length > 1 && items.length < 5 ? 'riadky' : 'riadkov' }}
            </p>

            <p v-if="receipt.status === 'mismatch'" class="msg warn">
                Súčet položiek ({{ eur(itemsSum) }}) nesedí so sumou dokladu. Skontroluj ich oproti dokladu alebo ho nechaj prečítať znova.
            </p>
            <p v-else-if="amountDiffers" class="msg warn">
                Na bločku je {{ eur(Number(receipt.total)) }}, transakcia má {{ eur(Number(transaction.amount)) }}.
            </p>

            <div v-if="refunded > 0 && returnedSum < 0.005" class="msg info">
                Z nákupu sa vrátilo {{ eur(refunded) }}. Označ, ktoré položky to boli, nech sa nerátajú v Položkách.
                <p v-if="suggestion" class="hint">
                    <span>
                        Sedí to na <b>{{ suggestion.picks.map((p) => `${p.units}× ${p.name}`).join(', ') }}</b>
                    </span>
                    <button type="button" class="g-btn" @click="applySuggestion">Označiť</button>
                </p>
            </div>
            <p v-else-if="returnedSum >= 0.005 && Math.abs(returnDiff) > 0.011" class="msg warn">
                Vrátené položky sú za {{ eur(returnedSum) }}, na transakcii je vrátených {{ eur(refunded) }}.
            </p>

            <div class="items">
                <div v-for="i in items" :key="i.id" class="item" :class="{ gone: fullyReturned(i) }">
                    <div class="line">
                        <input
                            :value="i.name"
                            type="text"
                            maxlength="191"
                            aria-label="Názov položky"
                            :title="`Na bločku: ${i.raw_name}`"
                            @change="saveItem(i, { name: ($event.target as HTMLInputElement).value })"
                            @keydown.enter="($event.target as HTMLInputElement).blur()"
                        />
                        <span class="sum">
                            {{ eurS(Number(i.total) - returnedValue(i)) }}
                            <s v-if="returnedOf(i) > 0">{{ eur(Number(i.total)) }}</s>
                        </span>
                    </div>
                    <div class="line meta">
                        <span>
                            {{ qty(i) }}<span v-if="Number(i.discount) > 0" class="g-good">, zľava {{ eur(Number(i.discount)) }}</span>
                        </span>
                        <span v-if="i.kind !== 'item'" class="g-pill">{{ i.kind === 'deposit' ? 'záloha' : 'zľava' }}</span>
                        <span v-else class="pick">
                            <span v-if="proposed(i)" class="g-pill" title="Navrhla ju AI, lebo sa nehodila žiadna zo zoznamu">nová</span>
                            <select
                                :value="i.category"
                                aria-label="Kategória položky"
                                @change="saveItem(i, { category: ($event.target as HTMLSelectElement).value })"
                            >
                                <!-- stará široká kategória: ostáva vybraná, ale znova sa do nej zaradiť nedá -->
                                <option v-if="!selectable.has(i.category)" :value="i.category" disabled>
                                    {{ itemCategories[i.category] ?? i.category }}
                                </option>
                                <optgroup v-for="g in itemCategoryGroups" :key="g.label" :label="g.label">
                                    <option v-for="o in g.options" :key="o.key" :value="o.key">{{ o.label }}</option>
                                </optgroup>
                            </select>
                        </span>
                    </div>
                    <div v-if="i.kind === 'item'" class="line meta returned">
                        <template v-if="countable(i)">
                            <span :class="{ 'g-good': returnedOf(i) > 0 }">Vrátené {{ num(returnedOf(i)) }} z {{ num(Number(i.quantity)) }}</span>
                            <button type="button" :disabled="returnedOf(i) <= 0" aria-label="O kus menej" @click="setReturned(i, returnedOf(i) - 1)">
                                −
                            </button>
                            <button type="button" :disabled="fullyReturned(i)" aria-label="O kus viac" @click="setReturned(i, returnedOf(i) + 1)">
                                +
                            </button>
                        </template>
                        <button
                            v-else
                            type="button"
                            :class="{ on: fullyReturned(i) }"
                            @click="setReturned(i, fullyReturned(i) ? 0 : Number(i.quantity))"
                        >
                            {{ fullyReturned(i) ? 'Vrátené do obchodu' : 'Označiť ako vrátené' }}
                        </button>
                    </div>
                </div>
            </div>
            <p class="g-note" style="margin: 14px 0 18px">
                Oprava názvu či kategórie platí pre všetky rovnaké položky, aj na ďalších bločkoch. Vrátené kusy sa nerátajú v Položkách, sumu
                transakcie to nemení.
            </p>

            <div class="tools">
                <button v-if="splittable && items.length > 1" type="button" class="g-btn primary" @click="emit('split')">
                    {{ transaction.parts ? 'Upraviť rozdelenie' : 'Rozdeliť na kategórie' }}
                </button>
                <a :href="`/receipts/${receipt.id}/file`" target="_blank" rel="noopener" class="g-btn">
                    {{ receipt.is_image ? 'Otvoriť fotku' : 'Otvoriť PDF' }}
                </a>
                <button type="button" class="g-btn" @click="reprocess">Prečítať znova</button>
                <button type="button" class="g-btn" @click="pick">Nahradiť</button>
                <ConfirmDelete label="Odstrániť bloček" question="Odstrániť?" @confirm="remove" />
            </div>
        </template>
    </Modal>
</template>

<style scoped>
b {
    font-weight: 600;
}
.txn {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 14px;
}
small {
    display: block;
    font-size: 12.5px;
    font-weight: 400;
    color: var(--g-ink-3);
}
.text {
    margin: 18px 2px;
    line-height: 1.55;
    color: var(--g-ink-2);
}
.wait {
    padding: 34px 0;
    text-align: center;
}
.total {
    font-size: 17px;
    color: var(--g-ink);
}
.msg {
    margin-top: 12px;
    padding: 12px 14px;
    border-radius: 13px;
    font-size: 13.5px;
    line-height: 1.5;
}
.msg.bad {
    background: var(--g-bad-bg);
    color: var(--g-bad);
}
.msg.warn {
    background: var(--g-warn-bg);
    color: var(--g-warn);
}
.msg.info {
    background: var(--g-info-bg);
    color: var(--g-info);
}
.hint {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin-top: 8px;
}
.items {
    margin-top: 12px;
}
.item {
    padding: 11px 0;
    border-top: 1px solid var(--g-line);
}
.gone input {
    color: var(--g-ink-3);
    text-decoration: line-through;
}
.line {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
}
.line > input {
    flex: 1;
    min-width: 0;
    margin-left: -7px;
    padding: 3px 7px;
    border-radius: 8px;
    background: transparent;
    font-weight: 600;
    text-overflow: ellipsis;
}
.line > input:hover,
.line > input:focus {
    background: var(--g-raise);
}
.sum {
    font-weight: 600;
    white-space: nowrap;
    font-variant-numeric: tabular-nums;
}
s {
    margin-left: 5px;
    font-size: 12px;
    font-weight: 400;
    color: var(--g-ink-3);
}
.meta {
    margin-top: 5px;
    font-size: 12.5px;
    color: var(--g-ink-3);
}
.pick {
    display: flex;
    min-width: 0;
    align-items: center;
    gap: 6px;
}
select {
    max-width: 190px;
    padding: 5px 9px;
    border-radius: 9px;
    background: var(--g-track);
    font-size: 12.5px;
    font-weight: 600;
    color: var(--g-ink-2);
}
.returned {
    justify-content: flex-start;
    gap: 7px;
}
.returned button {
    min-width: 28px;
    height: 28px;
    padding: 0 9px;
    border-radius: 9px;
    background: var(--g-raise);
    font-weight: 600;
    color: var(--g-ink-2);
}
.returned button:disabled {
    opacity: 0.4;
}
.returned .on {
    background: var(--g-good-bg);
    color: var(--g-good);
}
.tools {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-top: 14px;
}
</style>
