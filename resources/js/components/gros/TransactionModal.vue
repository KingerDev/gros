<script setup lang="ts">
import CategorySelect from '@/components/gros/CategorySelect.vue';
import ConfirmDelete from '@/components/gros/ConfirmDelete.vue';
import Modal from '@/components/gros/Modal.vue';
import SplitEditor from '@/components/gros/SplitEditor.vue';
import { useGros } from '@/composables/useGros';
import { isoDate } from '@/lib/quickEntry';
import type { SplitPayload, TxnPart } from '@/lib/split';
import { useForm } from '@inertiajs/vue3';
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';

interface AccountOption {
    id: number;
    name: string;
}
interface TxnEdit {
    id: number;
    type: string;
    category_id: number | null;
    event_id?: number | null;
    account_id: number;
    to_account_id: number | null;
    amount: number | string;
    date: string;
    note: string | null;
    excluded_from_analytics?: boolean;
    exclusion_reason?: string | null;
    refund_for_id?: number | null;
    source?: string | null;
    /** Rozdelená platba: jej časti. */
    parts?: TxnPart[];
    receipt?: { id: number; status: string } | null;
}

const props = defineProps<{
    accounts: AccountOption[];
    transaction?: TxnEdit | null;
    presetAccountId?: number | null;
    /** Otvoriť rovno s rozdelením na kategórie. */
    split?: boolean;
    /** Predvyplnenie z príkazového poľa. */
    preset?: { type?: 'income' | 'expense'; amount?: number; note?: string; date?: string; category_id?: number | null } | null;
}>();
const emit = defineEmits<{ close: [] }>();

const { primary, categoryById, catName, catColor, catGlyph, events, eventById, eventOn, eur, inkOf, tintOf } = useGros();

const editing = computed(() => !!props.transaction);
// Spárované vrátenie: typ ani kategória sa meniť nedajú — patrí k svojmu nákupu
const isRefund = computed(() => !!props.transaction?.refund_for_id);

const defaultAccount = props.transaction?.account_id ?? props.presetAccountId ?? props.accounts[0]?.id ?? null;
const otherAccount = props.accounts.find((a) => a.id !== defaultAccount)?.id ?? null;

const form = useForm<{
    type: 'income' | 'expense' | 'transfer';
    category_id: number | null;
    event_id: number | null;
    account_id: number | null;
    to_account_id: number | null;
    amount: string;
    date: string;
    note: string;
    excluded_from_analytics: boolean;
    exclusion_reason: string;
    receipt_id: number | null;
    parts: SplitPayload[] | null;
}>({
    type: (props.transaction?.type as 'income' | 'expense' | 'transfer') ?? props.preset?.type ?? 'expense',
    category_id: props.transaction?.category_id ?? props.preset?.category_id ?? null,
    event_id: props.transaction?.event_id ?? null,
    account_id: defaultAccount,
    to_account_id: props.transaction?.to_account_id ?? otherAccount,
    amount: String(props.transaction?.amount ?? props.preset?.amount ?? '').replace('.', ','),
    date: props.transaction?.date?.slice(0, 10) ?? props.preset?.date ?? isoDate(new Date()),
    note: props.transaction?.note ?? props.preset?.note ?? '',
    excluded_from_analytics: props.transaction?.excluded_from_analytics ?? false,
    exclusion_reason: props.transaction?.exclusion_reason ?? '',
    receipt_id: null,
    parts: null,
});

// ── Doklad (bloček / faktúra) nahratý ešte pred uložením transakcie ─────
// Server ho prečíta hneď a vráti sumu, dátum a obchod; k transakcii sa
// pripojí až pri uložení (receipt_id). Len pri novom výdavku.
interface ReceiptDraft {
    id: number;
    status: 'ok' | 'mismatch';
    merchant: string | null;
    total: number | null;
    date: string | null;
    items_count: number;
    items?: { name: string; kind: 'item' | 'deposit' | 'discount'; category: string; quantity: number; total: number }[];
}
const receipt = ref<ReceiptDraft | null>(null);
const showReceiptItems = ref(false);
const qty = (n: number) => String(Math.round(n * 1000) / 1000).replace('.', ',');
const receiptBusy = ref(false);
const receiptError = ref('');
const receiptInput = ref<HTMLInputElement | null>(null);

const csrfToken = () => document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';

