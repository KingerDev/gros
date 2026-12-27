<script setup lang="ts">
import Breakdown from '@/components/gros/Breakdown.vue';
import CategoryDetailModal from '@/components/gros/CategoryDetailModal.vue';
import MonthlyBars from '@/components/gros/MonthlyBars.vue';
import { useGros } from '@/composables/useGros';
import GrosLayout from '@/layouts/GrosLayout.vue';
import { parseDay } from '@/lib/days';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

interface Car {
    has_data: true;
    months: number;
    from: string;
    real: number;
    interest: number;
    depreciation: number;
    running: { category_id: number; amount: number }[];
    running_total: number;
    by_month: { ym: string; amount: number }[];
    payment: number;
    cash_out: number;
    income_share: number | null;
    loan: { id: number; name: string; balance: number; value: number | null; equity: number | null; depreciation_pct: number | null } | null;
}

const props = defineProps<{ car: Car | { has_data: false } }>();

const { eur, num, catName, ref: catalog } = useGros();

const car = computed(() => (props.car.has_data ? props.car : null));

const FALLBACK = ['#4c8dff', '#9775fa', '#ff6b9d', '#22b8cf', '#f7931a', '#20c997'];
const rows = computed(() => {
    if (!car.value) return [];
    const palette = catalog.value?.palette ?? FALLBACK;
    return [
        { id: 'depreciation', label: 'Strata hodnoty', amount: car.value.depreciation },
        { id: 'interest', label: 'Úrok', amount: car.value.interest },
        ...car.value.running.map((r) => ({ id: r.category_id, label: catName(r.category_id), amount: r.amount })),
    ]
        .filter((r) => r.amount > 0)
        .sort((a, b) => b.amount - a.amount)
        .map((r, i) => ({ ...r, color: palette[i % palette.length] }));
});
const detail = ref<{ id: number; name: string } | null>(null);
function open(row: { id: string | number; label: string }) {
    if (typeof row.id === 'number') detail.value = { id: row.id, name: row.label };
    else router.visit('/loans');
}

const fmtMonth = new Intl.DateTimeFormat('sk-SK', { month: 'long', year: 'numeric' });
const fmtShort = new Intl.DateTimeFormat('sk-SK', { month: 'short' });
const bars = computed(() =>
    (car.value?.by_month ?? []).map((m) => ({
        label: fmtShort.format(parseDay(m.ym)),
        name: fmtMonth.format(parseDay(m.ym)),
        bars: [{ value: m.amount, color: 'var(--g-accent)', title: eur(m.amount) }],
    })),
);
/** Bez hodnoty auta či jej ročnej straty chýba najväčšia časť nákladu. */
const noValue = computed(() => !!car.value?.loan && (car.value.loan.value === null || !car.value.loan.depreciation_pct));
const saved = computed(() => (car.value ? car.value.cash_out - car.value.real : 0));
</script>

