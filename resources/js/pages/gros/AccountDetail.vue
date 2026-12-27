<script setup lang="ts">
import AccountModal from '@/components/gros/AccountModal.vue';
import AddButton from '@/components/gros/AddButton.vue';
import LedgerDays from '@/components/gros/LedgerDays.vue';
import SplitParts from '@/components/gros/SplitParts.vue';
import TimeChart from '@/components/gros/TimeChart.vue';
import TransactionModal from '@/components/gros/TransactionModal.vue';
import TxnTags from '@/components/gros/TxnTags.vue';
import { useGros } from '@/composables/useGros';
import GrosLayout from '@/layouts/GrosLayout.vue';
import { addDays, dayName, daysBetween, today } from '@/lib/days';
import type { TxnPart } from '@/lib/split';
import { Head, Link } from '@inertiajs/vue3';
import { ArrowLeftRight, ChevronLeft, Pencil, Split } from 'lucide-vue-next';
import { computed, ref } from 'vue';

interface AccountRef {
    id: number;
    name: string;
    color: string;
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
    receipt?: { id: number; status: string } | null;
    refunded_amount: number | string;
    account: AccountRef | null;
    to_account: AccountRef | null;
}
interface Account {
    id: number;
    name: string;
    type: string;
    balance: number | string;
    color: string;
}

const props = defineProps<{
    account: Account;
    transactions: Txn[];
    accounts: { id: number; name: string }[];
    income: number;
    expense: number;
    net: number;
    transfersIn: number;
    transfersOut: number;
}>();

const { eur, eurS, catName, catColor, catGlyph, formatDate, inkOf, tintOf } = useGros();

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
    if (t.type === 'transfer') return t.account_id === props.account.id ? `Na účet ${t.to_account?.name ?? '—'}` : `Z účtu ${t.account?.name ?? '—'}`;
    if (t.refund_for_id)
        return `Vrátenie k nákupu ${purchaseName(t)}${t.refund_for ? ` (${eur(Number(t.refund_for.amount))}, ${formatDate(t.refund_for.date)})` : ''}`;
    return t.note && !t.parts ? catName(t.category_id) : '';
}

/** O koľko transakcia zmenila zostatok tohto účtu. */
function effect(t: Txn): number {
    const amount = Number(t.amount);
    if (t.type === 'transfer') return t.account_id === props.account.id ? -amount : amount;
    return t.type === 'income' ? amount : -amount;
}
const signed = (n: number) => (n > 0 ? '+' : n < 0 ? '−' : '') + eur(n);
const daySum = (list: Txn[]) => signed(list.reduce((s, t) => s + effect(t), 0));

// ── Zostatok spätne v čase ───────────────────────────────────────────────
// Od dnešného zostatku sa odpočítavajú transakcie; pri dlhej histórii po týždňoch.
const RANGES = [
    { key: 90, label: '3M' },
    { key: 365, label: '1R' },
    { key: 0, label: 'Celé' },
];
const range = ref(90);
const first = computed(() => props.transactions[props.transactions.length - 1]?.date.slice(0, 10) ?? today());
const ranges = computed(() => {
    const age = daysBetween(first.value, today());
    return RANGES.filter((r) => r.key === 0 || r.key < age);
});
const span = computed(() => {
    const age = Math.max(1, daysBetween(first.value, today()));
    return range.value && range.value < age ? range.value : age;
});
const points = computed(() => {
    const step = span.value > 120 ? 7 : 1;
    const count = Math.ceil(span.value / step);
    const out: { date: string; label: string; value: number }[] = [];
    let balance = Number(props.account.balance);
    let i = 0;
    for (let k = 0; k <= count; k++) {
        const date = addDays(today(), -k * step);
        // transakcie po tomto dni sa v ňom ešte nestali; budúce už v zostatku sú
        while (k > 0 && i < props.transactions.length && props.transactions[i].date.slice(0, 10) > date) balance -= effect(props.transactions[i++]);
        const [y, m, d] = date.split('-').map(Number);
        out.push({ date, label: span.value > 365 ? `${m}/${y}` : `${d}. ${m}.`, value: Math.round(balance * 100) / 100 });
    }
    return out.reverse();
});
const hover = ref<number | null>(null);
const picked = ref<[number, number] | null>(null);
const shown = computed(() => {
    const all = points.value;
    if (picked.value) {
        const [a, b] = picked.value;
        return { when: `${formatDate(all[a].date)} – ${formatDate(all[b].date)}`, value: all[b].value, change: all[b].value - all[a].value };
    }
    const at = hover.value ?? all.length - 1;
    return { when: hover.value === null ? 'Zostatok dnes' : dayName(all[at].date), value: all[at].value, change: all[at].value - all[0].value };
});

const hasTransfers = computed(() => props.transfersIn > 0 || props.transfersOut > 0);