async function onReceiptFile(e: Event) {
    const input = e.target as HTMLInputElement;
    const file = input.files?.[0];
    input.value = '';
    if (!file) return;

    receiptBusy.value = true;
    receiptError.value = '';

    const body = new FormData();
    body.append('file', file);

    try {
        const r = await fetch('/receipts', {
            method: 'POST',
            body,
            headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrfToken(), 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
        });

        if (r.ok) {
            discardReceipt();
            const draft = (await r.json()) as ReceiptDraft;
            receipt.value = draft;
            form.receipt_id = draft.id;
            if (draft.total !== null) form.amount = draft.total.toFixed(2).replace('.', ',');
            if (draft.date) form.date = draft.date;
            // poznámku neprepisuje — obchod doplní len do prázdnej
            if (!form.note.trim() && draft.merchant) form.note = draft.merchant;
        } else if (r.status === 422) {
            const errors = (await r.json()).errors as Record<string, string[]> | undefined;
            receiptError.value = errors?.file?.[0] ?? 'Doklad sa nepodarilo prečítať.';
        } else if (r.status === 419) {
            receiptError.value = 'Platnosť stránky vypršala — obnov ju a skús to znova.';
        } else if (r.status === 413) {
            receiptError.value = 'Súbor je príliš veľký.';
        } else {
            receiptError.value = 'Doklad sa nepodarilo nahrať, skús to znova.';
        }
    } catch {
        receiptError.value = 'Doklad sa nepodarilo nahrať, skontroluj pripojenie.';
    } finally {
        receiptBusy.value = false;
    }
}

/** Zahodí nahratý doklad (aj na serveri) — transakcia sa uloží bez neho. */
function discardReceipt() {
    const id = receipt.value?.id;
    receipt.value = null;
    showReceiptItems.value = false;
    form.receipt_id = null;
    if (!id) return;
    // odpoveď nás nezaujíma; keepalive, lebo sa volá aj pri zatváraní okna
    // Server zmaže len doklad bez transakcie: po úspešnom uložení sa okno odpojí skôr,
    // než sem stihne prísť onSuccess, a pripojený doklad sa zmazať nesmie.
    void fetch(`/receipts/${id}/draft`, {
        method: 'DELETE',
        headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrfToken(), 'X-Requested-With': 'XMLHttpRequest' },
        credentials: 'same-origin',
        redirect: 'manual',
        keepalive: true,
    }).catch(() => {});
}

// okno zavreté bez uloženia — doklad by inak ostal visieť bez transakcie
onBeforeUnmount(discardReceipt);

const reasonInput = ref<HTMLInputElement | null>(null);

/**
 * Návrh kategórie podľa poznámky. Ozve sa len vtedy, keď kategória ešte nie je
 * vybraná — do už zadanej voľby nikdy nesiahne.
 */
const suggestedCat = ref<number | null>(null);
let suggestTimer: ReturnType<typeof setTimeout> | undefined;

watch(
    () => [form.note, form.type] as const,
    ([note, type]) => {
        clearTimeout(suggestTimer);
        suggestedCat.value = null;
        if (type === 'transfer' || isRefund.value || note.trim().length < 3) return;

        suggestTimer = setTimeout(async () => {
            const q = new URLSearchParams({ note: note.trim(), type });
            try {
                const r = await fetch(`/transactions/suggest-category?${q}`, {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                });
                const id = (await r.json()).category_id as number | null;
                // Kým odpoveď letela, používateľ mohol písať ďalej alebo si kategóriu vybrať
                if (id && note === form.note && !form.category_id) suggestedCat.value = id;
            } catch {
                suggestedCat.value = null;
            }
        }, 400);
    },
);

watch(
    () => form.category_id,
    (id) => {
        if (id) suggestedCat.value = null;
    },
);

function applySuggestion() {
    form.category_id = suggestedCat.value;
    suggestedCat.value = null;
}

// Zaškrtnutie hneď pýta dôvod — bez neho sa transakcia vylúčiť nedá
function toggleExcluded() {
    form.excluded_from_analytics = !form.excluded_from_analytics;
    if (form.excluded_from_analytics) {
        nextTick(() => reasonInput.value?.focus());
    } else {
        form.exclusion_reason = '';
    }
}

const isTransfer = computed(() => form.type === 'transfer');

