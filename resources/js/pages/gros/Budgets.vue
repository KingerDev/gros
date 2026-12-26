<script setup lang="ts">
import AddButton from '@/components/gros/AddButton.vue';
import BudgetModal from '@/components/gros/BudgetModal.vue';
import { useGros } from '@/composables/useGros';
import GrosLayout from '@/layouts/GrosLayout.vue';
import { Head } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

interface Budget {
    id: number;
    category_id: number;
    category_ids: number[];
    name: string | null;
    limit_amount: number;
    period: string;
    spent: number;
    projected: number;
    elapsed: number;
    total: number;
    is_group: boolean;
}

const props = defineProps<{
    budgets: Budget[];
    totals: { limit: number; spent: number; overCount: number };
}>();

const { eur, catName, catColor, catGlyph, budgetName, inkOf, tintOf } = useGros();

const PERIODS = [
    { key: 'month', lead: 'Do konca mesiaca ostáva', title: 'Mesačné' },
    { key: 'week', lead: 'Do konca týždňa ostáva', title: 'Týždenné' },
    { key: 'year', lead: 'Do konca roka ostáva', title: 'Ročné' },
];
const pct = (b: Budget) => (b.limit_amount > 0 ? (b.spent / b.limit_amount) * 100 : b.spent > 0 ? 100 : 0);
/** Kde by čerpanie malo byť dnes, keby sa míňalo rovnomerne. */
const pacePct = (b: Budget) => Math.min(100, (b.elapsed / b.total) * 100);
const daysLeft = (b: Budget) => Math.max(1, Math.round(b.total - b.elapsed) + 1);

type State = 'over' | 'risk' | 'ok';
/** V prvých dňoch obdobia tempo nič nehovorí (jeden nákup vyzerá ako tridsať). */
function state(b: Budget): State {
    if (b.spent > b.limit_amount + 0.005) return 'over';
    return b.elapsed / b.total >= 0.15 && b.projected > b.limit_amount * 1.02 && pct(b) > pacePct(b) ? 'risk' : 'ok';
}
const FILL: Record<State, string> = { over: 'var(--g-bad-fill)', risk: 'var(--g-warn-fill)', ok: 'var(--g-accent)' };
function verdict(b: Budget): string {
    const s = state(b);
    const left = b.limit_amount - b.spent;
    if (s === 'over') return `Prekročené o ${eur(-left)}`;
    if (s === 'risk') return `Týmto tempom prekročíš o ${eur(b.projected - b.limit_amount)}`;
    if (left < 0.005) return 'Vyčerpané presne';
    return `Na deň vychádza ${eur(left / daysLeft(b))}`;
}

/** Pod názvom: čo všetko rozpočet pokrýva. */
function scope(b: Budget): string {
    const n = b.category_ids.length;
    if (n > 1) return b.name ? b.category_ids.map((id) => catName(id)).join(', ') : `${n} kategórie`;
    return b.is_group ? 'celá skupina' : '';
}

// Týždenný a ročný limit sa nedajú sčítať — každé obdobie má vlastný súčet.
const groups = computed(() =>
    PERIODS.map((p) => {
        const list = props.budgets.filter((b) => b.period === p.key).sort((a, b) => pct(b) - pct(a));
        const limit = list.reduce((s, b) => s + b.limit_amount, 0);
        const spent = list.reduce((s, b) => s + b.spent, 0);
        return { ...p, list, limit, spent, left: limit - spent, days: list[0] ? daysLeft(list[0]) : 0 };
    }).filter((g) => g.list.length),
);
const trouble = computed(() => props.budgets.filter((b) => state(b) !== 'ok').length);
const days = (n: number) => (n === 1 ? 'posledný deň' : n < 5 ? `${n} dni` : `${n} dní`);

const modalOpen = ref(false);
const editBudget = ref<Budget | null>(null);
function openNew() {
    editBudget.value = null;
    modalOpen.value = true;
}
function openEdit(b: Budget) {
    editBudget.value = b;
    modalOpen.value = true;
}
</script>

