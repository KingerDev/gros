<script setup lang="ts">
import CategorySelect from '@/components/gros/CategorySelect.vue';
import Modal from '@/components/gros/Modal.vue';
import { useGros } from '@/composables/useGros';
import { useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';

interface LoanEdit {
    id: number;
    kind: string;
    name: string;
    balance: number | string;
    principal: number | string;
    payment: number | string;
    rate: number | string;
    next_payment: string;
    started_at: string | null;
    asset_value_now?: number | null;
    asset_depreciation?: number | string | null;
    account_id: number | null;
    category_id: number | null;
}

interface AccountOption {
    id: number;
    name: string;
}

const props = defineProps<{ loan?: LoanEdit | null; accounts: AccountOption[] }>();
const emit = defineEmits<{ close: [] }>();

const { primary, primarySoft, categoryById } = useGros();
const editing = computed(() => !!props.loan);
const s = (v: number | string | undefined) => (v === 0 || v ? String(v).replace('.', ',') : '');

const form = useForm<{
    kind: string;
    name: string;
    balance: string;
    principal: string;
    payment: string;
    rate: string;
    next_payment: string;
    started_at: string;
    asset_value: string;
    asset_depreciation: string;
    account_id: number | null;
    category_id: number | null;
}>({
    kind: props.loan?.kind ?? 'owe',
    name: props.loan?.name ?? '',
    balance: s(props.loan?.balance),
    principal: s(props.loan?.principal),
    payment: s(props.loan?.payment),
    rate: s(props.loan?.rate),
    next_payment: props.loan?.next_payment?.slice(0, 10) ?? new Date(Date.now() + 30 * 86400000).toISOString().slice(0, 10),
    started_at: props.loan?.started_at?.slice(0, 10) ?? '',
    // dnešná (už odpísaná) hodnota — prepísaním vznikne nové ocenenie
    asset_value: s(props.loan?.asset_value_now ?? undefined),
    asset_depreciation: s(props.loan?.asset_depreciation ?? undefined),
    account_id: props.loan?.account_id ?? props.accounts[0]?.id ?? null,
    category_id: props.loan?.category_id ?? null,
});

// 'owe' = splácam (výdavok), 'lent' = vracajú mi (príjem) → kategória musí sedieť s typom
const categoryType = computed<'income' | 'expense'>(() => (form.kind === 'lent' ? 'income' : 'expense'));
watch(categoryType, (t) => {
    const c = categoryById(form.category_id);
    if (c && c.type !== t) form.category_id = null;
});

const balanceLabel = computed(() => (form.kind === 'owe' ? 'Zostáva splatiť' : 'Má mi vrátiť'));
const dateLabel = computed(() => (form.kind === 'owe' ? 'Ďalšia splátka' : 'Termín vrátenia'));
const startLabel = computed(() => (form.kind === 'owe' ? 'Začiatok úveru' : 'Kedy som požičal'));
const today = new Date().toISOString().slice(0, 10);

function segStyle(v: string) {
    const active = form.kind === v;
    return {
        flex: '1',
        padding: '11px',
        borderRadius: '10px',
        fontSize: '14px',
        fontWeight: 700,
        color: active ? '#20212e' : '#8a8c9a',
        background: active ? '#fff' : 'transparent',
        boxShadow: active ? '0 2px 8px rgba(60,55,40,.08)' : 'none',
    };
}

const num2 = (v: string) => parseFloat(String(v).replace(/\s/g, '').replace(',', '.')) || 0;

function submit() {
    form.transform((d) => ({
        ...d,
        balance: num2(d.balance),
        principal: num2(d.principal) || num2(d.balance),
        payment: num2(d.payment),
        rate: num2(d.rate),
        started_at: d.started_at || null,
        asset_value: d.kind === 'owe' && d.asset_value.trim() !== '' ? num2(d.asset_value) : null,
        asset_depreciation: d.kind === 'owe' && d.asset_value.trim() !== '' ? num2(d.asset_depreciation) : null,
    })).submit(editing.value ? 'put' : 'post', editing.value ? `/loans/${props.loan!.id}` : '/loans', {
        preserveScroll: true,
        onSuccess: () => emit('close'),
    });
}

function destroy() {
    if (props.loan) form.delete(`/loans/${props.loan.id}`, { preserveScroll: true, onSuccess: () => emit('close') });
}
</script>

<template>
    <Modal :title="editing ? 'Upraviť úver' : 'Nový úver'" @close="emit('close')">
        <div style="display: flex; gap: 8px; background: #f1efe8; padding: 4px; border-radius: 13px; margin-bottom: 18px">
            <button type="button" :style="segStyle('owe')" @click="form.kind = 'owe'">Dlžím</button>
            <button type="button" :style="segStyle('lent')" @click="form.kind = 'lent'">Požičal som</button>
        </div>
        <div style="margin-bottom: 16px">
            <label class="gros-label">Názov / veriteľ</label>
            <input v-model="form.name" type="text" placeholder="napr. Hypotéka VÚB" class="gros-input" />
        </div>
        <div style="display: flex; gap: 12px; margin-bottom: 16px; flex-wrap: wrap">
            <div style="flex: 1; min-width: 130px">
                <label class="gros-label">{{ balanceLabel }} (€)</label>
                <input v-model="form.balance" type="text" inputmode="decimal" placeholder="0,00" class="gros-input" style="font-weight: 700" />
            </div>
            <div style="flex: 1; min-width: 130px">
                <label class="gros-label">Pôvodná suma (€)</label>
                <input v-model="form.principal" type="text" inputmode="decimal" placeholder="0,00" class="gros-input" style="font-weight: 700" />
            </div>
        </div>
        <div style="display: flex; gap: 12px; margin-bottom: 16px; flex-wrap: wrap">
            <div style="flex: 1; min-width: 120px">
                <label class="gros-label">Mes. splátka (€)</label>
                <input v-model="form.payment" type="text" inputmode="decimal" placeholder="0,00" class="gros-input" style="font-weight: 700" />
            </div>
            <div style="flex: 1; min-width: 120px">
                <label class="gros-label">Úrok (% p.a.)</label>
                <input v-model="form.rate" type="text" inputmode="decimal" placeholder="0,0" class="gros-input" style="font-weight: 700" />
            </div>
        </div>
        <div style="display: flex; gap: 12px; margin-bottom: 16px; flex-wrap: wrap">
            <div style="flex: 1; min-width: 130px">
                <label class="gros-label">{{ startLabel }}</label>
                <input v-model="form.started_at" type="date" :max="today" class="gros-input" />
            </div>
            <div style="flex: 1; min-width: 130px">
                <label class="gros-label">{{ dateLabel }}</label>
                <input v-model="form.next_payment" type="date" class="gros-input" />
            </div>
        </div>
        <div v-if="form.errors.started_at" style="color: #e8544e; font-size: 12px; font-weight: 600; margin: -8px 0 16px">
            Začiatok nemôže byť v budúcnosti.
        </div>
        <div v-if="form.kind === 'owe'" style="margin-bottom: 16px">
            <div style="display: flex; gap: 12px; flex-wrap: wrap">
                <div style="flex: 1; min-width: 130px">
                    <label class="gros-label">Hodnota majetku dnes (€)</label>
                    <input
                        v-model="form.asset_value"
                        type="text"
                        inputmode="decimal"
                        placeholder="nevyplnené"
                        class="gros-input"
                        style="font-weight: 700"
                    />
                </div>
                <div style="flex: 1; min-width: 130px">
                    <label class="gros-label">Ročná strata hodnoty (%)</label>
                    <input
                        v-model="form.asset_depreciation"
                        type="text"
                        inputmode="decimal"
                        placeholder="napr. 15"
                        class="gros-input"
                        style="font-weight: 700"
                    />
                </div>
            </div>
            <div style="font-size: 11.5px; color: #9a9cab; font-weight: 600; margin-top: 6px">
                Vec, ktorú úver spláca — auto, byt. Ráta sa do čistého imania ako protiváha dlhu. Koľko by si za ňu dnes dostal, nie koľko stála.
            </div>
        </div>
        <div style="margin-bottom: 16px">
            <label class="gros-label">Účet (automatická splátka)</label>
            <select v-model="form.account_id" class="gros-select">
                <option :value="null">Bez automatickej splátky</option>
                <option v-for="a in accounts" :key="a.id" :value="a.id">{{ a.name }}</option>
            </select>
        </div>
        <div v-if="form.account_id" style="margin-bottom: 24px">
            <label class="gros-label">Kategória (voliteľné)</label>
            <CategorySelect v-model="form.category_id" :type="categoryType" />
        </div>
        <div v-else style="margin-bottom: 24px"></div>
        <div style="display: flex; gap: 10px">
            <button
                v-if="editing"
                type="button"
                style="
                    flex-shrink: 0;
                    background: #fdeaea;
                    color: #e8544e;
                    font-weight: 800;
                    font-size: 15px;
                    padding: 15px 18px;
                    border-radius: 14px;
                "
                @click="destroy"
            >
                <svg
                    width="17"
                    height="17"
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
            <button
                type="button"
                style="flex: 1; color: #fff; font-weight: 800; font-size: 15px; padding: 15px; border-radius: 14px"
                :style="{ background: primary, boxShadow: `0 10px 22px ${primarySoft}`, opacity: form.processing ? 0.7 : 1 }"
                :disabled="form.processing"
                @click="submit"
            >
                {{ editing ? 'Uložiť zmeny' : 'Pridať úver' }}
            </button>
        </div>
    </Modal>
</template>
