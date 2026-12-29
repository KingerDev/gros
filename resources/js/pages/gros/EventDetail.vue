<script setup lang="ts">
import AddButton from '@/components/gros/AddButton.vue';
import EventAssignModal from '@/components/gros/EventAssignModal.vue';
import EventModal from '@/components/gros/EventModal.vue';
import LedgerDays from '@/components/gros/LedgerDays.vue';
import MonthlyBars from '@/components/gros/MonthlyBars.vue';
import SplitParts from '@/components/gros/SplitParts.vue';
import TransactionModal from '@/components/gros/TransactionModal.vue';
import TxnTags from '@/components/gros/TxnTags.vue';
import { useGros } from '@/composables/useGros';
import GrosLayout from '@/layouts/GrosLayout.vue';
import { dayName } from '@/lib/days';
import type { TxnPart } from '@/lib/split';
import { Head, Link, router } from '@inertiajs/vue3';
import { ChevronDown, ChevronLeft, Pencil, Split, X } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

interface EventCard {
    id: number;
    name: string;
    starts_on: string;
    ends_on: string;
    days: number;
    budget: number | null;
    color: string;
    icon: string | null;
    note: string | null;
}
interface CatRow {
    category_id: number;
    amount: number;
    count: number;
    children: CatRow[];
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
    /** Rozdelená platba: riadok je celá objednávka, tu sú jej časti. */
    parts?: TxnPart[];
    receipt?: { id: number; status: string } | null;
    refunded_amount: number | string;
    net_amount: number;
    account: { id: number; name: string; color: string } | null;
}

const props = defineProps<{
    event: EventCard;
    total: number;
    count: number;
    per_day: number;
    refunded: number;
    excluded: { count: number; amount: number };
    byCategory: CatRow[];
    byDay: { date: string | null; label: string; amount: number }[];
    byAccount: { account_id: number; name: string; color: string; amount: number; count: number }[];
    transactions: Txn[];
    accounts: { id: number; name: string }[];
}>();

const { eur, catName, catColor, catGlyph, formatRange, inkOf, tintOf } = useGros();

const showEdit = ref(false);
const showAssign = ref(false);
const editTxn = ref<Txn | null>(null);

const daysLabel = computed(() => (props.event.days === 1 ? 'deň' : props.event.days < 5 ? 'dni' : 'dní'));
const budgetPct = computed(() => (props.event.budget ? (props.total / props.event.budget) * 100 : 0));
const budgetLeft = computed(() => (props.event.budget ?? 0) - props.total);

const catMax = computed(() => Math.max(1, ...props.byCategory.map((c) => c.amount)));
const catTotal = computed(() => props.byCategory.reduce((s, c) => s + c.amount, 0) || 1);
const expandedCats = ref<number[]>([]);
function toggleCat(id: number) {
    const i = expandedCats.value.indexOf(id);
    if (i >= 0) expandedCats.value.splice(i, 1);
    else expandedCats.value.push(id);
}

// ── Dni udalosti: klik na stĺpec nechá v zozname len ten deň ─────────────
const picked = ref<number | null>(null);
watch(
    () => props.byDay,
    () => (picked.value = null),
);
const dayBars = computed(() =>
    props.byDay.map((d) => ({
        label: d.date ? `${Number(d.date.slice(8, 10))}. ${Number(d.date.slice(5, 7))}.` : d.label,
        name: d.date ? dayName(d.date) : d.label === 'Vopred' ? 'Zaplatené vopred' : 'Zaplatené potom',
        bars: [{ value: d.amount, color: d.date ? 'var(--g-accent)' : 'var(--g-slate)', title: eur(d.amount) }],
    })),
);
const shown = computed(() => {
    const d = picked.value === null ? null : props.byDay[picked.value];
    if (!d) return props.transactions;
    return props.transactions.filter((t) => {
        const on = t.date.slice(0, 10);
        if (d.date) return on === d.date.slice(0, 10);
        return d.label === 'Vopred' ? on < props.event.starts_on.slice(0, 10) : on > props.event.ends_on.slice(0, 10);
    });
});
const daySum = (list: Txn[]) => eur(list.filter((t) => !t.excluded_from_analytics).reduce((s, t) => s + t.net_amount, 0));

/** Rozsah pre okno priradenia — aj s položkami zaplatenými vopred alebo potom. */
const assignRange = computed(() => {
    const dates = props.transactions.map((t) => t.date.slice(0, 10));
    const from = [props.event.starts_on, ...dates].sort()[0];
    const to = [props.event.ends_on, ...dates].sort().reverse()[0];
    return { from, to };
});

