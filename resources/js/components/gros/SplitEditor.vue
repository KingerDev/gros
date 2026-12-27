<script setup lang="ts">
// Rozdelenie jednej platby do viacerých kategórií. Dva spôsoby: sumy zadané
// ručne, alebo kategória pri každej položke dokladu.
import CategorySelect from '@/components/gros/CategorySelect.vue';
import { useGros } from '@/composables/useGros';
import { fromCents, partsFromItems, toCents, type SplitItem, type SplitPayload, type SplitRow, type TxnPart } from '@/lib/split';
import { Plus, X } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

const props = defineProps<{
    /** Celá suma platby, ako je napísaná v poli. */
    total: string;
    /** Doterajšie časti (úprava už rozdelenej platby). */
    existing: TxnPart[];
    /** Doklad, z ktorého sa dajú vypísať položky. */
    receiptId: number | null;
    /** Kategória vybraná pred rozdelením. */
    categoryId: number | null;
    error?: string | null;
}>();
const model = defineModel<SplitPayload[] | null>({ required: true });

const { eur, catName, catColor, num } = useGros();

// Len raz pri otvorení: rodič posiela pri každom prekreslení nové pole a návrh
// z položiek by sa s ním prepočítaval donekonečna.
const existing = props.existing;

const total = computed(() => toCents(props.total));
const mode = ref<'manual' | 'items'>(props.receiptId && !existing.length ? 'items' : 'manual');

// ── Ručne ───────────────────────────────────────────────────────────────
let nextKey = 0;
const row = (r: Partial<SplitRow> = {}): SplitRow => ({ id: null, category_id: null, amount: '', note: '', item_ids: [], ...r, key: nextKey++ });
const rows = ref<SplitRow[]>(
    existing.length
        ? existing.map((p) => row({ id: p.id, category_id: p.category_id, amount: fromCents(toCents(p.amount)), note: p.split_note ?? '' }))
        : [row({ category_id: props.categoryId }), row()],
);

const largest = () => rows.value.reduce((best, r) => (toCents(r.amount) > toCents(best.amount) ? r : best), rows.value[0]);
/** Časť, ktorá si sama berie zvyšok — kým do nej používateľ nenapíše sumu. */
const autoKey = ref<number | null>(largest().key);

const others = computed(() => rows.value.filter((r) => r.key !== autoKey.value).reduce((s, r) => s + toCents(r.amount), 0));
const rest = computed(() => total.value - others.value);
const centsOf = (r: SplitRow) => (r.key === autoKey.value ? rest.value : toCents(r.amount));
const shownAmount = (r: SplitRow) => (r.key === autoKey.value ? (rest.value > 0 ? fromCents(rest.value) : '') : r.amount);

function typeAmount(r: SplitRow, value: string) {
    if (r.key === autoKey.value) autoKey.value = null;
    r.amount = value;
}
function restToLargest() {
    autoKey.value = largest().key;
}
function removeRow(r: SplitRow) {
    rows.value = rows.value.filter((x) => x !== r);
    if (r.key === autoKey.value) restToLargest();
}

/** Čo ešte nesedí s celou sumou. */
const mismatch = computed(() => {
    if (!total.value) return 'Najprv zadaj celú sumu.';
    if (rest.value === 0 && autoKey.value === null) return null;
    if (rest.value < 0) return `Časti sú spolu o ${eur(-rest.value / 100)} viac než celá suma.`;
    if (autoKey.value !== null) return rest.value === 0 ? 'Na jednu časť už nič neostalo.' : null;
    return `Zostáva rozdeliť ${eur(rest.value / 100)}.`;
});

// ── Podľa položiek dokladu ──────────────────────────────────────────────
const items = ref<SplitItem[]>([]);
const loading = ref(false);
const usable = computed(() => items.value.filter((i) => !i.spread));
const byItems = computed(() => partsFromItems(items.value, total.value, existing));