<template>
    <Head title="Rozpočty" />
    <GrosLayout title="Rozpočty" subtitle="Koľko ešte ostáva a či to vydrží">
        <template #action>
            <AddButton label="Pridať rozpočet" @click="openNew" />
        </template>

        <div class="g-page gros-rise">
            <div v-if="!budgets.length" class="g-card g-empty">
                <strong>Zatiaľ žiadny rozpočet</strong>
                <p>Vyber kategóriu, kde míňaš viac, než chceš, a daj jej limit. Groš ťa upozorní skôr, než ho prekročíš.</p>
                <button type="button" class="g-btn primary" @click="openNew">Pridať rozpočet</button>
            </div>

            <template v-else>
                <section class="g-card">
                    <div class="sums">
                        <div v-for="(g, i) in groups" :key="g.key">
                            <p class="g-lead">{{ g.lead }}</p>
                            <p :class="[i ? 'g-figure' : 'g-hero', { 'g-bad': g.left < 0 }]">{{ (g.left < 0 ? '−' : '') + eur(g.left) }}</p>
                            <p class="g-note">z {{ eur(g.limit) }} · {{ days(g.days) }}</p>
                        </div>
                    </div>
                    <p class="legend g-note">
                        <span class="tick" aria-hidden="true"></span> Čiarka ukazuje, kde by čerpanie bolo dnes pri rovnomernom míňaní.
                        <template v-if="trouble">
                            {{ trouble === 1 ? 'Jeden rozpočet potrebuje' : `${trouble} rozpočty potrebujú` }} pozornosť.
                        </template>
                    </p>
                </section>

                <section v-for="g in groups" :key="g.key" class="g-card list">
                    <h2 v-if="groups.length > 1" class="g-h2">{{ g.title }}</h2>
                    <button v-for="b in g.list" :key="b.id" type="button" class="g-row budget" @click="openEdit(b)">
                        <span class="g-avatar" :style="{ background: tintOf(catColor(b.category_id)), color: inkOf(catColor(b.category_id)) }">{{
                            catGlyph(b.category_id)
                        }}</span>
                        <span class="grow">
                            <span class="line">
                                <span class="name">{{ budgetName(b) }}</span>
                                <span class="nums"
                                    ><b>{{ eur(b.spent) }}</b> z {{ eur(b.limit_amount) }}</span
                                >
                            </span>
                            <span class="track">
                                <i
                                    v-if="state(b) === 'risk'"
                                    class="ghost"
                                    :style="{ width: Math.min(100, (b.projected / b.limit_amount) * 100) + '%' }"
                                ></i>
                                <i :style="{ width: Math.min(100, pct(b)) + '%', background: FILL[state(b)] }"></i>
                                <em v-if="pacePct(b) < 100" :style="{ left: pacePct(b) + '%' }"></em>
                            </span>
                            <span class="line">
                                <span class="sub">{{ scope(b) }}</span>
                                <span class="sub" :class="{ 'g-bad': state(b) === 'over', 'g-warn': state(b) === 'risk' }">{{ verdict(b) }}</span>
                            </span>
                        </span>
                    </button>
                </section>
            </template>
        </div>

        <BudgetModal v-if="modalOpen" :budget="editBudget" @close="modalOpen = false" />
    </GrosLayout>
</template>

<style scoped>
.sums {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-end;
    gap: 18px 48px;
}
.legend {
    margin-top: 18px;
}
.tick {
    display: inline-block;
    width: 2px;
    height: 12px;
    margin-right: 5px;
    border-radius: 1px;
    background: var(--g-ink);
    vertical-align: -2px;
}
.list {
    margin-top: 14px;
    padding: 8px;
}
.list h2 {
    padding: 12px 10px 6px;
}
.budget {
    padding: 14px 10px;
}
.line {
    display: flex;
    flex-wrap: wrap;
    align-items: baseline;
    justify-content: space-between;
    gap: 0 14px;
}
.nums {
    font-size: 13px;
    color: var(--g-ink-3);
    font-variant-numeric: tabular-nums;
}
.nums b {
    font-size: 15px;
    font-weight: 600;
    color: var(--g-ink);
}
.track {
    position: relative;
    display: block;
    height: 10px;
    margin: 8px 0 7px;
    border-radius: 5px;
    background: var(--g-track);
}
.track i {
    position: absolute;
    inset: 0 auto 0 0;
    border-radius: 5px;
    transition: width 0.4s;
}
.track .ghost {
    background: var(--g-warn-fill);
    opacity: 0.28;
}
.track em {
    position: absolute;
    top: -3px;
    bottom: -3px;
    width: 2px;
    border-radius: 1px;
    background: var(--g-ink);
}
</style>
