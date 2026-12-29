<script setup lang="ts">
import AccountModal from '@/components/gros/AccountModal.vue';
import AddButton from '@/components/gros/AddButton.vue';
import TimeChart from '@/components/gros/TimeChart.vue';
import TxnLedger from '@/components/gros/TxnLedger.vue';
import { useGros } from '@/composables/useGros';
import GrosLayout from '@/layouts/GrosLayout.vue';
import { addDays, dayName, daysBetween, today } from '@/lib/days';
import { effectOn, type Txn } from '@/lib/txn';
import { Head, Link } from '@inertiajs/vue3';
import { ChevronLeft, Pencil } from 'lucide-vue-next';
import { computed, ref } from 'vue';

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
    receiptlessCategoryIds: number[];
    itemCategories: Record<string, string>;
    itemCategoryGroups: { label: string; options: { key: string; label: string }[] }[];
    income: number;
    expense: number;
    net: number;
    transfersIn: number;
    transfersOut: number;
}>();

const { eur, eurS, formatDate } = useGros();

/** O koľko transakcia zmenila zostatok tohto účtu. */
const effect = (t: Txn) => effectOn(t, props.account.id);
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

const editAccount = ref(false);
const ledger = ref<InstanceType<typeof TxnLedger> | null>(null);
</script>

<template>
    <Head :title="account.name" />
    <GrosLayout :title="account.name" :subtitle="account.type === account.name ? '' : account.type">
        <template #action>
            <AddButton label="Pridať sem" @click="ledger?.openNew()" />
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

            <TxnLedger
                ref="ledger"
                :items="transactions"
                :all="transactions"
                :total="daySum"
                :account-id="account.id"
                :accounts="accounts"
                :receiptless-category-ids="receiptlessCategoryIds"
                :item-categories="itemCategories"
                :item-category-groups="itemCategoryGroups"
            />

            <div v-if="!transactions.length" class="g-card g-empty" style="margin-top: 14px">
                <strong>Na tomto účte sa ešte nič nestalo</strong>
                <p>Po prvej transakcii tu uvidíš, ako sa zostatok vyvíja.</p>
                <button type="button" class="g-btn primary" @click="ledger?.openNew()">Pridať transakciu</button>
            </div>
        </div>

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
</style>
