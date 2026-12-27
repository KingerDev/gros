<script setup lang="ts">
import Modal from '@/components/gros/Modal.vue';
import { useGros } from '@/composables/useGros';
import { suggestReturn, type ReturnableItem } from '@/lib/returnSuggestion';
import { partsLabel, type TxnPart } from '@/lib/split';
import { router, useForm } from '@inertiajs/vue3';
import { computed, nextTick, onMounted, ref } from 'vue';

interface RefundRow {
    id: number;
    amount: number | string;
    date: string;
    note: string | null;
    account_id: number;
    /** Dobropis priložený k vráteniu (len príloha, nič sa z neho nečíta). */
    receipt?: { id: number; is_image: boolean } | null;
}
interface Txn {
    id: number;
    type: string;
    category_id: number | null;
    account_id: number;
    amount: number | string;
    date: string;
    note: string | null;
    refund_for_id: number | null;
    refunds?: RefundRow[];
    /** Rozdelená platba: vrátenie patrí ku konkrétnej časti. */
    parts?: TxnPart[];
    /** Doklad nákupu — z jeho položiek sa navrhuje, čo sa vrátilo. */
    receipt?: { id: number; status: string; items: ReturnableItem[] } | null;
}

const props = defineProps<{
    transaction: Txn;
    /** Časť rozdelenej platby, ktorá sa má predvybrať. */
    partId?: number | null;
    accounts: { id: number; name: string }[];
    /** Všetky transakcie — z nich sa ponúkajú nespárované príjmy na spárovanie. */
    candidates: Txn[];
}>();
const emit = defineEmits<{ close: []; receipt: [] }>();

const { eur, catName, formatDate } = useGros();

// ── Časť rozdelenej platby ──────────────────────────────────────────────
const chosenPart = ref<number | null>(props.partId ?? null);
const part = computed(() => props.transaction.parts?.find((p) => p.id === chosenPart.value) ?? null);
/** Pri rozdelenej platbe treba najprv povedať, z ktorej časti sa vracia. */
const needsPart = computed(() => !!props.transaction.parts && !part.value);
/** Výdavok, ku ktorému sa vrátenie zapíše. */
const targetId = computed(() => part.value?.id ?? props.transaction.id);

const tab = ref<'new' | 'pair'>('new');

const refunds = computed(() => props.transaction.refunds ?? []);
const refundedTotal = computed(() => refunds.value.reduce((s, r) => s + Number(r.amount), 0));
/** Čo sa ešte dá vrátiť — pri rozdelenej platbe z vybranej časti. */
const remaining = computed(() => Math.max(0, part.value ? part.value.net_amount : Number(props.transaction.amount) - refundedTotal.value));

/** Nespárované príjmy, ktoré sa do zvyšku nákupu zmestia — kandidáti na vrátenie. */
const pairable = computed(() =>
    props.candidates.filter((t) => t.type === 'income' && !t.refund_for_id && Number(t.amount) <= remaining.value + 0.001).slice(0, 40),
);

// ── Ktoré položky dokladu sa vrátili ────────────────────────────────────
// Vrátenie je len suma; na doklade nákupu sa značí, čoho sa týka. Keď vrátená
// suma sedí na ceny položiek jediným spôsobom, ponúkne sa to na jedno kliknutie.
const receiptItems = computed(() => (props.transaction.receipt?.status === 'failed' ? [] : (props.transaction.receipt?.items ?? [])));
const markedValue = computed(() =>
    receiptItems.value.reduce((s, i) => {
        const quantity = Number(i.quantity);
        return s + (quantity > 0 ? (Number(i.total) * Number(i.returned_quantity ?? 0)) / quantity : 0);
    }, 0),
);
/** Vrátené peniaze, ku ktorým ešte nie je na doklade označená položka. */
const unmarked = computed(() => (receiptItems.value.length ? refundedTotal.value - markedValue.value : 0));
const suggestion = computed(() => (unmarked.value > 0.011 ? suggestReturn(receiptItems.value, unmarked.value) : null));
const marking = ref(false);

function applySuggestion() {
    const receipt = props.transaction.receipt;
    if (!receipt || !suggestion.value) return;
    marking.value = true;
    router.patch(
        `/receipts/${receipt.id}/returned`,
        { items: suggestion.value.picks.map((p) => ({ id: p.id, returned_quantity: p.returned_quantity })) },
        { preserveScroll: true, onFinish: () => (marking.value = false) },
    );
}

// ── Dobropis k vráteniu ─────────────────────────────────────────────────
const noteInput = ref<HTMLInputElement | null>(null);
const noteFor = ref<number | null>(null);
const noteError = ref('');
const noteBusy = ref(false);