<template>
    <Head title="Auto" />
    <GrosLayout title="Auto" subtitle="Koľko ťa naozaj stojí">
        <div class="g-page gros-rise">
            <div v-if="!car" class="g-card g-empty">
                <strong>Zatiaľ tu nie je žiadne auto</strong>
                <p>
                    Zapisuj palivo, poistku a servis do kategórií vo Vozidle a lízing pridaj do Úverov aj s hodnotou auta. Po prvom celom mesiaci tu
                    uvidíš, koľko ťa auto stojí.
                </p>
                <Link href="/loans" class="g-btn primary">Prejsť na Úvery</Link>
            </div>

            <div v-else class="g-grid">
                <section class="g-card c5">
                    <p class="g-lead">Auto ťa stojí mesačne</p>
                    <p class="g-hero">{{ eur(car.real) }}</p>
                    <p class="g-note">
                        Priemer za {{ car.months }} mes., za rok to je {{ eur(car.real * 12)
                        }}<template v-if="car.income_share !== null"> a {{ num(car.income_share) }} % toho, čo si zarobil</template>.
                        <template v-if="car.months < 12"> Z menej než roka to ešte môže skresliť jedna väčšia platba.</template>
                    </p>
                    <p v-if="noValue" class="hint">
                        Chýba strata hodnoty, a tá býva najväčšia časť. Doplň v <Link href="/loans">Úveroch</Link> pri {{ car.loan!.name }}, koľko má
                        auto hodnotu a koľko percent z nej ročne stráca.
                    </p>
                    <template v-if="car.loan && car.payment > 0">
                        <dl>
                            <div>
                                <dt>Splátka</dt>
                                <dd>{{ eur(car.payment) }}</dd>
                            </div>
                            <div>
                                <dt>Prevádzka</dt>
                                <dd>{{ eur(car.running_total) }}</dd>
                            </div>
                            <div class="total">
                                <dt>Z účtu mesačne odíde</dt>
                                <dd>{{ eur(car.cash_out) }}</dd>
                            </div>
                        </dl>
                        <p class="g-note">
                            <template v-if="noValue"
                                >Časť splátky je istina, teda auto, ktoré ti ostáva. Koľko z neho ubudne, zatiaľ nevidno.</template
                            >
                            <template v-else-if="saved > 0">
                                Z toho {{ eur(saved) }} nie je náklad. O toľko rýchlejšie splácaš, než auto stráca hodnotu.
                            </template>
                            <template v-else>
                                Naozaj to stojí o {{ eur(saved) }} viac, lebo auto stráca hodnotu rýchlejšie, než ho splácaš.
                            </template>
                        </p>
                    </template>
                </section>

                <section class="g-card c7">
                    <div class="g-head">
                        <h2>Z čoho sa to skladá</h2>
                        <span>v priemere za mesiac</span>
                    </div>
                    <Breakdown v-if="rows.length" :rows="rows" @pick="open" />
                    <p v-else class="g-note" style="margin-top: 14px">Zatiaľ nie sú zapísané žiadne náklady.</p>
                </section>

                <section v-if="car.loan && car.loan.equity !== null" class="g-card c5">
                    <h2 class="g-h2">Keby si ho dnes predal</h2>
                    <dl>
                        <div>
                            <dt>Hodnota auta</dt>
                            <dd>{{ eur(car.loan.value!) }}</dd>
                        </div>
                        <div>
                            <dt>Ešte dlžíš</dt>
                            <dd>−{{ eur(car.loan.balance) }}</dd>
                        </div>
                        <div class="total">
                            <dt>{{ car.loan.equity >= 0 ? 'Zostalo by ti' : 'Musel by si doplatiť' }}</dt>
                            <dd :class="car.loan.equity >= 0 ? 'g-good' : 'g-bad'">{{ eur(car.loan.equity) }}</dd>
                        </div>
                    </dl>
                    <p class="g-note">
                        Hodnota je odhad z Úverov<template v-if="car.loan.depreciation_pct"
                            >, každý rok klesá o {{ num(car.loan.depreciation_pct) }} %</template
                        >. Poplatok za predčasné splatenie v tom nie je.
                    </p>
                </section>

                <section class="g-card" :class="{ c7: car.loan && car.loan.equity !== null }">
                    <div class="g-head">
                        <h2>Prevádzka po mesiacoch</h2>
                        <span>bez splátok</span>
                    </div>
                    <MonthlyBars style="margin-top: 16px" :items="bars" :height="150" :bar-max="34" />
                </section>
            </div>
        </div>

        <CategoryDetailModal v-if="detail" :category-id="detail.id" :name="detail.name" @close="detail = null" />
    </GrosLayout>
</template>

<style scoped>
.hint {
    margin-top: 14px;
    padding: 12px 14px;
    border-radius: 13px;
    background: var(--g-warn-bg);
    color: var(--g-warn);
    line-height: 1.55;
}
.hint a {
    text-decoration: underline;
    text-underline-offset: 3px;
}
dl {
    margin: 14px 0 10px;
}
dl div {
    display: flex;
    justify-content: space-between;
    gap: 20px;
    padding: 10px 0;
    border-bottom: 1px solid var(--g-line);
}
dt {
    color: var(--g-ink-2);
}
dd {
    font-weight: 600;
    white-space: nowrap;
    font-variant-numeric: tabular-nums;
}
.total {
    border-bottom: 0;
}
.total dt {
    font-weight: 600;
    color: var(--g-ink);
}
</style>
