<script setup lang="ts">
import { useGros } from '@/composables/useGros';
import { useTone, type Tone } from '@/composables/useTone';
import GrosLayout from '@/layouts/GrosLayout.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { Check } from 'lucide-vue-next';
import { ref } from 'vue';

const props = defineProps<{
    plan: { monthlyIncome: number | null; savingsGoal: number; estimate: number };
}>();

const { ref: gref, settings, eur } = useGros();
const { tone } = useTone();

const tones: { key: Tone; label: string }[] = [
    { key: 'dark', label: 'Tmavý' },
    { key: 'light', label: 'Svetlý' },
];

// Vzhľad sa ukladá hneď po kliknutí, plán až tlačidlom
const look = ref({
    accent: settings.value.accent,
    show_decimals: settings.value.showDecimals,
    privacy_mode: settings.value.privacyMode,
});
function change(part: Partial<typeof look.value>) {
    const before = { ...look.value };
    Object.assign(look.value, part);
    router.put('/settings/preferences', look.value, { preserveScroll: true, preserveState: true, onError: () => (look.value = before) });
}

const planForm = useForm({
    monthly_income: props.plan.monthlyIncome !== null ? String(props.plan.monthlyIncome) : '',
    savings_goal: props.plan.savingsGoal ? String(props.plan.savingsGoal) : '',
});
const parse = (v: string) => parseFloat(String(v).replace(/\s/g, '').replace(',', '.'));
function savePlan() {
    planForm
        .transform((d) => ({
            monthly_income: String(d.monthly_income).trim() === '' ? null : parse(d.monthly_income),
            savings_goal: String(d.savings_goal).trim() === '' ? 0 : parse(d.savings_goal),
        }))
        .put('/settings/plan', { preserveScroll: true });
}
</script>

<template>
    <Head title="Nastavenia" />
    <GrosLayout title="Nastavenia" subtitle="Vzhľad sa ukladá hneď po kliknutí">
        <div class="g-page gros-rise">
            <div class="g-grid">
                <section class="g-card half">
                    <h2 class="g-h2">Vzhľad</h2>
                    <div class="tones" role="group" aria-label="Vzhľad">
                        <button
                            v-for="t in tones"
                            :key="t.key"
                            type="button"
                            :class="[t.key, { on: tone === t.key }]"
                            :aria-pressed="tone === t.key"
                            @click="tone = t.key"
                        >
                            <span class="mini"><i></i><i></i><i></i></span>
                            {{ t.label }}
                        </button>
                    </div>
                    <h3>Farba</h3>
                    <div class="accents">
                        <button
                            v-for="(c, i) in gref.accentOptions"
                            :key="c"
                            type="button"
                            :style="{ background: c }"
                            :aria-label="`Farba ${i + 1}`"
                            :aria-pressed="look.accent === c"
                            @click="change({ accent: c })"
                        >
                            <Check v-if="look.accent === c" :size="18" :stroke-width="3" />
                        </button>
                    </div>
                    <p class="g-note">Vzhľad platí pre tento prehliadač, farba pre celý účet.</p>
                </section>

                <form class="g-card half plan" @submit.prevent="savePlan">
                    <h2 class="g-h2">Mesačný plán</h2>
                    <p class="g-note">Z neho Prehľad počíta, koľko ešte môžeš minúť a denný limit.</p>
                    <label>
                        <span class="gros-label">Čistý príjem za mesiac</span>
                        <span class="gros-amount-wrap">
                            <input
                                v-model="planForm.monthly_income"
                                type="text"
                                inputmode="decimal"
                                placeholder="odhad po mesiacoch"
                                class="gros-amount"
                            />
                            <span>€</span>
                        </span>
                        <span class="g-note" :class="{ 'g-bad': planForm.errors.monthly_income }">
                            {{
                                planForm.errors.monthly_income ?? `Prázdne znamená odhad pre každý mesiac zvlášť, tento mesiac ${eur(plan.estimate)}.`
                            }}
                        </span>
                    </label>
                    <label>
                        <span class="gros-label">Odložiť bokom za mesiac</span>
                        <span class="gros-amount-wrap">
                            <input v-model="planForm.savings_goal" type="text" inputmode="decimal" placeholder="0" class="gros-amount" />
                            <span>€</span>
                        </span>
                        <span v-if="planForm.errors.savings_goal" class="g-note g-bad">{{ planForm.errors.savings_goal }}</span>
                    </label>
                    <button type="submit" class="g-btn primary" :disabled="planForm.processing || !planForm.isDirty">Uložiť plán</button>
                </form>

                <section class="g-card">
                    <h2 class="g-h2">Sumy</h2>
                    <button
                        type="button"
                        class="g-row click"
                        role="switch"
                        :aria-checked="look.show_decimals"
                        @click="change({ show_decimals: !look.show_decimals })"
                    >
                        <span class="grow"><span class="name">Ukazovať centy</span><span class="sub">1 234,56 € namiesto 1 235 €</span></span>
                        <span class="switch"></span>
                    </button>
                    <button
                        type="button"
                        class="g-row click"
                        role="switch"
                        :aria-checked="look.privacy_mode"
                        @click="change({ privacy_mode: !look.privacy_mode })"
                    >
                        <span class="grow"><span class="name">Súkromný režim</span><span class="sub">Všetky sumy sa skryjú za bodky</span></span>
                        <span class="switch"></span>
                    </button>
                </section>
            </div>
            <Link href="/logout" method="post" as="button" class="g-btn out">Odhlásiť sa</Link>
        </div>
    </GrosLayout>