function pickNote(r: RefundRow) {
    noteFor.value = r.id;
    noteError.value = '';
    noteInput.value?.click();
}

function onNoteFile(e: Event) {
    const input = e.target as HTMLInputElement;
    const file = input.files?.[0];
    input.value = '';
    if (!file || noteFor.value === null) return;

    noteBusy.value = true;
    router.post(
        `/transactions/${noteFor.value}/receipt`,
        { file },
        {
            preserveScroll: true,
            forceFormData: true,
            onError: (errors) => (noteError.value = errors.file ?? 'Dobropis sa nepodarilo nahrať.'),
            onFinish: () => (noteBusy.value = false),
        },
    );
}

function removeNote(r: RefundRow) {
    if (r.receipt) router.delete(`/receipts/${r.receipt.id}`, { preserveScroll: true });
}

const form = useForm({
    amount: '',
    account_id: props.transaction.account_id,
    date: new Date().toISOString().slice(0, 10),
    note: '',
});

const amountInput = ref<HTMLInputElement | null>(null);
onMounted(() => nextTick(() => amountInput.value?.focus()));

function fillRemaining() {
    form.amount = remaining.value.toFixed(2).replace('.', ',');
}

function submit() {
    form.transform((data) => ({ ...data, amount: parseFloat(String(data.amount).replace(/\s/g, '').replace(',', '.')) || 0 })).post(
        `/transactions/${targetId.value}/refunds`,
        {
            preserveScroll: true,
            onSuccess: () => {
                // pri nákupe s dokladom okno ostáva — hneď ponúkne, ktoré položky sa vrátili
                if (receiptItems.value.length) form.reset('amount', 'note');
                else emit('close');
            },
        },
    );
}

function pair(t: Txn) {
    router.patch(`/transactions/${t.id}/refund-link`, { refund_for_id: targetId.value }, { preserveScroll: true, onSuccess: () => emit('close') });
}

function unpair(r: RefundRow) {
    router.patch(`/transactions/${r.id}/refund-link`, { refund_for_id: null }, { preserveScroll: true });
}

function tabStyle(v: string) {
    const active = tab.value === v;
    return {
        flex: '1',
        padding: '11px 6px',
        borderRadius: '10px',
        fontSize: '14px',
        fontWeight: 700,
        color: active ? 'var(--g-ink)' : 'var(--g-ink-3)',
        background: active ? 'var(--g-card)' : 'transparent',
        boxShadow: active ? 'var(--g-shadow-sm)' : 'none',
    };
}
</script>