// ── Rozdelenie na viac kategórií (objednávka s rôznymi vecami) ──────────
// Platbu, ktorú zapísala appka sama (predplatné, splátka), rozdeliť nejde.
const canSplit = computed(() => form.type === 'expense' && !isRefund.value && !props.transaction?.source);
const splitting = ref(canSplit.value && (!!props.split || !!props.transaction?.parts?.length));
/** Doklad s položkami: nahratý v tomto okne alebo už priložený k transakcii. */
const itemsReceiptId = computed(() => {
    const own = props.transaction?.receipt;
    return receipt.value?.id ?? (own && own.status !== 'failed' ? own.id : null);
});
const splitError = computed(() => {
    const errors = form.errors as Record<string, string | undefined>;
    const key = Object.keys(errors).find((k) => k === 'parts' || k.startsWith('parts.'));
    return key ? errors[key] : errors.category_id ? 'Každá časť potrebuje kategóriu.' : null;
});
function toggleSplit() {
    splitting.value = !splitting.value;
    form.clearErrors();
}

// ── Udalosť (dovolenka…) ────────────────────────────────────────────────
// Len pri výdavku — príjmy, prevody ani vrátenia do udalosti nepatria.
const canHaveEvent = computed(() => form.type === 'expense' && !isRefund.value);

/** Dátum padá do udalosti, ku ktorej výdavok ešte nie je priradený — ponúkne sa. */
const suggestedEvent = computed(() => {
    if (!canHaveEvent.value || form.event_id) return null;
    return eventOn(form.date) ?? null;
});
const selectedEvent = computed(() => eventById(form.event_id));

// Zúženie typu tu, nie v šablóne — zvislítko v type union tam eslint číta
// ako zastaraný Vue filter.
const categoryType = computed(() => (form.type === 'income' ? 'income' : 'expense'));

watch(
    () => form.type,
    (t) => {
        if (t !== 'expense') form.event_id = null;
        if (t !== 'expense') splitting.value = false;
        // doklad patrí len k výdavku
        if (t !== 'expense') discardReceipt();
        if (t === 'transfer') {
            if (!form.to_account_id || form.to_account_id === form.account_id) {
                form.to_account_id = props.accounts.find((a) => a.id !== form.account_id)?.id ?? null;
            }
            // prevody do analýzy nevstupujú tak či tak
            form.excluded_from_analytics = false;
            form.exclusion_reason = '';
        } else {
            const c = categoryById(form.category_id);
            if (c && c.type !== t) form.category_id = null;
        }
    },
);

// Ak sa zdrojový účet zhoduje s cieľovým pri prevode, prehoď cieľ
watch(
    () => form.account_id,
    () => {
        if (isTransfer.value && form.to_account_id === form.account_id) {
            form.to_account_id = props.accounts.find((a) => a.id !== form.account_id)?.id ?? null;
        }
    },
);

const segs = [
    { key: 'expense', label: 'Výdavok' },
    { key: 'income', label: 'Príjem' },
    { key: 'transfer', label: 'Prevod' },
] as const;

function segStyle(t: string) {
    const active = form.type === t;
    return {
        flex: '1',
        padding: '11px 6px',
        borderRadius: '10px',
        fontSize: '14px',
        fontWeight: 700,
        transition: 'all .15s',
        color: active ? 'var(--g-ink)' : 'var(--g-ink-3)',
        background: active ? 'var(--g-card)' : 'transparent',
        boxShadow: active ? 'var(--g-shadow-sm)' : 'none',
    };
}

const title = computed(() => {
    if (isRefund.value) return 'Upraviť vrátenie';
    const noun = isTransfer.value ? 'prevod' : 'transakciu';
    return editing.value ? `Upraviť ${noun}` : isTransfer.value ? 'Nový prevod' : 'Nová transakcia';
});
const submitLabel = computed(() => (editing.value ? 'Uložiť zmeny' : isTransfer.value ? 'Pridať prevod' : 'Pridať transakciu'));

