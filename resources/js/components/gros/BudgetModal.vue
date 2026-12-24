<script setup lang="ts">
import Modal from '@/components/gros/Modal.vue';
import { useGros } from '@/composables/useGros';
import { useForm } from '@inertiajs/vue3';
import { computed, onMounted, ref } from 'vue';

interface BudgetEdit {
    id: number;
    category_id: number;
    category_ids?: number[];
    name?: string | null;
    limit_amount: number | string;
    period: string;
    spent?: number;
}

interface BudgetTxn {
    id: number;
    category_id: number;
    date: string;
    note: string | null;
    amount: number;
    refunded: number;
}

const props = defineProps<{ budget?: BudgetEdit | null }>();
const emit = defineEmits<{ close: [] }>();

const { categoryTree, primary, primarySoft, eur, catColor, catName, catGlyph, hexToRgba, formatDate, budgetName } = useGros();
const editing = computed(() => !!props.budget);

const txns = ref<BudgetTxn[]>([]);
const txnsLoading = ref(false);
const txnsTotal = computed(() => txns.value.reduce((s, t) => s + t.amount, 0));

const periodLabels: Record<string, string> = { week: 'tento týždeň', month: 'tento mesiac', year: 'tento rok' };

onMounted(async () => {
    if (!props.budget) return;
    txnsLoading.value = true;
    try {
        const r = await fetch(`/budgets/${props.budget.id}/transactions`, {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        });
        txns.value = (await r.json()).transactions ?? [];
    } finally {
        txnsLoading.value = false;
    }
});

// Skupiny výdavkov s ich listami (na optgroupy)
const expenseGroups = computed(() => categoryTree.value.filter((g) => g.type === 'expense'));
const form = useForm<{ category_ids: number[]; name: string; limit_amount: string; period: string }>({
    category_ids: props.budget ? (props.budget.category_ids?.length ? [...props.budget.category_ids] : [props.budget.category_id]) : [],
    name: props.budget?.name ?? '',
    limit_amount: props.budget ? String(props.budget.limit_amount).replace('.', ',') : '',
    period: props.budget?.period ?? 'month',
});

// ── Výber kategórií (viac naraz) ─────────────────────────────────────────
const search = ref('');
const norm = (s: string) =>
    s
        .normalize('NFD')
        .replace(/\p{Diacritic}/gu, '')
        .toLowerCase();
const visibleGroups = computed(() => {
    const q = norm(search.value.trim());
    if (!q) return expenseGroups.value;
    return expenseGroups.value
        .map((g) => (norm(g.name).includes(q) ? g : { ...g, children: g.children.filter((c) => norm(c.name).includes(q)) }))
        .filter((g) => norm(g.name).includes(q) || g.children.length);
});
const isOn = (id: number) => form.category_ids.includes(id);
function toggle(id: number, childIds: number[] = []) {
    if (isOn(id)) {
        form.category_ids = form.category_ids.filter((x) => x !== id);
    } else {
        // celá skupina už obsahuje svoje podkategórie
        form.category_ids = [...form.category_ids.filter((x) => !childIds.includes(x)), id];
    }
}
const namePlaceholder = computed(() => budgetName({ category_id: form.category_ids[0] ?? 0, category_ids: form.category_ids }));

function chipStyle(on: boolean, color: string, implied = false) {
    return {
        display: 'inline-flex',
        alignItems: 'center',
        gap: '5px',
        padding: '6px 10px',
        borderRadius: '10px',
        fontSize: '12.5px',
        fontWeight: 700,
        border: '1.5px solid ' + (on || implied ? color : '#e6e4dc'),
        background: on ? hexToRgba(color, 0.14) : implied ? hexToRgba(color, 0.06) : '#fff',
        color: on || implied ? '#20212e' : '#6a6c7a',
        opacity: implied ? 0.6 : 1,
    };
}

