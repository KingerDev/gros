<script setup lang="ts">
import RangeInput from '@/components/gros/RangeInput.vue';
import TimeChart from '@/components/gros/TimeChart.vue';
import { useGros } from '@/composables/useGros';
import GrosLayout from '@/layouts/GrosLayout.vue';
import { Head, Link } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps<{
    context: {
        scenarios: Record<'low' | 'mid' | 'high', { label: string; return: number }>;
        retire_year: number;
        monthly_income: number;
        monthly_surplus: number;
    };
}>();

const { eur, eurAbout, num } = useGros();

const amount = ref<number>(300);
const recurring = ref(false);
const sum = computed(() => Math.max(0, Number(amount.value) || 0));

// Posuvník má jemný krok pri malých sumách a hrubý pri veľkých.
const STEPS = [10, 20, 30, 50, 75, 100, 150, 200, 300, 400, 500, 750, 1000, 1500, 2000, 3000, 5000, 7500, 10_000, 15_000, 20_000];
const notch = computed({
    get: () => STEPS.reduce((best, s, i) => (Math.abs(s - sum.value) < Math.abs(STEPS[best] - sum.value) ? i : best), 0),
    set: (i: number) => (amount.value = STEPS[i]),
});

// ── Mierka: koľko práce je v tej sume ───────────────────────────────────
const year = new Date().getFullYear();
const perYear = computed(() => sum.value * 12);
const days = computed(() => (props.context.monthly_income > 0 ? sum.value / (props.context.monthly_income / 30) : null));
const surplusMonths = computed(() => (props.context.monthly_surplus > 0 ? sum.value / props.context.monthly_surplus : null));
const surplusShare = computed(() => (props.context.monthly_surplus > 0 ? (sum.value / props.context.monthly_surplus) * 100 : null));
/** „1 deň", „3 dni", „4,5 dňa", „12 dní" */
function dayWord(n: number): string {
    const whole = Math.abs(n - Math.round(n)) < 0.05 || n >= 10;
    if (!whole) return 'dňa';
    const r = Math.round(n);
    return r === 1 ? 'deň' : r > 1 && r < 5 ? 'dni' : 'dní';
}

// ── Čím by suma bola v portfóliu (rovnaký vzorec ako dôchodkový plán) ────
const years = computed(() => Math.max(1, props.context.retire_year - year));
function grow(n: number, rate: number): number {
    if (!recurring.value) return sum.value * (1 + rate / 100) ** n;
    const m = (1 + rate / 100) ** (1 / 12) - 1;
    return m <= 1e-9 ? sum.value * n * 12 : sum.value * (((1 + m) ** (n * 12) - 1) / m);
}
const line = (rate: number) => Array.from({ length: years.value + 1 }, (_, n) => grow(n, rate));
const low = computed(() => line(props.context.scenarios.low.return));
const mid = computed(() => line(props.context.scenarios.mid.return));
const high = computed(() => line(props.context.scenarios.high.return));
const points = computed(() => mid.value.map((value, i) => ({ value, label: String(year + i) })));

const hover = ref<number | null>(null);
const at = computed(() => hover.value ?? years.value);
const yearWord = (n: number) => (n === 1 ? 'rok' : n < 5 ? 'roky' : 'rokov');
</script>

