<script setup lang="ts">
import Modal from '@/components/gros/Modal.vue';
import { useGros } from '@/composables/useGros';
import { suggestReturn } from '@/lib/returnSuggestion';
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
    receipt?: Receipt | null;
}

const props = defineProps<{
    transaction: Txn;
    /** Názvy kategórií položiek (kľúč → názov), vrátane starých, do ktorých sa už nezaraďuje. */
    itemCategories: Record<string, string>;
    /** Kategórie na výber, zoskupené; prvá skupina sú vlastné (navrhnuté AI), ak nejaké sú. */
    itemCategoryGroups: { label: string; options: { key: string; label: string }[] }[];
}>();
const emit = defineEmits<{ close: [] }>();

const { eur, eurS, num, primary, primarySoft, catName, formatDate } = useGros();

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
    <Modal title="Bloček" @close="emit('close')">
        <input ref="fileInput" type="file" accept="application/pdf,.pdf,image/jpeg,image/png,image/webp" style="display: none" @change="onFile" />

        <!-- Transakcia, ku ktorej bloček patrí -->
        <div style="padding: 14px; border-radius: 14px; background: #faf9f5; border: 1.5px solid #eceae2; margin-bottom: 16px">
            <div style="display: flex; align-items: baseline; justify-content: space-between; gap: 10px">
                <div style="font-size: 14.5px; font-weight: 700; color: #20212e">{{ transaction.note || catName(transaction.category_id) }}</div>
                <div style="font-size: 15px; font-weight: 800; white-space: nowrap">{{ eur(Number(transaction.amount)) }}</div>
            </div>
            <div style="font-size: 12px; color: #9a9cab; font-weight: 500; margin-top: 2px">
                {{ catName(transaction.category_id) }} · {{ formatDate(transaction.date) }}
            </div>
        </div>

        <div
            v-if="form.errors.file"
            style="
                padding: 12px 14px;
                border-radius: 12px;
                background: #fdeeed;
                color: #c0392b;
                font-size: 13px;
                font-weight: 600;
                margin-bottom: 14px;
            "
        >
            {{ form.errors.file }}
        </div>

        <div v-if="working" style="padding: 26px 14px; text-align: center; color: #61637a; font-weight: 700; font-size: 14px">
            Čítam bloček… môže to trvať pár sekúnd.
        </div>

        <!-- Bez bločku -->
        <template v-else-if="!receipt">
            <div
                style="
                    padding: 12px 14px;
                    background: #eef6ff;
                    border-radius: 12px;
                    font-size: 12.5px;
                    font-weight: 600;
                    color: #2a6ebd;
                    line-height: 1.5;
                    margin-bottom: 16px;
                "
            >
                Nahraj bloček alebo faktúru ako PDF (napr. export z appky eBločky) alebo ako fotku. Vyčítajú sa z neho položky nákupu a uvidíš ich v
                prehľade Položky.
            </div>
            <button
                type="button"
                style="width: 100%; color: #fff; font-weight: 800; font-size: 15px; padding: 15px; border-radius: 14px; margin-bottom: 10px"
                :style="{ background: primary, boxShadow: `0 10px 22px ${primarySoft}` }"
                @click="pick"
            >
                Vybrať PDF alebo fotku
            </button>
        </template>

        <!-- Čítanie zlyhalo -->
        <template v-else-if="receipt.status === 'failed'">
            <div
                style="
                    padding: 12px 14px;
                    border-radius: 12px;
                    background: #fdeeed;
                    color: #c0392b;
                    font-size: 13px;
                    font-weight: 600;
                    margin-bottom: 14px;
                    line-height: 1.5;
                "
            >
                {{ receipt.error || 'Bloček sa nepodarilo prečítať.' }}
            </div>
            <div style="display: flex; gap: 10px; margin-bottom: 10px">
                <button
                    type="button"
                    style="flex: 1; color: #fff; font-weight: 800; font-size: 14px; padding: 14px 10px; border-radius: 14px"
                    :style="{ background: primary }"
                    @click="reprocess"
                >
                    Skúsiť znova
                </button>
                <button
                    type="button"
                    style="flex: 1; font-weight: 800; font-size: 14px; padding: 14px 10px; border-radius: 14px; background: #f1efe8; color: #61637a"
                    @click="pick"
                >
                    Nahrať iný súbor
                </button>
            </div>
        </template>

        <!-- Prečítaný bloček -->
        <template v-else>
            <div style="display: flex; align-items: baseline; justify-content: space-between; gap: 10px; margin-bottom: 4px">
                <div style="font-size: 15px; font-weight: 800; color: #20212e">{{ receipt.merchant || 'Doklad' }}</div>
                <div style="font-size: 15px; font-weight: 800; white-space: nowrap">
                    {{ receipt.total != null ? eur(Number(receipt.total)) : '—' }}
                </div>
            </div>
            <div style="font-size: 12px; color: #9a9cab; font-weight: 500; margin-bottom: 12px">
                <template v-if="receipt.issued_at"
                    >{{ formatDate(receipt.issued_at.slice(0, 10)) }} · {{ receipt.issued_at.slice(11, 16) }} ·
                </template>
                {{ items.length }} {{ items.length === 1 ? 'riadok' : items.length < 5 ? 'riadky' : 'riadkov' }}
            </div>

            <div
                v-if="receipt.status === 'mismatch'"
                style="
                    padding: 11px 13px;
                    border-radius: 12px;
                    background: #fdf4e3;
                    color: #a06a1e;
                    font-size: 12.5px;
                    font-weight: 600;
                    margin-bottom: 12px;
                    line-height: 1.5;
                "
            >
                Súčet položiek ({{ eur(itemsSum) }}) nesedí so sumou dokladu. Položky skontroluj oproti dokladu alebo ho skús prečítať znova.
            </div>
            <div
                v-else-if="amountDiffers"
                style="
                    padding: 11px 13px;
                    border-radius: 12px;
                    background: #fdf4e3;
                    color: #a06a1e;
                    font-size: 12.5px;
                    font-weight: 600;
                    margin-bottom: 12px;
                    line-height: 1.5;
                "
            >
                Na bločku je {{ eur(Number(receipt.total)) }}, transakcia má {{ eur(Number(transaction.amount)) }}.
            </div>

            <!-- Vrátenie na transakcii vs. položky označené ako vrátené -->
            <div
                v-if="refunded > 0 && returnedSum < 0.005"
                style="
                    padding: 11px 13px;
                    border-radius: 12px;
                    background: #eef6ff;
                    color: #2a6ebd;
                    font-size: 12.5px;
                    font-weight: 600;
                    margin-bottom: 12px;
                    line-height: 1.5;
                "
            >
                Z nákupu sa vrátilo {{ eur(refunded) }} — označ, ktoré položky si vrátil, nech sa nerátajú v prehľade Položky.
                <div v-if="suggestion" style="margin-top: 8px">
                    Sedí to na: <strong>{{ suggestion.picks.map((p) => `${p.units}× ${p.name}`).join(', ') }}</strong>
                    <button
                        type="button"
                        style="
                            margin-left: 8px;
                            padding: 6px 11px;
                            border-radius: 9px;
                            background: #2a6ebd;
                            color: #fff;
                            font-size: 12px;
                            font-weight: 800;
                        "
                        @click="applySuggestion"
                    >
                        Označiť
                    </button>
                </div>
            </div>
            <div
                v-else-if="returnedSum >= 0.005 && Math.abs(returnDiff) > 0.011"
                style="
                    padding: 11px 13px;
                    border-radius: 12px;
                    background: #fdf4e3;
                    color: #a06a1e;
                    font-size: 12.5px;
                    font-weight: 600;
                    margin-bottom: 12px;
                    line-height: 1.5;
                "
            >
                Vrátené položky sú za {{ eur(returnedSum) }}, na transakcii je vrátených {{ eur(refunded) }}.
            </div>

            <div
                v-for="i in items"
                :key="i.id"
                style="padding: 10px 12px; border-radius: 12px; background: #faf9f5; border: 1.5px solid #eceae2; margin-bottom: 7px"
                :style="{ opacity: i.kind === 'item' ? 1 : 0.75 }"
            >
                <div style="display: flex; align-items: center; gap: 10px">
                    <input
                        :value="i.name"
                        type="text"
                        maxlength="191"
                        style="
                            flex: 1;
                            min-width: 0;
                            font-size: 13.5px;
                            font-weight: 700;
                            color: #20212e;
                            background: transparent;
                            border: none;
                            outline: none;
                            padding: 0;
                        "
                        :title="`Na bločku: ${i.raw_name}`"
                        @change="saveItem(i, { name: ($event.target as HTMLInputElement).value })"
                        @keydown.enter="($event.target as HTMLInputElement).blur()"
                    />
                    <div style="text-align: right; white-space: nowrap">
                        <div style="font-size: 14px; font-weight: 800" :style="{ color: Number(i.total) < 0 ? '#2ba35a' : '#20212e' }">
                            {{ eurS(Number(i.total) - returnedValue(i)) }}
                        </div>
                        <div v-if="returnedOf(i) > 0" style="font-size: 11.5px; font-weight: 600; color: #b0b2bd; text-decoration: line-through">
                            {{ eur(Number(i.total)) }}
                        </div>
                    </div>
                </div>
                <div style="display: flex; align-items: center; gap: 8px; margin-top: 5px; flex-wrap: wrap">
                    <span style="font-size: 11.5px; color: #9a9cab; font-weight: 600">{{ qty(i) }}</span>
                    <span v-if="Number(i.discount) > 0" style="font-size: 11.5px; color: #2ba35a; font-weight: 700"
                        >zľava {{ eur(Number(i.discount)) }}</span
                    >
                    <span
                        v-if="i.kind === 'deposit'"
                        style="font-size: 10.5px; font-weight: 800; color: #2a6ebd; background: #eef6ff; padding: 3px 7px; border-radius: 7px"
                        >ZÁLOHA</span
                    >
                    <span
                        v-else-if="i.kind === 'discount'"
                        style="font-size: 10.5px; font-weight: 800; color: #2ba35a; background: #eefaf1; padding: 3px 7px; border-radius: 7px"
                        >ZĽAVA</span
                    >
                    <template v-else>
                        <span
                            v-if="proposed(i)"
                            style="
                                margin-left: auto;
                                font-size: 10.5px;
                                font-weight: 800;
                                color: #7a4fd6;
                                background: #f3eefe;
                                padding: 3px 7px;
                                border-radius: 7px;
                            "
                            title="Túto kategóriu navrhla AI, lebo sa nehodila žiadna zo zoznamu"
                            >NOVÁ KATEGÓRIA</span
                        >
                        <select
                            :value="i.category"
                            style="
                                font-size: 12px;
                                font-weight: 700;
                                color: #61637a;
                                background: #f1efe8;
                                border: none;
                                border-radius: 8px;
                                padding: 4px 8px;
                                max-width: 170px;
                            "
                            :style="{ marginLeft: proposed(i) ? '0' : 'auto' }"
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
                    </template>
                </div>

                <!-- Vrátenie položky do obchodu -->
                <div v-if="i.kind === 'item'" style="display: flex; align-items: center; gap: 8px; margin-top: 8px">
                    <template v-if="countable(i)">
                        <span style="font-size: 11.5px; font-weight: 700" :style="{ color: returnedOf(i) > 0 ? '#2ba35a' : '#9a9cab' }">
                            Vrátené {{ num(returnedOf(i)) }} z {{ num(Number(i.quantity)) }}
                        </span>
                        <button
                            type="button"
                            style="
                                width: 26px;
                                height: 26px;
                                border-radius: 8px;
                                background: #f1efe8;
                                color: #61637a;
                                font-weight: 800;
                                font-size: 14px;
                            "
                            :disabled="returnedOf(i) <= 0"
                            :style="{ opacity: returnedOf(i) <= 0 ? 0.4 : 1 }"
                            title="O kus menej vrátených"
                            @click="setReturned(i, returnedOf(i) - 1)"
                        >
                            −
                        </button>
                        <button
                            type="button"
                            style="
                                width: 26px;
                                height: 26px;
                                border-radius: 8px;
                                background: #f1efe8;
                                color: #61637a;
                                font-weight: 800;
                                font-size: 14px;
                            "
                            :disabled="fullyReturned(i)"
                            :style="{ opacity: fullyReturned(i) ? 0.4 : 1 }"
                            title="O kus viac vrátených"
                            @click="setReturned(i, returnedOf(i) + 1)"
                        >
                            +
                        </button>
                    </template>
                    <button
                        v-else
                        type="button"
                        style="font-size: 11.5px; font-weight: 800; padding: 5px 10px; border-radius: 8px"
                        :style="{ background: fullyReturned(i) ? '#eefaf1' : '#f1efe8', color: fullyReturned(i) ? '#2ba35a' : '#61637a' }"
                        :title="fullyReturned(i) ? 'Zrušiť vrátenie položky' : 'Označiť položku ako vrátenú do obchodu'"
                        @click="setReturned(i, fullyReturned(i) ? 0 : Number(i.quantity))"
                    >
                        {{ fullyReturned(i) ? '✓ Vrátené' : 'Vrátené?' }}
                    </button>
                </div>
            </div>
            <div style="font-size: 11.5px; color: #9a9cab; font-weight: 500; margin: 10px 2px 16px; line-height: 1.5">
                Názov a kategóriu môžeš opraviť — oprava platí pre všetky rovnaké položky, aj na ďalších bločkoch. Vrátené kusy sa nerátajú v prehľade
                Položky; vrátenie peňazí na transakcii sa tým nemení.
            </div>

            <div style="display: flex; gap: 8px; margin-bottom: 10px; flex-wrap: wrap">
                <a
                    :href="`/receipts/${receipt.id}/file`"
                    target="_blank"
                    rel="noopener"
                    style="
                        flex: 1;
                        text-align: center;
                        font-weight: 800;
                        font-size: 13px;
                        padding: 12px 8px;
                        border-radius: 12px;
                        background: #f1efe8;
                        color: #61637a;
                        white-space: nowrap;
                    "
                >
                    {{ receipt.is_image ? 'Otvoriť fotku' : 'Otvoriť PDF' }}
                </a>
                <button
                    type="button"
                    style="
                        flex: 1;
                        font-weight: 800;
                        font-size: 13px;
                        padding: 12px 8px;
                        border-radius: 12px;
                        background: #f1efe8;
                        color: #61637a;
                        white-space: nowrap;
                    "
                    @click="reprocess"
                >
                    Prečítať znova
                </button>
                <button
                    type="button"
                    style="
                        flex: 1;
                        font-weight: 800;
                        font-size: 13px;
                        padding: 12px 8px;
                        border-radius: 12px;
                        background: #f1efe8;
                        color: #61637a;
                        white-space: nowrap;
                    "
                    @click="pick"
                >
                    Nahradiť
                </button>
                <button
                    type="button"
                    style="
                        flex: 1;
                        font-weight: 800;
                        font-size: 13px;
                        padding: 12px 8px;
                        border-radius: 12px;
                        background: #fdeeed;
                        color: #c0392b;
                        white-space: nowrap;
                    "
                    @click="remove"
                >
                    Odstrániť
                </button>
            </div>
        </template>

        <button
            type="button"
            style="width: 100%; font-weight: 800; font-size: 14px; padding: 15px 10px; border-radius: 14px; background: #f1efe8; color: #61637a"
            @click="emit('close')"
        >
            Zavrieť
        </button>
    </Modal>
</template>
