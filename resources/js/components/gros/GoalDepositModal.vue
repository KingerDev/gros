<script setup lang="ts">
// Prišli peniaze: koľko z nich odložiť na ktorý cieľ. Sumy sú podľa podielu, dajú sa prepísať.
import Modal from '@/components/gros/Modal.vue';
import { useGros } from '@/composables/useGros';
import type { GoalPlan } from '@/lib/goals';
import { useForm } from '@inertiajs/vue3';
import { computed, reactive, ref } from 'vue';

const props = defineProps<{ goals: GoalPlan[]; lastIncome: { amount: number; date: string } | null }>();
const emit = defineEmits<{ close: [] }>();

const { eur, eurS, num, formatDate } = useGros();

const toNum = (v: string): number => parseFloat(v.replace(/\s/g, '').replace(',', '.')) || 0;
const toText = (n: number): string =>
    n
        .toFixed(2)
        .replace(/\.?0+$/, '')
        .replace('.', ',');

const income = ref(props.lastIncome ? toText(props.lastIncome.amount) : '');
const open = computed(() => props.goals.filter((g) => g.remaining > 0));
/** Prepísané sumy; ostatné sa počítajú z príjmu. */
const own = reactive<Record<number, string>>({});
const suggested = (g: GoalPlan) => (g.status === 'ok' ? Math.min(g.remaining, (g.share ?? 0) * toNum(income.value)) : 0);
const amountOf = (g: GoalPlan) => Math.max(0, g.id in own ? toNum(own[g.id]) : Math.round(suggested(g) * 100) / 100);
const total = computed(() => open.value.reduce((s, g) => s + amountOf(g), 0));

const form = useForm({});
function submit() {
    form.transform(() => ({ items: open.value.map((g) => ({ id: g.id, amount: amountOf(g) })).filter((i) => i.amount > 0) })).post('/goals/deposit', {
        preserveScroll: true,
        onSuccess: () => emit('close'),
    });
}
</script>

<template>
    <Modal title="Prišli peniaze" @close="emit('close')">
        <label class="gros-label" for="deposit-income">Koľko prišlo</label>
        <div class="gros-amount-wrap">
            <input id="deposit-income" v-model="income" type="text" inputmode="decimal" placeholder="0,00" class="gros-amount" />
            <span class="unit">€</span>
        </div>
        <p v-if="lastIncome" class="g-note">Predvyplnený je posledný príjem z {{ formatDate(lastIncome.date) }}.</p>

        <div class="goals">
            <label v-for="g in open" :key="g.id" class="goal">
                <i :style="{ background: g.color }"></i>
                <span class="grow">
                    <b>{{ g.name }}</b>
                    <small v-if="g.status === 'ok'">{{ num((g.share ?? 0) * 100) }} % z príjmu, zostáva {{ eur(g.remaining) }}</small>
                    <small v-else>zostáva {{ eur(g.remaining) }}</small>
                </span>
                <input
                    :value="own[g.id] ?? toText(amountOf(g))"
                    type="text"
                    inputmode="decimal"
                    class="gros-input"
                    :aria-label="`Odložiť na ${g.name}`"
                    @input="own[g.id] = ($event.target as HTMLInputElement).value"
                />
            </label>
        </div>

        <p class="g-lead sum">
            Odložíš <b>{{ eur(total) }}</b
            ><template v-if="toNum(income) > 0">, z príjmu zostane {{ eurS(toNum(income) - total) }}</template
            >.
        </p>
        <div class="gros-actions">
            <button type="button" class="gros-submit" :disabled="form.processing || total <= 0" @click="submit">Odložiť</button>
        </div>
    </Modal>
</template>

<style scoped>
.unit {
    font-family: 'Bricolage Grotesque', ui-sans-serif, system-ui, sans-serif;
    font-size: 22px;
    font-weight: 700;
    color: var(--g-ink-4);
}
.g-note {
    margin-top: 7px;
}
.goals {
    display: grid;
    gap: 12px;
    margin: 22px 0 18px;
}
.goal {
    display: flex;
    align-items: center;
    gap: 11px;
}
.goal i {
    width: 10px;
    height: 10px;
    flex-shrink: 0;
    border-radius: 3px;
}
.goal .grow {
    min-width: 0;
    flex: 1;
}
.goal b,
.goal small {
    display: block;
}
.goal small {
    font-size: 12px;
    color: var(--g-ink-3);
}
.goal input {
    width: 104px;
    flex-shrink: 0;
    text-align: right;
}
b {
    font-weight: 600;
}
.sum {
    margin-bottom: 18px;
}
</style>
