<script setup lang="ts">
import Card from '@/components/gros/Card.vue';
import DeltaBadge from '@/components/gros/DeltaBadge.vue';
import PeriodSelector from '@/components/gros/PeriodSelector.vue';
import { useGros } from '@/composables/useGros';
import GrosLayout from '@/layouts/GrosLayout.vue';
import { Head, Link } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

interface Item {
    name: string;
    category: string;
    spent: number;
    purchases: number;
    quantity: number;
    unit: string | null;
}
interface CategoryRow {
    key: string;
    spent: number;
    /** Minuté v porovnávanom období; null, keď sa nie je s čím porovnať. */
    previous: number | null;
}

const props = defineProps<{
    period: { key: string; ref: string | null; from: string | null; to: string | null; label: string };
    dataRange: { min: string | null; max: string | null };
    itemCategories: Record<string, string>;
    items: Item[];
    categories: CategoryRow[];
    previousLabel: string | null;
    totals: { receipts: number; spent: number; deposits: number };
}>();

const { eur, num, primary } = useGros();

const sort = ref<'spent' | 'purchases'>('spent');
const category = ref<string | null>(null);

const catLabel = (key: string) => props.itemCategories[key] ?? key;

const shown = computed(() =>
    props.items
        .filter((i) => !category.value || i.category === category.value)
        .slice()
        .sort((a, b) => b[sort.value] - a[sort.value] || b.spent - a.spent)
        .slice(0, 30),
);
const shownMax = computed(() => Math.max(1, ...shown.value.map((i) => i[sort.value])));

const categoryMax = computed(() => Math.max(1, ...props.categories.map((c) => Math.max(c.spent, c.previous ?? 0))));

function deltaPct(c: CategoryRow): number | null {
    return c.previous === null || c.previous <= 0 ? null : ((c.spent - c.previous) / c.previous) * 100;
}

function qty(i: Item): string {
    return `${num(i.quantity, Number.isInteger(i.quantity) ? 0 : 2)} ${i.unit ?? 'ks'}`;
}

function sortStyle(v: string) {
    const active = sort.value === v;
    return {
        padding: '7px 12px',
        borderRadius: '10px',
        fontSize: '12.5px',
        fontWeight: 700,
        color: active ? '#fff' : '#61637a',
        background: active ? primary.value : '#f1efe8',
    };
}
</script>

