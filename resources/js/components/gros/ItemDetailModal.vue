<script setup lang="ts">
import Modal from '@/components/gros/Modal.vue';
import MonthlyBars from '@/components/gros/MonthlyBars.vue';
import TimeChart from '@/components/gros/TimeChart.vue';
import { useGros } from '@/composables/useGros';
import { ReceiptText } from 'lucide-vue-next';
import { computed, onMounted, ref } from 'vue';

// Detail jednej položky z dokladov za celú históriu: koľko ma stojí, ako často
// ju kupujem, ako sa hýbe jej cena a kde je najlacnejšia.
const props = defineProps<{ name: string }>();
const emit = defineEmits<{ close: [] }>();

const { eur, num, formatDate } = useGros();

interface Detail {
    name: string;
    category: string;
    categoryLabel: string;
    unit: string | null;
    purchases: number;
    quantity: number;
    spent: number;
    averagePrice: number | null;
    firstDate: string | null;
    lastDate: string | null;
    intervalDays: number | null;
    yearly: number | null;
    /** Zmena bežnej ceny v rámci toho istého obchodu, v %; null, keď sa nedá porovnať. */
    priceChangePct: number | null;
    prices: { date: string; merchant: string; value: number; paid: number }[];
    merchants: { merchant: string; purchases: number; averagePrice: number; lowestPrice: number; changePct: number | null }[];
    monthly: { month: string; label: string; spent: number }[];
    history: {
        date: string;
        merchant: string | null;
        quantity: number;
        returned: number;
        unit: string | null;
        unit_price: number;
        discount: number;
        total: number;
        transaction_id: number;
        /** Doklad (bloček alebo faktúra), z ktorého nákup je. */
        receipt_id: number;
        is_image: boolean;
    }[];
}

const data = ref<Detail | null>(null);
const loading = ref(true);
const failed = ref(false);

onMounted(async () => {
    try {
        const r = await fetch(`/items/detail?${new URLSearchParams({ name: props.name })}`, {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        });
        if (!r.ok) throw new Error(String(r.status));
        data.value = await r.json();
    } catch {
        failed.value = true;
    } finally {
        loading.value = false;
    }
});

const unit = computed(() => data.value?.unit ?? 'ks');
const qty = (n: number) => num(n, Number.isInteger(n) ? 0 : 2);

const pct = (n: number) => num(Math.abs(n), Math.abs(n) >= 10 ? 0 : 1) + ' %';

// Cena sa sleduje v jednom obchode: iný obchod nie je zdraženie. Prvý je ten, kde kupujem najčastejšie.
const shops = computed(() => {
    const by = new Map<string, Detail['prices']>();
    for (const p of data.value?.prices ?? []) by.set(p.merchant, [...(by.get(p.merchant) ?? []), p]);
    return [...by].filter(([, list]) => list.length > 1).sort((a, b) => b[1].length - a[1].length);
});
const shop = ref<string | null>(null);
const shopName = computed(() => shop.value ?? shops.value[0]?.[0] ?? null);
const shopPrices = computed(() => shops.value.find(([name]) => name === shopName.value)?.[1] ?? []);
const pricePoints = computed(() =>
    shopPrices.value.map((p) => ({ label: `${Number(p.date.slice(8, 10))}. ${Number(p.date.slice(5, 7))}.`, value: p.value })),
);
const shopChange = computed(() => data.value?.merchants.find((m) => m.merchant === shopName.value)?.changePct ?? null);
function describe(i: number): string {
    const p = shopPrices.value[i];
    return `${formatDate(p.date)}\n${eur(p.value)}${Math.abs(p.paid - p.value) > 0.005 ? `\npo zľave ${eur(p.paid)}` : ''}`;
}

const months = computed(() =>
    (data.value?.monthly ?? []).map((m) => ({
        label: m.label,
        name: m.label,
        bars: [{ value: m.spent, color: 'var(--g-accent)', title: eur(m.spent) }],
    })),
);
const all = ref(false);
const hasMonthly = computed(() => (data.value?.monthly.filter((m) => m.spent > 0).length ?? 0) > 1);

const interval = computed(() => {
    const d = data.value?.intervalDays;
    if (d == null) return null;
    if (d < 1.5) return 'každý deň';
    if (d < 45) return `každých ${num(d, 0)} dní`;
    return `raz za ${num(d / 30, 1)} mes.`;
});
</script>