function submit(andAnother = false) {
    form.transform((data) => {
        const parts = splitting.value ? (data.parts ?? []) : [];
        return {
            ...data,
            amount: parseFloat(String(data.amount).replace(/\s/g, '').replace(',', '.')) || 0,
            // jediná časť = nerozdelená platba v tej kategórii
            category_id: parts.length ? parts[0].category_id : data.category_id,
            parts: parts.length > 1 ? parts : [],
        };
    }).submit(editing.value ? 'put' : 'post', editing.value ? `/transactions/${props.transaction!.id}` : '/transactions', {
        preserveScroll: true,
        // pri chybe musí okno ostať otvorené aj s tým, čo je v ňom napísané;
        // po úprave ostáva zoznam pod ním tak, ako bol (hľadanie, filter, miesto)
        preserveState: andAnother || editing.value ? true : 'errors',
        onSuccess: () => {
            // doklad je už pripojený k uloženej transakcii — nezahadzovať
            receipt.value = null;
            form.receipt_id = null;
            if (andAnother && !editing.value) {
                // ponechá typ, kategóriu, účet, dátum aj udalosť — vyčistí len sumu, poznámku a vylúčenie
                form.amount = '';
                form.note = '';
                splitting.value = false;
                form.excluded_from_analytics = false;
                form.exclusion_reason = '';
            } else {
                emit('close');
            }
        },
    });
}

function destroy() {
    if (!props.transaction) return;
    form.delete(`/transactions/${props.transaction.id}`, { preserveScroll: true, onSuccess: () => emit('close') });
}
</script>