function removeFromEvent(t: Txn) {
    router.patch('/transactions/event', { ids: [t.id], event_id: null }, { preserveScroll: true });
}
</script>

<template>
    <Head :title="event.name" />
    <GrosLayout
        :title="`${event.icon ? event.icon + ' ' : ''}${event.name}`"
        :subtitle="`${formatRange(event.starts_on, event.ends_on)}, ${event.days} ${daysLabel}`"
    >
        <template #action>
            <AddButton label="Vybrať výdavky" @click="showAssign = true" />
        </template>

        <div class="g-page gros-rise">
            <div class="crumbs">
                <Link href="/events" class="back"><ChevronLeft :size="17" :stroke-width="2.4" /> Udalosti</Link>
                <button type="button" class="g-btn" @click="showEdit = true"><Pencil :size="14" :stroke-width="2.2" /> Upraviť udalosť</button>
            </div>

            <div v-if="!transactions.length" class="g-card g-empty">
                <strong>Priraď výdavky</strong>
                <p>Groš ponúkne všetko z {{ formatRange(event.starts_on, event.ends_on) }}. Stačí odškrtnúť, čo s udalosťou nesúvisí.</p>
                <button type="button" class="g-btn primary" @click="showAssign = true">Vybrať výdavky</button>
            </div>

            <template v-else>
                <div class="g-grid">
                    <section class="g-card c7">
                        <p class="g-lead">Spolu</p>
                        <p class="g-hero">{{ eur(total) }}</p>
                        <p class="g-note">
                            {{ eur(per_day) }} na deň<template v-if="refunded > 0">, vrátené {{ eur(refunded) }}</template
                            ><template v-if="excluded.count">, mimo analýzy ešte {{ eur(excluded.amount) }}</template
                            >.
                            <template v-if="event.note">{{ event.note }}</template>
                        </p>

                        <div v-if="event.budget" class="budget">
                            <div class="track">
                                <i
                                    :style="{
                                        width: Math.min(100, budgetPct) + '%',
                                        background: budgetPct > 100 ? 'var(--g-bad-fill)' : 'var(--g-accent)',
                                    }"
                                ></i>
                            </div>
                            <p class="g-note">
                                <span :class="{ 'g-bad': budgetLeft < 0 }">{{
                                    budgetLeft >= 0 ? `Z rozpočtu ostáva ${eur(budgetLeft)}` : `${eur(budgetLeft)} nad rozpočet`
                                }}</span>
                                <span>{{ eur(event.budget) }}</span>
                            </p>
                        </div>

                        <MonthlyBars
                            v-if="byDay.length > 1"
                            style="margin-top: 44px"
                            :items="dayBars"
                            :height="170"
                            :bar-max="34"
                            :active="picked"
                            pickable
                            @pick="picked = picked === $event ? null : $event"
                        />
                    </section>

                    <section class="g-card c5">
                        <div class="g-head"><h2>Na čo to išlo</h2></div>
                        <ul class="cats">
                            <li v-for="c in byCategory" :key="c.category_id">
                                <component
                                    :is="c.children.length ? 'button' : 'div'"
                                    :type="c.children.length ? 'button' : undefined"
                                    class="cat"
                                    :aria-expanded="c.children.length ? expandedCats.includes(c.category_id) : undefined"
                                    @click="c.children.length && toggleCat(c.category_id)"
                                >
                                    <span>
                                        {{ catName(c.category_id) }}
                                        <ChevronDown v-if="c.children.length" :size="14" :class="{ up: expandedCats.includes(c.category_id) }" />
                                    </span>
                                    <span class="pct">{{ Math.round((c.amount / catTotal) * 100) }} %</span>
                                    <b>{{ eur(c.amount) }}</b>
                                    <span class="track"
                                        ><i :style="{ width: (c.amount / catMax) * 100 + '%', background: catColor(c.category_id) }"></i
                                    ></span>
                                </component>
                                <p v-for="ch in expandedCats.includes(c.category_id) ? c.children : []" :key="ch.category_id" class="child">
                                    <span>{{ catName(ch.category_id) }}</span
                                    ><span>{{ eur(ch.amount) }}</span>
                                </p>
                            </li>
                        </ul>
                        <template v-if="byAccount.length > 1">
                            <h3>Z ktorého účtu</h3>
                            <p v-for="a in byAccount" :key="a.account_id" class="child flat">
                                <span>{{ a.name }}</span
                                ><span>{{ eur(a.amount) }}</span>
                            </p>
                        </template>
                    </section>
                </div>

                <p v-if="picked !== null" class="g-note filter">
                    {{ dayBars[picked].name }}. <button type="button" class="g-textlink" @click="picked = null">Ukázať všetky dni</button>
                </p>
                <LedgerDays v-slot="{ item: t }" :items="shown" :total="daySum" :scope="String(picked)">
                    <div
                        class="g-row click"
                        :class="{ faded: t.excluded_from_analytics }"
                        role="button"
                        tabindex="0"
                        @click="editTxn = t"
                        @keydown.enter.self="editTxn = t"
                    >
                        <span v-if="t.parts" class="g-avatar" style="background: var(--g-track); color: var(--g-ink-2)">
                            <Split :size="18" :stroke-width="2.1" />
                        </span>
                        <span
                            v-else
                            class="g-avatar"
                            :style="{ background: tintOf(catColor(t.category_id)), color: inkOf(catColor(t.category_id)) }"
                            >{{ catGlyph(t.category_id) }}</span
                        >
                        <div class="grow">
                            <div class="title">
                                <span class="name">{{ t.note || catName(t.category_id) }}</span>
                                <TxnTags
                                    :source="t.source"
                                    :excluded="t.excluded_from_analytics"
                                    :reason="t.exclusion_reason"
                                    :refunded-amount="Number(t.refunded_amount ?? 0)"
                                    :amount="Number(t.amount)"
                                />
                            </div>
                            <div class="sub">{{ t.note && !t.parts ? catName(t.category_id) + ' · ' : '' }}{{ t.account?.name ?? '—' }}</div>
                            <SplitParts v-if="t.parts" :parts="t.parts" />
                        </div>
                        <button
                            type="button"
                            class="g-icon-btn"
                            title="Vybrať z udalosti (transakcia ostane)"
                            aria-label="Vybrať z udalosti"
                            @click.stop="removeFromEvent(t)"
                        >
                            <X :size="16" :stroke-width="2.2" />
                        </button>
                        <div class="sum">−{{ eur(t.net_amount) }}</div>
                    </div>
                </LedgerDays>
            </template>
        </div>

        <EventModal v-if="showEdit" :event="event" @close="showEdit = false" />
        <EventAssignModal
            v-if="showAssign"
            :event="event"
            :preselect="!transactions.length"
            :from="assignRange.from"
            :to="assignRange.to"
            @close="showAssign = false"
        />
        <TransactionModal v-if="editTxn" :accounts="accounts" :transaction="editTxn" @close="editTxn = null" />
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
.budget {
    margin-top: 16px;
}
.budget .g-note {
    display: flex;
    justify-content: space-between;
    margin-top: 7px;
}
.track {
    display: block;
    height: 8px;
    border-radius: 4px;
    background: var(--g-track);
}
.track i {
    display: block;
    height: 100%;
    border-radius: 4px;
}
.cats {
    display: grid;
    gap: 14px;
    margin-top: 18px;
}
.cat {
    display: grid;
    grid-template-columns: 1fr auto auto;
    gap: 0 12px;
    width: 100%;
    text-align: left;
    font-variant-numeric: tabular-nums;
}
.cat .track {
    grid-column: 1 / -1;
    height: 6px;
    margin-top: 7px;
}
.cat svg {
    display: inline;
    color: var(--g-ink-3);
    transition: transform 0.15s;
}
.cat svg.up {
    transform: rotate(180deg);
}
.cat .pct {
    color: var(--g-ink-3);
}
b {
    font-weight: 600;
}
.child {
    display: flex;
    justify-content: space-between;
    gap: 12px;
    padding: 7px 0 0 14px;
    font-size: 13px;
    color: var(--g-ink-2);
}
.child.flat {
    padding-left: 0;
}
h3 {
    margin-top: 22px;
    padding-top: 16px;
    border-top: 1px solid var(--g-line);
    font-size: 13px;
    font-weight: 600;
}
.filter {
    margin: 16px 4px 0;
}
.title {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 3px 8px;
}
.faded {
    opacity: 0.55;
}
@media (hover: hover) {
    .g-row .g-icon-btn {
        opacity: 0;
    }
    .g-row:hover .g-icon-btn,
    .g-row:focus-within .g-icon-btn {
        opacity: 1;
    }
}
</style>
