<script setup lang="ts">
import LineChart from '@/components/gros/LineChart.vue';
import Modal from '@/components/gros/Modal.vue';
import { useGros } from '@/composables/useGros';
import { computed, onMounted, ref } from 'vue';

// Detail jednej položky z dokladov za celú históriu: koľko ma stojí, ako často
// ju kupujem, ako sa hýbe jej cena a kde je najlacnejšia.
const props = defineProps<{ name: string }>();
const emit = defineEmits<{ close: [] }>();

const { eur, num, primary, formatDate } = useGros();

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

const pricePoints = computed(() =>
    (data.value?.prices ?? []).map((p) => ({
        // os X je úzka — stačí deň a mesiac, celý dátum je v bubline
        label: `${Number(p.date.slice(8, 10))}.${Number(p.date.slice(5, 7))}.`,
        value: p.value,
        title: `${formatDate(p.date)} · ${p.merchant} · ${eur(p.value)}${Math.abs(p.paid - p.value) > 0.005 ? ` (po zľave ${eur(p.paid)})` : ''}`,
    })),
);
// Porovnáva sa v rámci obchodu (počíta server) — iný obchod nie je zdraženie.
const priceChange = computed(() => data.value?.priceChangePct ?? null);

const monthlyMax = computed(() => Math.max(1, ...(data.value?.monthly.map((m) => m.spent) ?? [1])));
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
    <Modal :title="name" @close="emit('close')">
        <div v-if="loading" style="padding: 30px; text-align: center; color: #b0b2bd; font-weight: 600">Načítavam…</div>
        <div v-else-if="failed || !data" style="padding: 30px; text-align: center; color: #b0b2bd; font-weight: 600">
            Položku sa nepodarilo načítať.
        </div>

        <template v-else>
            <div style="font-size: 12.5px; color: #9a9cab; font-weight: 600; margin: -12px 0 16px">
                {{ data.categoryLabel }}<template v-if="data.firstDate"> · od {{ formatDate(data.firstDate) }}</template>
            </div>

            <!-- Čísla za celú históriu -->
            <div style="display: flex; flex-wrap: wrap; gap: 10px; margin-bottom: 20px">
                <div style="flex: 1; min-width: 96px; padding: 12px; border-radius: 14px; background: #faf9f5; border: 1.5px solid #eceae2">
                    <div style="font-size: 10.5px; font-weight: 700; color: #9a9cab; text-transform: uppercase">Minuté spolu</div>
                    <div class="font-display" style="font-size: 18px; font-weight: 800; margin-top: 3px">{{ eur(data.spent) }}</div>
                    <div style="font-size: 11px; color: #9a9cab; font-weight: 600; margin-top: 2px">
                        {{ qty(data.quantity) }} {{ unit }} · {{ data.purchases }}×
                    </div>
                </div>
                <div style="flex: 1; min-width: 96px; padding: 12px; border-radius: 14px; background: #faf9f5; border: 1.5px solid #eceae2">
                    <div style="font-size: 10.5px; font-weight: 700; color: #9a9cab; text-transform: uppercase">Priemerná cena</div>
                    <div class="font-display" style="font-size: 18px; font-weight: 800; margin-top: 3px">
                        {{ data.averagePrice !== null ? eur(data.averagePrice) : '—' }}
                    </div>
                    <div style="font-size: 11px; color: #9a9cab; font-weight: 600; margin-top: 2px">za {{ unit }}, po zľavách</div>
                </div>
                <div
                    v-if="data.yearly !== null"
                    style="flex: 1; min-width: 96px; padding: 12px; border-radius: 14px; background: #faf9f5; border: 1.5px solid #eceae2"
                >
                    <div style="font-size: 10.5px; font-weight: 700; color: #9a9cab; text-transform: uppercase">Ročne asi</div>
                    <div class="font-display" style="font-size: 18px; font-weight: 800; margin-top: 3px" :style="{ color: primary }">
                        {{ eur(data.yearly) }}
                    </div>
                    <div style="font-size: 11px; color: #9a9cab; font-weight: 600; margin-top: 2px">{{ interval }}</div>
                </div>
                <div
                    v-else-if="interval"
                    style="flex: 1; min-width: 96px; padding: 12px; border-radius: 14px; background: #faf9f5; border: 1.5px solid #eceae2"
                >
                    <div style="font-size: 10.5px; font-weight: 700; color: #9a9cab; text-transform: uppercase">Ako často</div>
                    <div class="font-display" style="font-size: 16px; font-weight: 800; margin-top: 5px">{{ interval }}</div>
                </div>
            </div>

            <!-- Cena v čase -->
            <template v-if="pricePoints.length > 1">
                <div style="display: flex; align-items: baseline; justify-content: space-between; margin-bottom: 8px">
                    <div style="font-size: 13px; font-weight: 700; color: #6a6c7a">Cena za {{ unit }} v čase</div>
                    <div
                        v-if="priceChange !== null && Math.abs(priceChange) >= 0.5"
                        style="font-size: 12px; font-weight: 800"
                        :style="{ color: priceChange > 0 ? '#e8544e' : '#2ba35a' }"
                    >
                        {{ priceChange > 0 ? '▲' : '▼' }} {{ num(Math.abs(priceChange), Math.abs(priceChange) >= 10 ? 0 : 1) }} % v tom istom obchode
                    </div>
                </div>
                <div style="margin-bottom: 20px">
                    <LineChart :points="pricePoints" :color="primary" :height="130" :fmt="(n: number) => eur(n)" />
                </div>
            </template>

            <!-- Útrata po mesiacoch -->
            <template v-if="hasMonthly">
                <div style="font-size: 13px; font-weight: 700; color: #6a6c7a; margin-bottom: 10px">Útrata po mesiacoch</div>
                <div style="display: flex; align-items: flex-end; gap: 5px; height: 80px; margin-bottom: 20px">
                    <div
                        v-for="m in data.monthly"
                        :key="m.month"
                        style="flex: 1; display: flex; flex-direction: column; align-items: center; gap: 5px; height: 100%; justify-content: flex-end"
                    >
                        <div
                            :title="eur(m.spent)"
                            :style="{
                                width: '100%',
                                maxWidth: '18px',
                                height: (m.spent / monthlyMax) * 100 + '%',
                                minHeight: m.spent > 0 ? '3px' : '0',
                                background: primary,
                                borderRadius: '4px 4px 0 0',
                            }"
                        ></div>
                        <div style="font-size: 9px; font-weight: 700; white-space: nowrap; color: #9a9cab">{{ m.label }}</div>
                    </div>
                </div>
            </template>

            <!-- Kde je najlacnejšia -->
            <template v-if="data.merchants.length > 1">
                <div style="font-size: 13px; font-weight: 700; color: #6a6c7a; margin-bottom: 8px">Obchody</div>
                <div style="margin-bottom: 20px">
                    <div
                        v-for="(m, i) in data.merchants"
                        :key="m.merchant"
                        style="display: flex; align-items: center; gap: 10px; padding: 9px 12px; border-radius: 12px; margin-bottom: 6px"
                        :style="{ background: i === 0 ? '#eefaf1' : '#faf9f5' }"
                    >
                        <div style="flex: 1; min-width: 0">
                            <div style="font-size: 13.5px; font-weight: 700">
                                {{ m.merchant }}
                                <span v-if="i === 0" style="font-size: 10.5px; font-weight: 800; color: #2ba35a; margin-left: 4px">NAJLACNEJŠIE</span>
                            </div>
                            <div style="font-size: 11.5px; color: #9a9cab; font-weight: 600">
                                {{ m.purchases }}× · najnižšie {{ eur(m.lowestPrice) }}
                                <span
                                    v-if="m.changePct !== null && Math.abs(m.changePct) >= 0.5"
                                    :style="{ color: m.changePct > 0 ? '#e8544e' : '#2ba35a' }"
                                >
                                    · {{ m.changePct > 0 ? 'zdraželo o' : 'zlacnelo o' }}
                                    {{ num(Math.abs(m.changePct), Math.abs(m.changePct) >= 10 ? 0 : 1) }} %
                                </span>
                            </div>
                        </div>
                        <div style="font-size: 13.5px; font-weight: 800; white-space: nowrap">{{ eur(m.averagePrice) }} / {{ unit }}</div>
                    </div>
                </div>
            </template>

            <!-- Nákupy -->
            <div style="font-size: 13px; font-weight: 700; color: #6a6c7a; margin-bottom: 8px">
                Nákupy <span style="color: #b0b2bd; font-weight: 600">({{ data.history.length }})</span>
            </div>
            <div style="display: flex; flex-direction: column; gap: 4px; max-height: 260px; overflow-y: auto; margin-bottom: 18px">
                <div
                    v-for="(h, i) in data.history"
                    :key="i"
                    style="display: flex; align-items: center; gap: 10px; padding: 8px; border-radius: 11px"
                    :style="{ opacity: h.returned >= h.quantity && h.quantity > 0 ? 0.55 : 1 }"
                >
                    <div style="flex: 1; min-width: 0">
                        <div style="font-size: 13.5px; font-weight: 700">{{ formatDate(h.date) }} · {{ h.merchant || 'Neznámy obchod' }}</div>
                        <div style="font-size: 11.5px; color: #9a9cab; font-weight: 600">
                            {{ qty(h.quantity) }} {{ h.unit ?? 'ks' }} × {{ eur(h.unit_price) }}
                            <span v-if="h.discount > 0" style="color: #2ba35a"> · zľava {{ eur(h.discount) }}</span>
                            <span v-if="h.returned > 0" style="color: #a06a1e"> · vrátené {{ qty(h.returned) }}</span>
                        </div>
                    </div>
                    <div style="font-size: 13.5px; font-weight: 800; white-space: nowrap">{{ eur(h.total) }}</div>
                    <a
                        :href="`/receipts/${h.receipt_id}/file`"
                        target="_blank"
                        rel="noopener"
                        style="
                            width: 30px;
                            height: 30px;
                            border-radius: 9px;
                            background: #f1efe8;
                            color: #61637a;
                            display: flex;
                            align-items: center;
                            justify-content: center;
                            flex-shrink: 0;
                        "
                        :title="h.is_image ? 'Otvoriť fotku dokladu' : 'Otvoriť doklad (PDF)'"
                    >
                        <svg
                            width="15"
                            height="15"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="2.2"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                        >
                            <path d="M5 3v18l2.5-1.5L10 21l2-1.5 2 1.5 2.5-1.5L19 21V3l-2.5 1.5L14 3l-2 1.5L10 3 7.5 4.5z" />
                            <path d="M9 9h6M9 13h6" />
                        </svg>
                    </a>
                </div>
            </div>
        </template>

        <button
            type="button"
            style="width: 100%; font-weight: 800; font-size: 14px; padding: 15px 10px; border-radius: 14px; background: #f1efe8; color: #61637a"
            @click="emit('close')"
        >
            Zavrieť
        </button>
    </Modal>
</template>
