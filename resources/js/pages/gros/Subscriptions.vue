<script setup lang="ts">
import AddButton from '@/components/gros/AddButton.vue';
import ConfirmDelete from '@/components/gros/ConfirmDelete.vue';
import MonthlyBars from '@/components/gros/MonthlyBars.vue';
import PaymentCalendar from '@/components/gros/PaymentCalendar.vue';
import SubscriptionModal from '@/components/gros/SubscriptionModal.vue';
import { useGros } from '@/composables/useGros';
import GrosLayout from '@/layouts/GrosLayout.vue';
import { daysBetween, parseDay, today } from '@/lib/days';
import { isoDate } from '@/lib/quickEntry';
import { Head, router } from '@inertiajs/vue3';
import { computed, onMounted, ref } from 'vue';

interface Subscription {
    id: number;
    name: string;
    amount: number | string;
    cycle: string;
    next_payment: string;
    color: string;
    account_id: number | null;
    category_id: number | null;
}

const props = defineProps<{
    subscriptions: Subscription[];
    accounts: { id: number; name: string }[];
    totals: { monthly: number; yearly: number; count: number };
}>();

const { eur, formatDate, inkOf, tintOf } = useGros();

// ── Platby na 12 mesiacov dopredu ───────────────────────────────────────
const fmtMonth = new Intl.DateTimeFormat('sk-SK', { month: 'long', year: 'numeric' });
const fmtShort = new Intl.DateTimeFormat('sk-SK', { month: 'short' });
const now = parseDay(today());
const months = Array.from({ length: 12 }, (_, i) => {
    const d = new Date(now.getFullYear(), now.getMonth() + i, 1);
    return { key: isoDate(d).slice(0, 7), short: fmtShort.format(d), name: fmtMonth.format(d) };
});

/** Dátum o N mesiacov; 31. sa v kratšom mesiaci platí posledný deň. */
function shiftMonths(iso: string, n: number): string {
    const d = parseDay(iso);
    const last = new Date(d.getFullYear(), d.getMonth() + n + 1, 0).getDate();
    return isoDate(new Date(d.getFullYear(), d.getMonth() + n, Math.min(d.getDate(), last)));
}
const payments = computed(() =>
    props.subscriptions.flatMap((s) => {
        const out: { id: number; name: string; amount: number; date: string; color: string; yearly: boolean }[] = [];
        const step = s.cycle === 'yearly' ? 12 : 1;
        for (let n = 0; n < 24; n += step) {
            const date = shiftMonths(s.next_payment, n);
            if (date.slice(0, 7) > months[11].key) break;
            out.push({ id: s.id, name: s.name, amount: Number(s.amount), date, color: s.color, yearly: step === 12 });
        }
        return out;
    }),
);
const byMonth = computed(() =>
    months.map((m) => {
        const list = payments.value.filter((p) => p.date.slice(0, 7) === m.key);
        return { ...m, list, sum: list.reduce((s, p) => s + p.amount, 0), yearly: list.filter((p) => p.yearly) };
    }),
);
const bars = computed(() =>
    byMonth.value.map((m) => ({
        label: m.short,
        name: m.name,
        bars: [
            {
                value: m.sum,
                color: 'var(--g-accent)',
                title: eur(m.sum) + (m.yearly.length ? `, z toho ročné ${m.yearly.map((p) => p.name).join(', ')}` : ''),
            },
        ],
    })),
);
// tento mesiac, a keď je už všetko zaplatené, najbližší s platbou
const picked = ref<number | null>(null);
const month = computed(() => {
    const i = picked.value ?? byMonth.value.findIndex((m) => m.list.length);
    return { index: Math.max(0, i), ...byMonth.value[Math.max(0, i)] };
});
const dearest = computed(() => byMonth.value.reduce((a, b) => (b.sum > a.sum + 0.005 ? b : a), byMonth.value[0]));
const uneven = computed(() => dearest.value.yearly.length > 0 && dearest.value.sum > props.totals.monthly * 1.15);

const active = ref<number | null>(null);
const sorted = computed(() => [...props.subscriptions].sort((a, b) => a.next_payment.localeCompare(b.next_payment)));
const perYear = (s: Subscription) => Number(s.amount) * (s.cycle === 'yearly' ? 1 : 12);
function when(iso: string): string {
    const d = daysBetween(today(), iso.slice(0, 10));
    if (d < 0) return `mala prísť ${formatDate(iso)}`;
    if (d === 0) return 'dnes';
    if (d === 1) return 'zajtra';
    return d < 5 ? `o ${d} dni` : d <= 31 ? `o ${d} dní` : formatDate(iso);
}

const modalOpen = ref(false);
const editSub = ref<Subscription | null>(null);