<template>
    <Modal :title="title" @close="emit('close')">
        <div v-if="!isRefund" style="display: flex; gap: 6px; background: var(--g-track); padding: 4px; border-radius: 13px; margin-bottom: 18px">
            <button v-for="s in segs" :key="s.key" type="button" :style="segStyle(s.key)" @click="form.type = s.key">{{ s.label }}</button>
        </div>

        <div
            v-else
            style="
                margin-bottom: 18px;
                padding: 12px 14px;
                background: var(--g-good-bg);
                border-radius: 12px;
                font-size: 12.5px;
                font-weight: 600;
                color: var(--g-good);
                line-height: 1.5;
            "
        >
            Vrátenie peňazí spárované s nákupom. Znižuje ten nákup v analýzach — ako príjem sa neráta. Rozpárovať sa dá v okne vrátení pri nákupe.
        </div>

        <!-- Doklad: suma a dátum sa vyplnia z neho -->
        <div v-if="!editing && form.type === 'expense'" style="margin-bottom: 18px">
            <input
                ref="receiptInput"
                type="file"
                accept="application/pdf,.pdf,image/jpeg,image/png,image/webp"
                style="display: none"
                @change="onReceiptFile"
            />

            <div
                v-if="receiptBusy"
                style="
                    padding: 14px;
                    border-radius: 14px;
                    background: var(--g-raise);
                    border: 1.5px solid var(--g-line);
                    text-align: center;
                    font-size: 13.5px;
                    font-weight: 600;
                    color: var(--g-ink-2);
                "
            >
                Čítam doklad… môže to trvať pár sekúnd.
            </div>

            <div v-else-if="receipt" style="padding: 12px 14px; border-radius: 14px; background: var(--g-good-bg); border: 1.5px solid var(--g-line)">
                <div style="display: flex; align-items: center; gap: 10px">
                    <div style="flex: 1; min-width: 0">
                        <div style="font-size: 13.5px; font-weight: 600; color: var(--g-good)">
                            ✓ {{ receipt.merchant || 'Doklad' }}<template v-if="receipt.total !== null"> · {{ eur(receipt.total) }}</template>
                        </div>
                        <div style="font-size: 11.5px; font-weight: 600; color: var(--g-good); margin-top: 2px">
                            <button
                                v-if="receipt.items?.length"
                                type="button"
                                style="font: inherit; color: var(--g-good); font-weight: 600; text-decoration: underline; padding: 0"
                                @click="showReceiptItems = !showReceiptItems"
                            >
                                {{ receipt.items_count }}
                                {{ receipt.items_count === 1 ? 'položka' : receipt.items_count < 5 ? 'položky' : 'položiek' }}
                                {{ showReceiptItems ? '▴' : '▾' }}
                            </button>
                            <template v-else>
                                {{ receipt.items_count }}
                                {{ receipt.items_count === 1 ? 'položka' : receipt.items_count < 5 ? 'položky' : 'položiek' }}
                            </template>
                            · priloží sa k transakcii<template v-if="receipt.status === 'mismatch'">
                                · súčet položiek nesedí, skontroluj ho po uložení</template
                            >
                        </div>
                    </div>
                    <button
                        type="button"
                        style="
                            padding: 6px 10px;
                            border-radius: 9px;
                            background: var(--g-card);
                            color: var(--g-ink-2);
                            font-size: 12px;
                            font-weight: 600;
                            flex-shrink: 0;
                        "
                        title="Zahodiť doklad — transakcia sa uloží bez neho"
                        @click="discardReceipt"
                    >
                        Odstrániť
                    </button>
                </div>
                <div
                    v-if="showReceiptItems && receipt.items?.length"
                    style="margin-top: 10px; padding-top: 8px; border-top: 1px solid var(--g-line); max-height: 220px; overflow-y: auto"
                >
                    <div
                        v-for="(it, i) in receipt.items"
                        :key="i"
                        style="display: flex; align-items: baseline; gap: 10px; padding: 5px 0; font-size: 12.5px"
                    >
                        <div style="flex: 1; min-width: 0">
                            <div style="font-weight: 600; color: var(--g-ink)">
                                {{ it.name
                                }}<span v-if="it.quantity !== 1" style="color: var(--g-ink-3); font-weight: 500"> · {{ qty(it.quantity) }}×</span>
                            </div>
                            <div style="font-size: 11px; font-weight: 500; color: var(--g-ink-3)">
                                {{ it.kind === 'deposit' ? 'Záloha' : it.kind === 'discount' ? 'Zľava' : it.category }}
                            </div>
                        </div>
                        <div style="font-weight: 600; color: var(--g-ink); white-space: nowrap">{{ eur(it.total) }}</div>
                    </div>
                    <div style="font-size: 11px; font-weight: 500; color: var(--g-ink-3); margin-top: 6px">
                        Názvy a kategórie upravíš po uložení cez ikonu bločku pri transakcii.
                    </div>
                </div>
            </div>

            <button
                v-else
                type="button"
                style="
                    width: 100%;
                    display: flex;
                    align-items: center;
                    justify-content: center;
                    gap: 9px;
                    padding: 13px;
                    border-radius: 14px;
                    background: var(--g-raise);
                    border: 1.5px dashed var(--g-line-2);
                    font-size: 13.5px;
                    font-weight: 600;
                    color: var(--g-ink-2);
                "
                title="Suma, dátum a obchod sa vyplnia z dokladu"
                @click="receiptInput?.click()"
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
                Nahrať bloček alebo faktúru
            </button>

            <div v-if="receiptError || form.errors.receipt_id" style="color: var(--g-bad); font-size: 12px; font-weight: 600; margin-top: 7px">
                {{ receiptError || form.errors.receipt_id }}
            </div>
        </div>

        <label class="gros-label">Suma</label>
        <div class="gros-amount-wrap" style="margin-bottom: 18px">
            <input v-model="form.amount" type="text" inputmode="decimal" placeholder="0,00" class="gros-amount" />
            <span class="font-display" style="font-weight: 700; font-size: 22px; color: var(--g-ink-4)">€</span>
        </div>
        <div v-if="form.errors.amount" style="color: var(--g-bad); font-size: 12px; font-weight: 600; margin: -12px 0 14px">
            {{ form.errors.amount }}
        </div>

        <!-- Vrátenie: len účet a dátum, kategóriu preberá z nákupu -->
        <template v-if="isRefund">
            <div style="display: flex; gap: 12px; margin-bottom: 18px; flex-wrap: wrap">
                <div style="flex: 1; min-width: 130px">
                    <label class="gros-label">Na účet</label>
                    <select v-model="form.account_id" class="gros-select">
                        <option v-for="a in accounts" :key="a.id" :value="a.id">{{ a.name }}</option>
                    </select>
                </div>
                <div style="flex: 1; min-width: 130px">
                    <label class="gros-label">Dátum</label>
                    <input v-model="form.date" type="date" class="gros-input" />
                </div>
            </div>
        </template>

        <!-- Kategória (len príjem/výdavok) -->
        <template v-else-if="!isTransfer">
            <div class="cat-head">
                <label class="gros-label">{{ splitting ? 'Kategórie' : 'Kategória' }}</label>
                <button v-if="canSplit" type="button" class="g-textlink" @click="toggleSplit">
                    {{ splitting ? 'Nerozdeľovať' : 'Rozdeliť na viac kategórií' }}
                </button>
            </div>
            <SplitEditor
                v-if="splitting"
                v-model="form.parts"
                :total="form.amount"
                :existing="transaction?.parts ?? []"
                :receipt-id="itemsReceiptId"
                :category-id="form.category_id"
                :error="splitError"
            />
            <div v-else style="margin-bottom: 18px">
                <CategorySelect v-model="form.category_id" :type="categoryType" />
                <div v-if="form.errors.category_id" style="color: var(--g-bad); font-size: 12px; font-weight: 600; margin-top: 6px">
                    Vyber kategóriu.
                </div>
            </div>

            <div style="display: flex; gap: 12px; margin-bottom: 18px; flex-wrap: wrap">
                <div style="flex: 1; min-width: 130px">
                    <label class="gros-label">Účet</label>
                    <select v-model="form.account_id" class="gros-select">
                        <option v-for="a in accounts" :key="a.id" :value="a.id">{{ a.name }}</option>
                    </select>
                </div>
                <div style="flex: 1; min-width: 130px">
                    <label class="gros-label">Dátum</label>
                    <input v-model="form.date" type="date" class="gros-input" />
                </div>
            </div>
        </template>

        <!-- Prevod: z účtu → na účet -->
        <template v-else>
            <div style="display: flex; align-items: flex-end; gap: 10px; margin-bottom: 18px; flex-wrap: wrap">
                <div style="flex: 1; min-width: 130px">
                    <label class="gros-label">Z účtu</label>
                    <select v-model="form.account_id" class="gros-select">
                        <option v-for="a in accounts" :key="a.id" :value="a.id">{{ a.name }}</option>
                    </select>
                </div>
                <div style="flex-shrink: 0; padding-bottom: 12px; color: var(--g-ink-3)">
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
                        <path d="M5 12h14M13 6l6 6-6 6" />
                    </svg>
                </div>
                <div style="flex: 1; min-width: 130px">
                    <label class="gros-label">Na účet</label>
                    <select v-model="form.to_account_id" class="gros-select">
                        <option v-for="a in accounts.filter((x) => x.id !== form.account_id)" :key="a.id" :value="a.id">{{ a.name }}</option>
                    </select>
                </div>
            </div>
            <div
                v-if="form.errors.to_account_id"
                style="color: var(--g-bad); font-size: 12px; font-weight: 600; margin-bottom: 12px; margin-top: -8px"
            >
                Vyber cieľový účet (iný ako zdrojový).
            </div>

            <div style="margin-bottom: 18px">
                <label class="gros-label">Dátum</label>
                <input v-model="form.date" type="date" class="gros-input" />
            </div>

            <div
                style="
                    margin-bottom: 18px;
                    padding: 12px 14px;
                    background: var(--g-info-bg);
                    border-radius: 12px;
                    font-size: 12.5px;
                    font-weight: 600;
                    color: var(--g-info);
                "
            >
                Suma sa automaticky odpočíta zo zdrojového a pripočíta na cieľový účet.
            </div>
        </template>

        <div style="margin-bottom: 18px">
            <label class="gros-label">Poznámka</label>
            <input v-model="form.note" type="text" :placeholder="isTransfer ? 'napr. Presun do sporenia' : 'napr. Kaufland'" class="gros-input" />
            <!-- Návrh kategórie podľa toho, kam si rovnakú poznámku zaraďoval doteraz -->
            <button
                v-if="suggestedCat && !splitting"
                type="button"
                style="
                    display: flex;
                    align-items: center;
                    gap: 7px;
                    margin-top: 8px;
                    padding: 7px 11px;
                    border-radius: 11px;
                    font-size: 12.5px;
                    font-weight: 600;
                    background: var(--g-raise);
                    color: var(--g-ink-2);
                "
                @click="applySuggestion"
            >
                <span
                    style="
                        width: 20px;
                        height: 20px;
                        border-radius: 7px;
                        display: flex;
                        align-items: center;
                        justify-content: center;
                        font-size: 11px;
                        flex-shrink: 0;
                    "
                    :style="{ background: tintOf(catColor(suggestedCat)), color: inkOf(catColor(suggestedCat)) }"
                    >{{ catGlyph(suggestedCat) }}</span
                >
                Zaradiť do „{{ catName(suggestedCat) }}"
            </button>
        </div>

        <!-- Udalosť (dovolenka…) — druhá os popri kategórii -->
        <div v-if="canHaveEvent && (events.length || form.event_id)" style="margin-bottom: 18px">
            <label class="gros-label">Udalosť (voliteľné)</label>
            <select v-model="form.event_id" class="gros-select">
                <option :value="null">— žiadna, bežný výdavok —</option>
                <option v-for="e in events" :key="e.id" :value="e.id">{{ (e.icon ? e.icon + ' ' : '') + e.name }}</option>
            </select>
            <button
                v-if="suggestedEvent"
                type="button"
                style="
                    display: flex;
                    align-items: center;
                    gap: 7px;
                    margin-top: 8px;
                    padding: 7px 11px;
                    border-radius: 11px;
                    font-size: 12.5px;
                    font-weight: 600;
                "
                :style="{ background: tintOf(suggestedEvent.color), color: inkOf(suggestedEvent.color) }"
                @click="form.event_id = suggestedEvent.id"
            >
                {{ suggestedEvent.icon ?? '✈️' }} Počas „{{ suggestedEvent.name }}" — priradiť?
            </button>
            <div v-else-if="selectedEvent" style="font-size: 11.5px; color: var(--g-ink-3); font-weight: 500; margin-top: 6px; line-height: 1.45">
                Ráta sa ako jednorazový výdavok — do priemerov a rozpočtu kategórie nevstúpi.
            </div>
            <div v-if="form.errors.event_id" style="color: var(--g-bad); font-size: 12px; font-weight: 600; margin-top: 6px">
                {{ form.errors.event_id }}
            </div>
        </div>

        <!-- Vylúčenie z analýzy (len príjem/výdavok — prevody a vrátenia sa do analýz nerátajú) -->
        <div
            v-if="!isTransfer && !isRefund"
            style="margin-bottom: 24px; padding: 14px; border-radius: 14px; background: var(--g-raise); border: 1.5px solid var(--g-line)"
        >
            <button type="button" style="display: flex; align-items: flex-start; gap: 11px; width: 100%; text-align: left" @click="toggleExcluded">
                <span
                    style="
                        width: 22px;
                        height: 22px;
                        border-radius: 7px;
                        flex-shrink: 0;
                        display: flex;
                        align-items: center;
                        justify-content: center;
                        border: 1.5px solid var(--g-line-2);
                        margin-top: 1px;
                    "
                    :style="{
                        background: form.excluded_from_analytics ? primary : 'var(--g-card)',
                        borderColor: form.excluded_from_analytics ? primary : 'var(--g-line-2)',
                    }"
                >
                    <svg
                        v-if="form.excluded_from_analytics"
                        width="13"
                        height="13"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="var(--g-card)"
                        stroke-width="3.2"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                    >
                        <path d="M4 12l5 5L20 6" />
                    </svg>
                </span>
                <span style="flex: 1; min-width: 0">
                    <span style="display: block; font-size: 14px; font-weight: 600; color: var(--g-ink)">Vylúčiť z analýzy</span>
                    <span style="display: block; font-size: 12px; font-weight: 500; color: var(--g-ink-3); margin-top: 2px; line-height: 1.45">
                        Ostane v zozname aj v zostatku účtu, ale nebude v analýzach, prehľade ani v rozpočte kategórie.
                    </span>
                </span>
            </button>

            <div v-if="form.excluded_from_analytics" style="margin-top: 13px">
                <label class="gros-label">Dôvod vylúčenia</label>
                <input
                    ref="reasonInput"
                    v-model="form.exclusion_reason"
                    type="text"
                    maxlength="191"
                    placeholder="napr. Preplatené firmou"
                    class="gros-input"
                />
                <div v-if="form.errors.exclusion_reason" style="color: var(--g-bad); font-size: 12px; font-weight: 600; margin-top: 6px">
                    Napíš dôvod vylúčenia.
                </div>
            </div>
        </div>

        <div class="gros-actions">
            <ConfirmDelete v-if="editing" big question="Naozaj zmazať?" @confirm="destroy" />
            <button v-if="!editing" type="button" class="gros-submit alt" :disabled="form.processing" @click="submit(true)">+ Pridať a ďalšiu</button>
            <button type="button" class="gros-submit" :disabled="form.processing" @click="submit(false)">
                {{ editing ? submitLabel : 'Pridať' }}
            </button>
        </div>
    </Modal>
</template>

<style scoped>
.cat-head {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 12px;
}
.cat-head .g-textlink {
    font-size: 12.5px;
    font-weight: 500;
    color: var(--g-ink-2);
}
</style>