<template>
    <Modal title="Vrátenie peňazí" @close="emit('close')">
        <!-- Prehľad nákupu -->
        <div style="padding: 14px; border-radius: 14px; background: var(--g-raise); border: 1.5px solid var(--g-line); margin-bottom: 18px">
            <div style="font-size: 14.5px; font-weight: 600; color: var(--g-ink)">{{ transaction.note || catName(transaction.category_id) }}</div>
            <div style="font-size: 12px; color: var(--g-ink-3); font-weight: 500; margin-top: 2px">
                {{ transaction.parts ? partsLabel(transaction.parts.length) : catName(transaction.category_id) }} · {{ formatDate(transaction.date) }}
            </div>
            <div style="display: flex; gap: 18px; margin-top: 11px; flex-wrap: wrap">
                <div>
                    <div style="font-size: 11px; font-weight: 500; color: var(--g-ink-3); text-transform: uppercase">Nákup</div>
                    <div style="font-size: 15px; font-weight: 600">{{ eur(Number(transaction.amount)) }}</div>
                </div>
                <div>
                    <div style="font-size: 11px; font-weight: 500; color: var(--g-ink-3); text-transform: uppercase">Vrátené</div>
                    <div style="font-size: 15px; font-weight: 600; color: var(--g-good)">{{ eur(refundedTotal) }}</div>
                </div>
                <div>
                    <div style="font-size: 11px; font-weight: 500; color: var(--g-ink-3); text-transform: uppercase">Reálne minuté</div>
                    <div style="font-size: 15px; font-weight: 600" :style="{ color: 'var(--g-accent)' }">
                        {{ eur(Number(transaction.amount) - refundedTotal) }}
                    </div>
                </div>
            </div>
        </div>

        <!-- Už spárované vrátenia -->
        <div v-if="refunds.length" style="margin-bottom: 18px">
            <label class="gros-label">Spárované vrátenia</label>
            <div
                v-for="r in refunds"
                :key="r.id"
                style="
                    display: flex;
                    align-items: center;
                    gap: 10px;
                    padding: 10px 12px;
                    border-radius: 12px;
                    background: var(--g-good-bg);
                    margin-bottom: 7px;
                "
            >
                <div style="flex: 1; min-width: 0">
                    <div style="font-size: 13.5px; font-weight: 600; color: var(--g-ink)">{{ r.note || 'Vrátenie' }}</div>
                    <div style="font-size: 11.5px; color: var(--g-ink-3); font-weight: 500">{{ formatDate(r.date) }}</div>
                </div>
                <div style="font-size: 14px; font-weight: 600; color: var(--g-good); white-space: nowrap">+ {{ eur(Number(r.amount)) }}</div>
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
                    title="Rozpárovať — ostane z toho bežný príjem"
                    @click="unpair(r)"
                >
                    Rozpárovať
                </button>
                <a
                    v-if="r.receipt"
                    :href="`/receipts/${r.receipt.id}/file`"
                    target="_blank"
                    rel="noopener"
                    style="
                        padding: 6px 10px;
                        border-radius: 9px;
                        background: var(--g-card);
                        color: var(--g-info);
                        font-size: 12px;
                        font-weight: 600;
                        flex-shrink: 0;
                    "
                    :title="r.receipt.is_image ? 'Otvoriť fotku dobropisu' : 'Otvoriť dobropis (PDF)'"
                >
                    Dobropis
                </a>
                <button
                    v-if="r.receipt"
                    type="button"
                    style="
                        width: 26px;
                        height: 26px;
                        border-radius: 9px;
                        background: var(--g-card);
                        color: var(--g-ink-3);
                        font-size: 13px;
                        font-weight: 600;
                        flex-shrink: 0;
                    "
                    title="Odstrániť dobropis"
                    @click="removeNote(r)"
                >
                    ×
                </button>
                <button
                    v-else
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
                    :style="{ opacity: noteBusy ? 0.6 : 1 }"
                    :disabled="noteBusy"
                    title="Priložiť dobropis alebo iný doklad o vrátení (PDF alebo fotka)"
                    @click="pickNote(r)"
                >
                    + Dobropis
                </button>
            </div>
            <input
                ref="noteInput"
                type="file"
                accept="application/pdf,.pdf,image/jpeg,image/png,image/webp"
                style="display: none"
                @change="onNoteFile"
            />
            <div v-if="noteError" style="color: var(--g-bad); font-size: 12px; font-weight: 600; margin-top: 2px">{{ noteError }}</div>
        </div>

        <!-- Ktoré položky dokladu sa vrátili -->
        <div
            v-if="unmarked > 0.011"
            style="padding: 12px 14px; border-radius: 12px; margin-bottom: 18px; font-size: 12.5px; font-weight: 600; line-height: 1.5"
            :style="{
                background: suggestion && !suggestion.ambiguous ? 'var(--g-good-bg)' : 'var(--g-info-bg)',
                color: suggestion && !suggestion.ambiguous ? 'var(--g-good)' : 'var(--g-info)',
            }"
        >
            <template v-if="suggestion && !suggestion.ambiguous">
                Podľa dokladu to sedí na:
                <strong>{{ suggestion.picks.map((p) => `${p.units}× ${p.name}`).join(', ') }}</strong
                >. Po označení sa prestanú rátať v prehľade Položky.
            </template>
            <template v-else>
                Z nákupu sa vrátilo {{ eur(unmarked) }}, ku ktorým nie je na doklade označená položka<template v-if="suggestion">
                    — sedí to na viac možností</template
                >. Označ, čo si vrátil.
            </template>
            <div style="display: flex; gap: 8px; margin-top: 9px; flex-wrap: wrap">
                <button
                    v-if="suggestion && !suggestion.ambiguous"
                    type="button"
                    style="padding: 8px 12px; border-radius: 10px; background: var(--g-good-fill); color: #fff; font-size: 12.5px; font-weight: 600"
                    :style="{ opacity: marking ? 0.7 : 1 }"
                    :disabled="marking"
                    @click="applySuggestion"
                >
                    Označiť ako vrátené
                </button>
                <button
                    type="button"
                    style="
                        padding: 8px 12px;
                        border-radius: 10px;
                        background: var(--g-card);
                        color: var(--g-ink-2);
                        font-size: 12.5px;
                        font-weight: 600;
                    "
                    @click="emit('receipt')"
                >
                    {{ suggestion && !suggestion.ambiguous ? 'Vybrať ručne' : 'Otvoriť doklad' }}
                </button>
            </div>
        </div>

        <!-- Z ktorej časti rozdelenej platby -->
        <div v-if="transaction.parts" style="margin-bottom: 18px">
            <label class="gros-label">Z ktorej časti sa vrátilo?</label>
            <div class="g-chips">
                <button
                    v-for="p in transaction.parts"
                    :key="p.id"
                    type="button"
                    class="g-chip"
                    :class="{ on: chosenPart === p.id }"
                    :title="p.split_note ?? undefined"
                    @click="chosenPart = p.id"
                >
                    {{ catName(p.category_id) }} {{ eur(p.net_amount) }}
                </button>
            </div>
        </div>

        <template v-if="needsPart"></template>
        <template v-else-if="remaining > 0">
            <div style="display: flex; gap: 6px; background: var(--g-track); padding: 4px; border-radius: 13px; margin-bottom: 18px">
                <button type="button" :style="tabStyle('new')" @click="tab = 'new'">Nové vrátenie</button>
                <button type="button" :style="tabStyle('pair')" @click="tab = 'pair'">Spárovať príjem</button>
            </div>

            <!-- Nové vrátenie -->
            <template v-if="tab === 'new'">
                <label class="gros-label">Vrátená suma</label>
                <div class="gros-amount-wrap" style="margin-bottom: 8px">
                    <input ref="amountInput" v-model="form.amount" type="text" inputmode="decimal" placeholder="0,00" class="gros-amount" />
                    <span class="font-display" style="font-weight: 700; font-size: 22px; color: var(--g-ink-4)">€</span>
                </div>
                <button
                    type="button"
                    style="
                        padding: 7px 11px;
                        border-radius: 10px;
                        background: var(--g-track);
                        color: var(--g-ink-2);
                        font-size: 12.5px;
                        font-weight: 600;
                        margin-bottom: 18px;
                    "
                    @click="fillRemaining"
                >
                    Celá zvyšná suma · {{ eur(remaining) }}
                </button>
                <div v-if="form.errors.amount" style="color: var(--g-bad); font-size: 12px; font-weight: 600; margin: -12px 0 14px">
                    {{ form.errors.amount }}
                </div>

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

                <div style="margin-bottom: 18px">
                    <label class="gros-label">Poznámka</label>
                    <input v-model="form.note" type="text" placeholder="napr. Vrátené tričko" class="gros-input" />
                </div>
            </template>

            <!-- Spárovanie existujúceho príjmu -->
            <template v-else>
                <div
                    style="
                        margin-bottom: 14px;
                        padding: 12px 14px;
                        background: var(--g-info-bg);
                        border-radius: 12px;
                        font-size: 12.5px;
                        font-weight: 600;
                        color: var(--g-info);
                        line-height: 1.5;
                    "
                >
                    Ak už máš príjem zapísaný (peniaze dorazili na účet), spáruj ho s týmto nákupom. Prestane sa rátať ako príjem a namiesto toho
                    zníži tento výdavok.
                </div>

                <div
                    v-if="!pairable.length"
                    style="padding: 26px 14px; text-align: center; color: var(--g-ink-4); font-weight: 500; font-size: 13.5px"
                >
                    Žiadny nespárovaný príjem do {{ eur(remaining) }}
                </div>
                <button
                    v-for="c in pairable"
                    :key="c.id"
                    type="button"
                    style="
                        display: flex;
                        align-items: center;
                        gap: 10px;
                        width: 100%;
                        text-align: left;
                        padding: 11px 12px;
                        border-radius: 12px;
                        background: var(--g-raise);
                        border: 1.5px solid var(--g-line);
                        margin-bottom: 7px;
                    "
                    @click="pair(c)"
                >
                    <div style="flex: 1; min-width: 0">
                        <div style="font-size: 13.5px; font-weight: 600; color: var(--g-ink)">{{ c.note || catName(c.category_id) }}</div>
                        <div style="font-size: 11.5px; color: var(--g-ink-3); font-weight: 500">{{ formatDate(c.date) }}</div>
                    </div>
                    <div style="font-size: 14px; font-weight: 600; color: var(--g-good); white-space: nowrap">+ {{ eur(Number(c.amount)) }}</div>
                </button>
            </template>
        </template>

        <div
            v-else
            style="
                padding: 14px;
                border-radius: 12px;
                background: var(--g-good-bg);
                color: var(--g-good);
                font-size: 13px;
                font-weight: 600;
                margin-bottom: 18px;
            "
        >
            {{ part ? 'Celá táto časť je vrátená' : 'Celý nákup je vrátený' }} — v analýzach ťa nestál{{ part ? 'a' : '' }} nič.
        </div>

        <div class="gros-actions">
            <button type="button" class="gros-submit alt" @click="emit('close')">Zavrieť</button>
            <button v-if="!needsPart && remaining > 0 && tab === 'new'" type="button" class="gros-submit" :disabled="form.processing" @click="submit">
                Zaznamenať vrátenie
            </button>
        </div>
    </Modal>
</template>