async function loadItems() {
    const id = props.receiptId;
    if (!id) return;
    loading.value = true;
    try {
        const r = await fetch(`/receipts/${id}/split`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        const list = r.ok ? ((await r.json()).items as SplitItem[]) : [];
        if (id !== props.receiptId) return;
        items.value = list.map((i) => ({ ...i, category_id: i.category_id ?? props.categoryId }));
    } catch {
        items.value = [];
    } finally {
        loading.value = false;
    }
    if (!usable.value.length) mode.value = 'manual';
}
watch(
    () => props.receiptId,
    (id) => {
        items.value = [];
        if (id && mode.value === 'items') void loadItems();
        else if (!id && mode.value === 'items') mode.value = 'manual';
    },
    { immediate: true },
);

function useItems() {
    mode.value = 'items';
    if (!items.value.length) void loadItems();
}
/** Návrh z položiek sa prenesie do súm, ktoré sa dajú prepísať. */
function useManual() {
    const parts = byItems.value.parts;
    if (parts.length > 1) {
        rows.value = parts.map((p) => row({ id: p.id, category_id: p.category_id, amount: fromCents(toCents(p.amount)), item_ids: p.item_ids }));
        restToLargest();
    }
    mode.value = 'manual';
}

// ── Čo sa uloží ─────────────────────────────────────────────────────────
const payload = computed<SplitPayload[]>(() =>
    mode.value === 'items'
        ? byItems.value.parts
        : rows.value.map((r) => ({
              id: r.id,
              category_id: r.category_id,
              amount: Math.max(0, centsOf(r)) / 100,
              split_note: r.note.trim() || null,
              item_ids: r.item_ids,
          })),
);
watch(payload, (v) => (model.value = v), { immediate: true });
</script>

<template>
    <div class="split g-tile">
        <p v-if="mode === 'items' && loading" class="g-note">Pripravujem položky z dokladu…</p>

        <template v-else-if="mode === 'items'">
            <ul class="items">
                <li v-for="i in usable" :key="i.id">
                    <span class="what">
                        {{ i.name }}<small v-if="i.quantity !== 1"> {{ num(i.quantity, Number.isInteger(i.quantity) ? 0 : 3) }}×</small>
                    </span>
                    <span class="cost">{{ eur(i.total) }}</span>
                    <CategorySelect v-model="i.category_id" type="expense" class="cat" />
                </li>
            </ul>
            <dl v-if="byItems.parts.length > 1">
                <div v-for="p in byItems.parts" :key="p.category_id ?? 0">
                    <dt><i :style="{ background: catColor(p.category_id) }"></i>{{ p.category_id ? catName(p.category_id) : 'Bez kategórie' }}</dt>
                    <dd>{{ eur(p.amount) }}</dd>
                </div>
            </dl>
            <p v-else class="g-note">Všetko je v jednej kategórii, platba sa nerozdelí.</p>
            <p v-if="byItems.parts.length > 1 && (byItems.spread || byItems.difference)" class="g-note">
                V najväčšej časti
                {{
                    [
                        byItems.spread ? `je aj doprava, zľavy a zálohy (${eur(byItems.spread / 100)})` : '',
                        byItems.difference ? `je aj rozdiel medzi platbou a dokladom (${eur(byItems.difference / 100)})` : '',
                    ]
                        .filter(Boolean)
                        .join(' a ')
                }}.
            </p>
            <button type="button" class="g-textlink" @click="useManual">Zadať sumy ručne</button>
        </template>

        <template v-else>
            <div v-for="r in rows" :key="r.key" class="part" :class="{ removable: rows.length > 2 }">
                <CategorySelect v-model="r.category_id" type="expense" class="cat" />
                <label class="amount" :class="{ auto: r.key === autoKey }" :title="r.key === autoKey ? 'Zvyšok do celej sumy' : undefined">
                    <input
                        :value="shownAmount(r)"
                        type="text"
                        inputmode="decimal"
                        placeholder="0,00"
                        :aria-label="r.key === autoKey ? 'Suma časti (zvyšok)' : 'Suma časti'"
                        @input="typeAmount(r, ($event.target as HTMLInputElement).value)"
                    />
                    €
                </label>
                <button v-if="rows.length > 2" type="button" class="g-icon-btn" aria-label="Odobrať časť" @click="removeRow(r)">
                    <X :size="15" :stroke-width="2.4" />
                </button>
                <input v-model="r.note" class="note" type="text" maxlength="191" placeholder="Čo to bolo (nepovinné)" aria-label="Čo to bolo" />
            </div>
            <div class="foot">
                <button type="button" class="g-btn" @click="rows.push(row())"><Plus :size="14" :stroke-width="2.4" /> Pridať časť</button>
                <button v-if="receiptId" type="button" class="g-textlink" @click="useItems">Rozdeliť podľa položiek dokladu</button>
            </div>
            <p v-if="mismatch" class="warn">
                {{ mismatch }}
                <button v-if="total && rest > 0 && autoKey === null" type="button" class="g-textlink" @click="restToLargest">
                    Pripočítať k najväčšej časti
                </button>
            </p>
        </template>

        <p v-if="error" class="bad">{{ error }}</p>
    </div>
</template>

<style scoped>
.split {
    display: grid;
    gap: 12px;
    padding: 12px;
    margin-bottom: 18px;
}
/* výber kategórie je tu v riadku, nie samostatné pole */
.cat :deep(.gros-select) {
    padding: 8px 10px;
    border-radius: 11px;
    font-size: 13px;
    background-color: var(--g-card);
}
.items {
    display: grid;
    gap: 12px;
}
.items li {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    gap: 6px 12px;
    font-size: 13px;
}
.items .cat {
    grid-column: 1 / -1;
}
.what {
    font-weight: 600;
    overflow-wrap: anywhere;
}
small {
    color: var(--g-ink-3);
    font-weight: 500;
}
.cost,
dd {
    font-weight: 600;
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
}
dl {
    display: grid;
    gap: 6px;
    padding-top: 12px;
    border-top: 1px solid var(--g-line);
    font-size: 13px;
}
dl div {
    display: flex;
    justify-content: space-between;
    gap: 12px;
}
dt i {
    display: inline-block;
    width: 8px;
    height: 8px;
    margin-right: 8px;
    border-radius: 50%;
}
.part {
    display: grid;
    grid-template-columns: minmax(0, 1fr) 104px;
    gap: 6px;
    align-items: center;
}
.part.removable {
    grid-template-columns: minmax(0, 1fr) 104px 30px;
}
.part .g-icon-btn {
    width: 30px;
    height: 30px;
}
.amount {
    display: flex;
    align-items: center;
    gap: 5px;
    padding: 0 10px;
    border-radius: 11px;
    border: 1.5px solid var(--g-line);
    background: var(--g-card);
    color: var(--g-ink-3);
    font-size: 13px;
}
.amount:focus-within {
    border-color: var(--g-accent);
}
.amount input {
    width: 100%;
    min-width: 0;
    padding: 9px 0;
    border: 0;
    background: none;
    color: var(--g-ink);
    font-size: 14px;
    font-weight: 600;
    text-align: right;
    font-variant-numeric: tabular-nums;
    outline: none;
    box-shadow: none;
}
.amount.auto input:not(:focus) {
    color: var(--g-ink-3);
}
.note {
    grid-column: 1 / -1;
    padding: 4px 10px;
    border: 0;
    background: none;
    color: var(--g-ink-2);
    font-size: 12.5px;
    font-weight: 500;
    outline: none;
    box-shadow: none;
}
.note::placeholder {
    color: var(--g-ink-4);
}
.foot {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px 14px;
}
.g-textlink {
    justify-self: start;
    font-size: 12.5px;
    font-weight: 500;
    color: var(--g-ink-2);
}
.warn,
.bad {
    font-size: 12.5px;
    font-weight: 600;
}
.warn {
    color: var(--g-warn);
}
.bad {
    color: var(--g-bad);
}
</style>