<template>
    <Head title="Oplatí sa?" />
    <GrosLayout title="Oplatí sa?" subtitle="Cena vyjadrená v čase, nie v eurách">
        <div class="g-page gros-rise">
            <div class="g-grid">
                <section class="g-card c5">
                    <div class="g-chips">
                        <button type="button" class="g-chip" :class="{ on: !recurring }" @click="recurring = false">Jednorazovo</button>
                        <button type="button" class="g-chip" :class="{ on: recurring }" @click="recurring = true">Každý mesiac</button>
                    </div>
                    <label class="price">
                        <span class="g-lead">Koľko to stojí</span>
                        <span class="field">
                            <input
                                v-model.number="amount"
                                type="number"
                                min="0"
                                step="10"
                                :style="{ width: Math.max(1, String(amount).length) * 0.95 + 'ch' }"
                            />€
                        </span>
                    </label>
                    <RangeInput v-model="notch" :max="STEPS.length - 1" label="Cena" />

                    <dl v-if="sum > 0">
                        <div v-if="recurring">
                            <dt>Za rok zaplatíš</dt>
                            <dd class="g-figure">{{ eur(perYear) }}</dd>
                        </div>
                        <div v-if="days !== null">
                            <dt>{{ recurring ? 'Každý mesiac na to pracuješ' : 'Pracuješ na to' }}</dt>
                            <dd class="g-figure">{{ num(days, days < 10 ? 1 : 0) }} {{ dayWord(days) }}</dd>
                        </div>
                        <div v-if="recurring && surplusShare !== null">
                            <dt>Z toho, čo ti mesačne zostáva</dt>
                            <dd class="g-figure">{{ num(surplusShare, 0) }} %</dd>
                        </div>
                        <div v-else-if="surplusMonths !== null">
                            <dt>Ušetríš to za</dt>
                            <dd class="g-figure">
                                {{
                                    surplusMonths < 1
                                        ? `${num(Math.ceil(surplusMonths * 30))} ${dayWord(Math.ceil(surplusMonths * 30))}`
                                        : `${num(surplusMonths, 1)} mes.`
                                }}
                            </dd>
                        </div>
                    </dl>
                    <p v-if="context.monthly_income > 0" class="g-note">
                        Priemerný príjem {{ eur(context.monthly_income) }} mesačne, po spotrebe zostáva {{ eur(context.monthly_surplus) }}.
                    </p>
                </section>

                <section class="g-card c7">
                    <p class="g-lead">
                        V portfóliu by z toho {{ hover === null ? 'do dôchodku' : `za ${at} ${yearWord(at)}` }}, v roku {{ year + at }}, bolo okolo
                    </p>
                    <p class="g-hero">{{ eurAbout(mid[at]) }}</p>
                    <p class="g-note">
                        Podľa trhu {{ eurAbout(low[at]) }} až {{ eurAbout(high[at])
                        }}<template v-if="recurring">, z toho vklady {{ eur(perYear * at) }}</template
                        >. V dnešných cenách.
                    </p>
                    <TimeChart
                        v-model:hover="hover"
                        style="margin-top: 16px"
                        :points="points"
                        :band="{ lo: low, hi: high }"
                        :height="250"
                        from-zero
                        name="Hodnota v portfóliu po rokoch"
                        :describe="(i) => `${year + i}\n${eurAbout(low[i])} až ${eurAbout(high[i])}`"
                    />
                </section>

                <section class="g-card">
                    <h2 class="g-h2">Ako to čítať</h2>
                    <p class="read">
                        Nemá ťa to od nákupu odhovoriť. Peniaze, ktoré nikdy neminieš, sú na nič. Zmyslom je vidieť cenu aj v čase, a keď to potom aj
                        tak kúpiš, vieš, že to naozaj chceš. Číslo vpravo ukazuje len jednu stranu: za výdavok aj niečo dostávaš.
                    </p>
                    <p class="read">
                        Pás na grafe je výnos {{ num(context.scenarios.low.return, 0) }} až {{ num(context.scenarios.high.return, 0) }} % ročne po
                        inflácii aj poplatkoch, čiara {{ num(context.scenarios.mid.return, 0) }} %. Rovnaké predpoklady používa aj
                        <Link href="/retirement" class="g-textlink">dôchodkový plán</Link>. Nie je to predpoveď, trh môže priniesť menej aj viac.
                    </p>
                </section>
            </div>
        </div>
    </GrosLayout>
</template>

<style scoped>
.price {
    display: block;
    margin-top: 20px;
}
.field {
    display: flex;
    align-items: baseline;
    gap: 8px;
    margin-bottom: 8px;
    font-family: 'Bricolage Grotesque', ui-sans-serif, system-ui, sans-serif;
    font-size: clamp(40px, 9cqw, 58px);
    font-weight: 700;
    letter-spacing: -0.035em;
    line-height: 1.15;
}
.field input {
    max-width: 85%;
    padding: 0;
    border: 0;
    border-bottom: 2px dashed var(--g-line-2);
    background: none;
    box-shadow: none;
    color: var(--g-ink);
    font: inherit;
    letter-spacing: inherit;
}
.field input:focus {
    outline: none;
    border-bottom: 2px solid var(--g-accent);
}
dl {
    margin: 18px 0 14px;
}
dl div {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 14px;
    padding: 11px 0;
    border-top: 1px solid var(--g-line);
}
dt {
    color: var(--g-ink-2);
}
dd {
    font-size: 19px;
}
.read {
    max-width: 82ch;
    margin-top: 10px;
    font-size: 13.5px;
    line-height: 1.65;
    color: var(--g-ink-2);
}
</style>