const showModal = ref(false);
const editAccount = ref(false);
const editTxn = ref<Txn | null>(null);
function addHere() {
    editTxn.value = null;
    showModal.value = true;
}
function editRow(t: Txn) {
    editTxn.value = t;
    showModal.value = true;
}
</script>

<template>
    <Head :title="account.name" />
    <GrosLayout :title="account.name" :subtitle="account.type === account.name ? '' : account.type">
        <template #action>
            <AddButton label="Pridať sem" @click="addHere" />
        </template>

        <div class="g-page gros-rise">
            <div class="crumbs">
                <Link href="/accounts" class="back"><ChevronLeft :size="17" :stroke-width="2.4" /> Účty</Link>
                <button type="button" class="g-btn" @click="editAccount = true"><Pencil :size="14" :stroke-width="2.2" /> Upraviť účet</button>
            </div>

            <section class="g-card">
                <div class="top">
                    <div aria-live="off">
                        <p class="g-lead">{{ shown.when }}</p>
                        <p class="g-hero" :class="{ 'g-bad': shown.value < 0 }">{{ eurS(shown.value) }}</p>
                        <p v-if="points.length > 1" class="g-note">
                            <span :class="shown.change < 0 ? 'g-bad' : 'g-good'">{{ signed(shown.change) }}</span>
                            {{ picked ? 'vo vybranom úseku' : `od ${formatDate(points[0].date)}` }}
                        </p>
                    </div>
                    <div v-if="ranges.length > 1" class="g-chips">
                        <button v-for="r in ranges" :key="r.key" type="button" class="g-chip" :class="{ on: range === r.key }" @click="range = r.key">
                            {{ r.label }}
                        </button>
                    </div>
                </div>
                <TimeChart
                    v-if="transactions.length && points.length > 1"
                    v-model:hover="hover"
                    v-model:span="picked"
                    :points="points"
                    :height="210"
                    :name="`Zostatok účtu ${account.name}`"
                    :describe="(i) => `${formatDate(points[i].date)}\n${eurS(points[i].value)}`"
                />
                <p v-if="transactions.length" class="g-note foot">
                    Staršie zostatky sú dopočítané z transakcií, ručné opravy zostatku v nich nie sú.
                </p>
            </section>

            <section v-if="transactions.length" class="g-card totals">
                <div class="g-stats">
                    <div>
                        <p>Príjmy</p>
                        <p class="g-figure">{{ eur(income) }}</p>
                    </div>
                    <div>
                        <p>Výdavky</p>
                        <p class="g-figure">{{ eur(expense) }}</p>
                    </div>
                    <div v-if="hasTransfers">
                        <p>Prevody sem</p>
                        <p class="g-figure">{{ eur(transfersIn) }}</p>
                    </div>
                    <div v-if="hasTransfers">
                        <p>Prevody odtiaľto</p>
                        <p class="g-figure">{{ eur(transfersOut) }}</p>
                    </div>
                    <div>
                        <p>Spolu za celý čas</p>
                        <p class="g-figure" :class="{ 'g-bad': net + transfersIn - transfersOut < 0 }">
                            {{ eurS(net + transfersIn - transfersOut) }}
                        </p>
                    </div>
                </div>
            </section>

            <LedgerDays v-slot="{ item: t }" :items="transactions" :total="daySum">
                <button type="button" class="g-row" @click="editRow(t)">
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
                    <span class="grow">
                        <span class="title">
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
                        </span>
                        <span v-if="rowSub(t)" class="sub">{{ rowSub(t) }}</span>
                        <SplitParts v-if="t.parts" :parts="t.parts" />
                    </span>
                    <span class="sum" :class="{ 'g-good': effect(t) > 0 }">{{ signed(effect(t)) }}</span>
                </button>
            </LedgerDays>

            <div v-if="!transactions.length" class="g-card g-empty" style="margin-top: 14px">
                <strong>Na tomto účte sa ešte nič nestalo</strong>
                <p>Po prvej transakcii tu uvidíš, ako sa zostatok vyvíja.</p>
                <button type="button" class="g-btn primary" @click="addHere">Pridať transakciu</button>
            </div>
        </div>

        <TransactionModal v-if="showModal" :accounts="accounts" :preset-account-id="account.id" :transaction="editTxn" @close="showModal = false" />
        <AccountModal v-if="editAccount" :account="account" @close="editAccount = false" />
    </GrosLayout>
</template>

<style scoped>
.crumbs {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 12px;
}
.back {
    display: flex;
    align-items: center;
    gap: 5px;
    padding: 6px 8px 6px 0;
    color: var(--g-ink-2);
    font-weight: 600;
}
.back:hover {
    color: var(--g-ink);
}
.top {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-start;
    justify-content: space-between;
    gap: 14px;
    margin-bottom: 14px;
}
.foot {
    margin-top: 12px;
}
.totals {
    margin-top: 14px;
}
.title {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 3px 8px;
}
.sub {
    display: block;
}
</style>