</template>

<style scoped>
.tones {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 12px;
    margin-top: 16px;
}
.tones button {
    padding: 8px 8px 10px;
    border: 2px solid var(--g-line);
    border-radius: 18px;
    font-size: 14px;
    font-weight: 500;
}
.tones .on {
    border-color: var(--g-accent);
}
/* náhľady majú pevné farby, ukazujú druhý vzhľad */
.mini {
    display: grid;
    height: 84px;
    grid-template-columns: 1.7fr 1fr;
    gap: 6px;
    margin-bottom: 9px;
    padding: 10px;
    border-radius: 11px;
    background: #f5f4ef;
}
.mini i {
    border-radius: 6px;
    background: #fff;
}
.mini i:first-child {
    grid-row: span 2;
    background: linear-gradient(var(--g-primary) 0 7px, transparent 7px) 9px 11px / 45% 100% no-repeat #fff;
}
.tones .dark .mini {
    background: #121219;
}
.tones .dark .mini i {
    background-color: #24242f;
}
h3 {
    margin: 20px 0 10px;
    font-size: 14px;
    font-weight: 600;
}
.accents {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    margin-bottom: 14px;
}
.accents button {
    display: grid;
    width: 44px;
    height: 44px;
    place-items: center;
    border-radius: 50%;
    color: #fff;
}
.plan {
    display: flex;
    flex-direction: column;
    gap: 16px;
}
.plan > .g-note {
    margin-top: -10px;
}
.plan label .g-note {
    display: block;
    margin-top: 6px;
}
.plan .g-btn {
    align-self: flex-start;
    margin-top: auto;
}
.g-row {
    width: calc(100% + 20px);
    margin: 0 -10px;
    text-align: left;
}
.g-row .name,
.g-row .sub {
    display: block;
}
.switch {
    position: relative;
    width: 46px;
    height: 28px;
    flex-shrink: 0;
    border-radius: 14px;
    background: var(--g-line-2);
    transition: background 0.18s;
}
.switch::after {
    position: absolute;
    top: 3px;
    left: 3px;
    width: 22px;
    height: 22px;
    border-radius: 50%;
    background: #fff;
    content: '';
    transition: transform 0.18s;
}
[aria-checked='true'] .switch {
    background: var(--g-primary);
}
[aria-checked='true'] .switch::after {
    transform: translateX(18px);
}
.out {
    margin-top: 14px;
}
</style>