<template>
    <Modal wide :title="name" @close="emit('close')">
        <p v-if="loading" class="g-note wait">Načítavam…</p>
        <p v-else-if="failed || !data" class="g-note wait">Položku sa nepodarilo načítať.</p>
        <template v-else>
            <p class="g-note">
                {{ data.categoryLabel }}<template v-if="data.firstDate">, od {{ formatDate(data.firstDate) }}</template>
            </p>
            <p class="g-hero" style="margin-top: 10px">{{ eur(data.spent) }}</p>
            <p class="g-note">{{ qty(data.quantity) }} {{ unit }} v {{ data.purchases }} nákupoch</p>
            <div class="g-stats" style="margin-top: 16px">
                <div>
                    <p>Priemerne za {{ unit }}</p>
                    <p class="v">{{ data.averagePrice !== null ? eur(data.averagePrice) : '—' }}</p>
                </div>
                <div v-if="interval">
                    <p>Ako často</p>
                    <p class="v">{{ interval }}</p>
                </div>
                <div v-if="data.yearly !== null">
                    <p>Ročne asi</p>
                    <p class="v">{{ eur(data.yearly) }}</p>
                </div>
            </div>

            <template v-if="shopName">
                <div class="g-head part">
                    <h2>Cena za {{ unit }}</h2>
                    <span v-if="shopChange !== null && Math.abs(shopChange) >= 0.5" :class="shopChange > 0 ? 'g-bad' : 'g-good'">
                        {{ shopChange > 0 ? 'zdraželo o' : 'zlacnelo o' }} {{ pct(shopChange) }}
                    </span>
                </div>
                <div v-if="shops.length > 1" class="g-chips" style="margin: 10px 0 6px">
                    <button v-for="[s] in shops" :key="s" type="button" class="g-chip" :class="{ on: s === shopName }" @click="shop = s">
                        {{ s }}
                    </button>
                </div>
                <TimeChart :points="pricePoints" :height="180" :name="'Cena v obchode ' + shopName" :describe="describe" />
            </template>

            <template v-if="hasMonthly">
                <h3 class="g-h2 part">Útrata po mesiacoch</h3>
                <MonthlyBars style="margin-top: 12px" :items="months" :height="110" :bar-max="26" />
            </template>

            <template v-if="data.merchants.length > 1">
                <h3 class="g-h2 part">Kde vychádza lacnejšie</h3>
                <div class="rows">
                    <div v-for="(m, i) in data.merchants" :key="m.merchant" class="g-row">
                        <span class="grow">
                            <span class="name">{{ m.merchant }} <span v-if="i === 0" class="g-pill good">najlacnejšie</span></span>
                            <span class="sub">{{ m.purchases }}×, najnižšie {{ eur(m.lowestPrice) }}</span>
                        </span>
                        <span class="sum">{{ eur(m.averagePrice) }}</span>
                    </div>
                </div>
            </template>

            <h3 class="g-h2 part">Nákupy</h3>
            <div class="rows">
                <div v-for="(h, i) in all ? data.history : data.history.slice(0, 6)" :key="i" class="g-row">
                    <span class="grow">
                        <span class="name">{{ formatDate(h.date) }}</span>
                        <span class="sub">
                            {{ h.merchant || 'Neznámy obchod' }}, {{ qty(h.quantity) }} {{ h.unit ?? 'ks' }} po {{ eur(h.unit_price)
                            }}<template v-if="h.discount > 0">, zľava {{ eur(h.discount) }}</template
                            ><template v-if="h.returned > 0">, vrátené {{ qty(h.returned) }}</template>
                        </span>
                    </span>
                    <span class="sum">{{ eur(h.total) }}</span>
                    <a
                        :href="`/receipts/${h.receipt_id}/file`"
                        target="_blank"
                        rel="noopener"
                        class="g-icon-btn"
                        :title="h.is_image ? 'Otvoriť fotku dokladu' : 'Otvoriť doklad (PDF)'"
                    >
                        <ReceiptText :size="16" />
                    </a>
                </div>
            </div>
            <button v-if="data.history.length > 6 && !all" type="button" class="g-note g-textlink" style="margin-top: 8px" @click="all = true">
                Zobraziť všetky ({{ data.history.length }})
            </button>
        </template>
    </Modal>
</template>

<style scoped>
.wait {
    padding: 40px 0;
    text-align: center;
}
.v {
    font-size: 16px;
    font-weight: 600;
    font-variant-numeric: tabular-nums;
}
.part {
    margin-top: 26px;
}
.rows {
    margin: 6px -10px 0;
}
.grow > span {
    display: block;
}
.g-pill {
    margin-left: 5px;
}
</style>