<template>
    <Head title="Položky" />
    <GrosLayout title="Položky" subtitle="Čo kupuješ — z bločkov priložených k výdavkom">
        <div class="gros-rise">
            <div
                style="background: #fff; border-radius: 16px; padding: 12px 14px; box-shadow: 0 4px 18px rgba(60, 55, 40, 0.05); margin-bottom: 14px"
            >
                <PeriodSelector :period="period" :data-range="dataRange" path="/items" />
            </div>

            <Card v-if="!totals.receipts">
                <div style="padding: 26px 10px; text-align: center">
                    <div style="font-size: 15px; font-weight: 700; color: #20212e; margin-bottom: 6px">V tomto období nie je žiadny bloček</div>
                    <div style="font-size: 13.5px; color: #9a9cab; font-weight: 500; line-height: 1.6; max-width: 440px; margin: 0 auto 16px">
                        Otvor výdavok v transakciách a prilož k nemu bloček alebo faktúru — PDF (napr. export z appky eBločky) alebo fotku. Položky sa
                        vyčítajú samy.
                    </div>
                    <Link
                        href="/transactions"
                        style="display: inline-block; color: #fff; font-weight: 800; font-size: 14px; padding: 12px 18px; border-radius: 13px"
                        :style="{ background: primary }"
                    >
                        Prejsť na transakcie
                    </Link>
                </div>
            </Card>

            <template v-else>
                <div style="display: flex; flex-wrap: wrap; gap: 14px; margin-bottom: 14px">
                    <div style="flex: 1; min-width: 150px">
                        <Card>
                            <div style="font-size: 11px; font-weight: 700; color: #9a9cab; text-transform: uppercase">Bločky</div>
                            <div class="font-display" style="font-size: 24px; font-weight: 800; margin-top: 4px">{{ totals.receipts }}</div>
                        </Card>
                    </div>
                    <div style="flex: 1; min-width: 150px">
                        <Card>
                            <div style="font-size: 11px; font-weight: 700; color: #9a9cab; text-transform: uppercase">Minuté na položky</div>
                            <div class="font-display" style="font-size: 24px; font-weight: 800; margin-top: 4px">{{ eur(totals.spent) }}</div>
                        </Card>
                    </div>
                    <div style="flex: 1; min-width: 150px">
                        <Card>
                            <div style="font-size: 11px; font-weight: 700; color: #9a9cab; text-transform: uppercase">Zálohy za obaly</div>
                            <div class="font-display" style="font-size: 24px; font-weight: 800; margin-top: 4px">{{ eur(totals.deposits) }}</div>
                        </Card>
                    </div>
                </div>

                <div style="display: flex; flex-wrap: wrap; gap: 14px">
                    <div style="flex: 1.3; min-width: 320px">
                        <Card title="Čo kupuješ najviac">
                            <template #right>
                                <div style="display: flex; gap: 6px">
                                    <button type="button" :style="sortStyle('spent')" @click="sort = 'spent'">Podľa útraty</button>
                                    <button type="button" :style="sortStyle('purchases')" @click="sort = 'purchases'">Podľa počtu</button>
                                </div>
                            </template>

                            <div
                                v-if="category"
                                style="
                                    margin-top: 14px;
                                    display: flex;
                                    align-items: center;
                                    gap: 8px;
                                    font-size: 12.5px;
                                    font-weight: 700;
                                    color: #61637a;
                                "
                            >
                                Len {{ catLabel(category) }}
                                <button
                                    type="button"
                                    style="padding: 4px 9px; border-radius: 8px; background: #f1efe8; color: #61637a; font-weight: 700"
                                    @click="category = null"
                                >
                                    Zrušiť filter
                                </button>
                            </div>

                            <div style="display: flex; flex-direction: column; gap: 12px; margin-top: 16px">
                                <div v-for="i in shown" :key="i.name + i.category">
                                    <div style="display: flex; align-items: center; justify-content: space-between; gap: 8px; margin-bottom: 5px">
                                        <span
                                            style="
                                                font-size: 13.5px;
                                                font-weight: 600;
                                                min-width: 0;
                                                overflow: hidden;
                                                text-overflow: ellipsis;
                                                white-space: nowrap;
                                            "
                                            >{{ i.name
                                            }}<span style="color: #b0b2bd; font-weight: 500">
                                                · {{ catLabel(i.category) }} · {{ i.purchases }}× · {{ qty(i) }}</span
                                            ></span
                                        >
                                        <span style="font-size: 13.5px; font-weight: 800; white-space: nowrap">{{ eur(i.spent) }}</span>
                                    </div>
                                    <div style="height: 7px; background: #f1efe8; border-radius: 5px; overflow: hidden">
                                        <div
                                            :style="{
                                                height: '100%',
                                                width: (i[sort] / shownMax) * 100 + '%',
                                                background: primary,
                                                borderRadius: '5px',
                                            }"
                                        ></div>
                                    </div>
                                </div>
                                <div v-if="!shown.length" style="color: #b0b2bd; font-weight: 600; font-size: 14px; padding: 12px 0">
                                    Žiadne položky.
                                </div>
                            </div>
                        </Card>
                    </div>

                    <div style="flex: 1; min-width: 280px">
                        <Card title="Kategórie položiek">
                            <div v-if="previousLabel" style="font-size: 12px; color: #9a9cab; font-weight: 500; margin-top: 4px">
                                oproti: {{ previousLabel }}
                            </div>
                            <div style="display: flex; flex-direction: column; gap: 12px; margin-top: 16px">
                                <button
                                    v-for="c in categories"
                                    :key="c.key"
                                    type="button"
                                    style="text-align: left; padding: 3px 2px; border-radius: 8px"
                                    :title="`Zobraziť položky: ${catLabel(c.key)}`"
                                    @click="category = category === c.key ? null : c.key"
                                >
                                    <div style="display: flex; align-items: center; justify-content: space-between; gap: 8px; margin-bottom: 5px">
                                        <span
                                            style="font-size: 13.5px; font-weight: 600"
                                            :style="{ color: category === c.key ? primary : '#20212e' }"
                                            >{{ catLabel(c.key) }}</span
                                        >
                                        <span style="display: flex; align-items: center; gap: 8px; white-space: nowrap">
                                            <DeltaBadge v-if="deltaPct(c) !== null" :pct="deltaPct(c)" invert />
                                            <span
                                                v-else-if="c.previous !== null && c.spent > 0"
                                                style="font-size: 11px; font-weight: 800; color: #9a9cab"
                                                >NOVÉ</span
                                            >
                                            <span style="font-size: 13.5px; font-weight: 800">{{ eur(c.spent) }}</span>
                                        </span>
                                    </div>
                                    <div style="height: 7px; background: #f1efe8; border-radius: 5px; overflow: hidden">
                                        <div
                                            :style="{
                                                height: '100%',
                                                width: (c.spent / categoryMax) * 100 + '%',
                                                background: primary,
                                                borderRadius: '5px',
                                            }"
                                        ></div>
                                    </div>
                                    <div v-if="c.previous" style="font-size: 11.5px; color: #9a9cab; font-weight: 500; margin-top: 4px">
                                        predtým {{ eur(c.previous) }}
                                    </div>
                                </button>
                            </div>
                        </Card>
                    </div>
                </div>
            </template>
        </div>
    </GrosLayout>
</template>