// Z prehľadu („nie je v Predplatnom") príde platba v adrese: otvorí sa
// predvyplnené nové predplatné a adresa sa vyčistí, aby ho obnovenie stránky nepridalo znova.
const prefill = ref<Omit<Subscription, 'id' | 'color'> | null>(null);
const params = new URLSearchParams(window.location.search);
if (params.get('add')) {
    const id = (key: string) => Number(params.get(key)) || null;
    const account = id('account');
    prefill.value = {
        name: params.get('add')!,
        amount: Number(params.get('amount')) || 0,
        cycle: 'monthly',
        next_payment: /^\d{4}-\d{2}-\d{2}$/.test(params.get('next') ?? '') ? params.get('next')! : today(),
        account_id: props.accounts.some((a) => a.id === account) ? account : null,
        category_id: id('category'),
    };
    modalOpen.value = true;
    onMounted(() => router.replace({ url: '/subscriptions', preserveState: true, preserveScroll: true }));
}
function openNew() {
    editSub.value = null;
    prefill.value = null;
    modalOpen.value = true;
}
function openEdit(s: Subscription) {
    editSub.value = s;
    modalOpen.value = true;
}
function cancel(s: Subscription) {
    router.delete(`/subscriptions/${s.id}`, { preserveScroll: true });
}
</script>

<template>
    <Head title="Predplatné" />
    <GrosLayout title="Predplatné" subtitle="Čo sa strhne samo a kedy">
        <template #action>
            <AddButton label="Pridať predplatné" @click="openNew" />
        </template>

        <div class="g-page gros-rise">
            <div v-if="!subscriptions.length" class="g-card g-empty">
                <strong>Zatiaľ žiadne predplatné</strong>
                <p>Pridaj Netflix, poistku či posilňovňu. Uvidíš, čo ťa stoja za rok a v ktorom mesiaci sa platby stretnú.</p>
                <button type="button" class="g-btn primary" @click="openNew">Pridať predplatné</button>
            </div>

            <div v-else class="g-grid">
                <section class="g-card c5 side">
                    <div>
                        <p class="g-lead">Mesačne v priemere</p>
                        <p class="g-hero">{{ eur(totals.monthly) }}</p>
                        <p class="g-note">
                            Za rok {{ eur(totals.yearly) }}.
                            <template v-if="uneven">
                                Najviac naraz odíde v mesiaci {{ dearest.name }}: {{ eur(dearest.sum) }}, lebo vtedy sa platí
                                {{ dearest.yearly.map((p) => p.name).join(', ') }}.
                            </template>
                        </p>
                    </div>
                    <MonthlyBars :items="bars" :height="150" :bar-max="26" :active="month.index" pickable @pick="picked = $event" />
                </section>

                <section class="g-card c7">
                    <div class="g-head">
                        <h2 class="cap">{{ month.name }}</h2>
                        <span>{{ month.list.length ? eur(month.sum) : 'žiadna platba' }}</span>
                    </div>
                    <PaymentCalendar v-model:active="active" style="margin-top: 14px" :month="month.key" :items="month.list" />
                </section>

                <section class="g-card list">
                    <div
                        v-for="s in sorted"
                        :key="s.id"
                        class="g-row click"
                        :class="{ dim: active !== null && active !== s.id }"
                        role="button"
                        tabindex="0"
                        :aria-label="`Upraviť ${s.name}`"
                        @click="openEdit(s)"
                        @keydown.enter.self="openEdit(s)"
                        @mouseenter="active = s.id"
                        @mouseleave="active = null"
                    >
                        <span class="g-avatar" :style="{ background: tintOf(s.color), color: inkOf(s.color) }">{{ s.name[0] }}</span>
                        <div class="grow">
                            <div class="name">{{ s.name }}</div>
                            <div class="sub">{{ when(s.next_payment) }}</div>
                        </div>
                        <div class="price">
                            <div class="sum">{{ eur(Number(s.amount)) }}</div>
                            <div class="sub">{{ s.cycle === 'yearly' ? 'raz ročne' : `${eur(perYear(s))} za rok` }}</div>
                        </div>
                        <ConfirmDelete label="Zrušiť predplatné" question="Zrušiť?" @confirm="cancel(s)" />
                    </div>
                </section>
            </div>
        </div>

        <SubscriptionModal v-if="modalOpen" :subscription="editSub" :prefill="prefill" :accounts="accounts" @close="modalOpen = false" />
    </GrosLayout>
</template>

<style scoped>
.side {
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    gap: 34px;
}
.cap::first-letter {
    text-transform: uppercase;
}
.list {
    padding: 8px;
}
.price {
    text-align: right;
}
.g-row {
    transition: opacity 0.15s;
}
.dim {
    opacity: 0.45;
}
</style>