function segStyle(v: string) {
    const active = form.period === v;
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

function submit() {
    form.transform((d) => ({
        ...d,
        name: d.category_ids.length > 1 ? d.name : null,
        limit_amount: parseFloat(String(d.limit_amount).replace(/\s/g, '').replace(',', '.')) || 0,
    })).submit(editing.value ? 'put' : 'post', editing.value ? `/budgets/${props.budget!.id}` : '/budgets', {
        preserveScroll: true,
        onSuccess: () => emit('close'),
    });
}

function destroy() {
    if (props.budget) form.delete(`/budgets/${props.budget.id}`, { preserveScroll: true, onSuccess: () => emit('close') });
}
</script>

<template>
    <Modal :title="editing ? 'Upraviť rozpočet' : 'Nový rozpočet'" @close="emit('close')">
        <div style="margin-bottom: 16px">
            <label class="gros-label">Kategórie</label>
            <input v-model="search" type="text" placeholder="Hľadať kategóriu…" class="gros-input" style="margin-bottom: 8px" />
            <div style="max-height: 250px; overflow-y: auto; border: 1px solid #eceae2; border-radius: 13px; padding: 10px 12px">
                <div v-for="g in visibleGroups" :key="g.id" style="padding: 6px 0">
                    <div style="display: flex; align-items: center; justify-content: space-between; gap: 8px; margin-bottom: 6px">
                        <span style="font-size: 12px; font-weight: 800; color: #8a8c9a">{{ (g.icon ? g.icon + ' ' : '') + g.name }}</span>
                    </div>
                    <div style="display: flex; flex-wrap: wrap; gap: 6px">
                        <button
                            type="button"
                            :style="chipStyle(isOn(g.id), g.color)"
                            @click="
                                toggle(
                                    g.id,
                                    g.children.map((c) => c.id),
                                )
                            "
                        >
                            {{ isOn(g.id) ? '✓ ' : '' }}{{ g.children.length ? 'Celá skupina' : g.name }}
                        </button>
                        <button
                            v-for="c in g.children"
                            :key="c.id"
                            type="button"
                            :disabled="isOn(g.id)"
                            :style="chipStyle(isOn(c.id), c.color || g.color, isOn(g.id))"
                            @click="toggle(c.id)"
                        >
                            {{ isOn(c.id) ? '✓ ' : '' }}{{ (c.icon ? c.icon + ' ' : '') + c.name }}
                        </button>
                    </div>
                </div>
                <div v-if="!visibleGroups.length" style="color: #b0b2bd; font-weight: 600; font-size: 13px; padding: 6px 0">Nič sa nenašlo.</div>
            </div>
            <div style="font-size: 11.5px; color: #b0b2bd; font-weight: 600; margin-top: 6px">
                Vyber jednu alebo viac kategórií — rozpočet sčíta výdavky zo všetkých. Celá skupina zahŕňa aj podkategórie.
            </div>
            <div v-if="form.errors.category_ids" style="font-size: 12px; color: #e8544e; font-weight: 600; margin-top: 4px">
                Vyber aspoň jednu kategóriu.
            </div>
        </div>
        <div v-if="form.category_ids.length > 1" style="margin-bottom: 16px">
            <label class="gros-label">Názov rozpočtu <span style="color: #b0b2bd; font-weight: 600">(nepovinné)</span></label>
            <input v-model="form.name" type="text" maxlength="60" :placeholder="namePlaceholder" class="gros-input" />
        </div>
        <label class="gros-label">Limit</label>
        <div class="gros-amount-wrap" style="margin-bottom: 16px">
            <input v-model="form.limit_amount" type="text" inputmode="decimal" placeholder="0,00" class="gros-amount" />
            <span class="font-display" style="font-weight: 800; font-size: 22px; color: #b8b6ac">€</span>
        </div>
        <label class="gros-label">Obdobie</label>
        <div style="display: flex; gap: 8px; background: #f1efe8; padding: 4px; border-radius: 13px; margin-bottom: 24px">
            <button type="button" :style="segStyle('week')" @click="form.period = 'week'">Týždeň</button>
            <button type="button" :style="segStyle('month')" @click="form.period = 'month'">Mesiac</button>
            <button type="button" :style="segStyle('year')" @click="form.period = 'year'">Rok</button>
        </div>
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
                {{ editing ? 'Uložiť zmeny' : 'Pridať rozpočet' }}
            </button>
        </div>

        <!-- Transakcie, z ktorých sa skladá vyčerpaná suma -->
        <template v-if="editing">
            <div style="height: 1px; background: #f1efe8; margin: 22px 0 16px"></div>
            <div style="display: flex; align-items: baseline; justify-content: space-between; margin-bottom: 10px">
                <div style="font-size: 13px; font-weight: 700; color: #6a6c7a">
                    Vyčerpané — {{ periodLabels[budget!.period] }}
                    <span v-if="txns.length" style="color: #b0b2bd; font-weight: 600">({{ txns.length }})</span>
                </div>
                <div class="font-display" style="font-weight: 800; font-size: 15px">{{ eur(txnsTotal) }}</div>
            </div>

            <div v-if="txnsLoading" style="padding: 18px; text-align: center; color: #b0b2bd; font-weight: 600; font-size: 13px">Načítavam…</div>
            <div v-else-if="!txns.length" style="color: #b0b2bd; font-weight: 600; font-size: 13px; padding: 8px 0">
                Za toto obdobie zatiaľ žiadne výdavky.
            </div>
            <div v-else style="display: flex; flex-direction: column; gap: 2px; max-height: 260px; overflow-y: auto">
                <div v-for="t in txns" :key="t.id" style="display: flex; align-items: center; gap: 10px; padding: 8px 6px; border-radius: 11px">
                    <span
                        style="
                            width: 30px;
                            height: 30px;
                            border-radius: 10px;
                            display: flex;
                            align-items: center;
                            justify-content: center;
                            font-size: 13px;
                            flex-shrink: 0;
                        "
                        :style="{ background: hexToRgba(catColor(t.category_id), 0.14), color: catColor(t.category_id) }"
                        >{{ catGlyph(t.category_id) }}</span
                    >
                    <div style="flex: 1; min-width: 0">
                        <div style="font-size: 13.5px; font-weight: 700; overflow: hidden; text-overflow: ellipsis; white-space: nowrap">
                            {{ t.note || catName(t.category_id) }}
                        </div>
                        <div style="font-size: 11.5px; color: #9a9cab; font-weight: 600">
                            {{ formatDate(t.date) }}
                            <span v-if="t.refunded > 0"> · vrátené {{ eur(t.refunded) }}</span>
                        </div>
                    </div>
                    <div class="font-display" style="font-size: 13.5px; font-weight: 800; white-space: nowrap">{{ eur(t.amount) }}</div>
                </div>
            </div>
        </template>
    </Modal>
</template>
