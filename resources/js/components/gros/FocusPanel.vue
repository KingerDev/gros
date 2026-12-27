<script setup lang="ts">
// Pravý panel „na očiach": koľko môžem minúť, rozpočty, ročné ciele, sporiace ciele.
import GoalModal from '@/components/gros/GoalModal.vue';
import ProgressBar from '@/components/gros/ProgressBar.vue';
import ResolutionList from '@/components/gros/ResolutionList.vue';
import type { FocusData } from '@/composables/useFocusPanel';
import { useGros } from '@/composables/useGros';
import { goalAdvice, goalPct } from '@/lib/goals';
import { Link } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

// `hidePlan`: na prehľade je plán mesiaca hneď vedľa na minci
const props = defineProps<{ data: FocusData; hidePlan?: boolean }>();

const { eur, eurS, num, catColor, budgetName, formatDate } = useGros();

const periodLabels: Record<string, string> = { week: 'týždeň', month: 'mesiac', year: 'rok' };

type Budget = FocusData['budgets'][number];
type Goal = FocusData['goals'][number];

function budgetPct(b: Budget): number {
    return b.limit > 0 ? (b.spent / b.limit) * 100 : 100;
}
function budgetColor(b: Budget): string {
    if (b.spent > b.limit) return 'var(--g-bad-fill)';
    if (b.projected > b.limit) return 'var(--g-warn-fill)';
    return 'var(--g-good-fill)';
}

const plan = computed(() => props.data.plan);
const planPct = computed(() => {
    const p = plan.value;
    if (!p || p.disposable <= 0) return 100;
    return Math.max(0, Math.min(100, (p.spent / p.disposable) * 100));
});
const planColor = computed(() => {
    const p = plan.value;
    if (!p) return 'var(--g-good-fill)';
    return p.safeToSpend < 0 ? 'var(--g-bad-fill)' : p.safeToSpend < p.disposable * 0.2 ? 'var(--g-warn-fill)' : 'var(--g-good-fill)';
});

const showGoal = ref(false);
const editGoal = ref<Goal | null>(null);
function openGoal(g: Goal | null) {
    editGoal.value = g;
    showGoal.value = true;
}
</script>

<template>
    <div style="display: flex; flex-direction: column; gap: 12px">
        <!-- Tento mesiac -->
        <section v-if="plan && !hidePlan" class="fp-card">
            <div class="fp-head">
                <span class="font-display">Tento mesiac · {{ plan.monthLabel }}</span>
                <Link href="/dashboard" class="fp-link">Prehľad →</Link>
            </div>
            <div style="font-size: 12px; font-weight: 500; color: var(--g-ink-3); margin-top: 10px">
                {{ plan.safeToSpend >= 0 ? 'Môžeš ešte minúť' : 'Prekročené o' }}
            </div>
            <div
                class="font-display"
                style="font-weight: 700; font-size: 28px; letter-spacing: -0.9px; margin-top: 2px"
                :style="{ color: planColor }"
            >
                {{ eurS(plan.safeToSpend) }}
            </div>
            <div style="font-size: 12px; font-weight: 600; color: var(--g-ink-2); margin: 3px 0 10px">
                <template v-if="plan.safeToSpend >= 0">≈ {{ eur(plan.dailyLimit) }} na deň · ešte {{ plan.daysLeft }} dní</template>
                <template v-else>Míňaš z peňazí, ktoré si plánoval nechať.</template>
            </div>
            <ProgressBar :pct="planPct" :color="planColor" :height="7" />
            <div
                style="font-size: 11.5px; font-weight: 600; margin-top: 7px"
                :style="{ color: plan.onTrack ? 'var(--g-plan-ok)' : 'var(--g-plan-bad)' }"
            >
                {{ plan.onTrack ? 'Pri tomto tempe ostane' : 'Pri tomto tempe skončíš na' }} {{ eurS(plan.projectedLeftover) }}
            </div>
        </section>

        <!-- Rozpočty -->
        <section class="fp-card">
            <div class="fp-head">
                <span class="font-display">Rozpočty</span>
                <Link href="/budgets" class="fp-link">Upraviť →</Link>
            </div>
            <div v-if="data.budgets.length" style="display: flex; flex-direction: column; gap: 11px; margin-top: 12px">
                <div v-for="b in data.budgets" :key="b.id">
                    <div style="display: flex; justify-content: space-between; gap: 8px; font-size: 12.5px; margin-bottom: 5px">
                        <span style="display: flex; align-items: center; gap: 7px; min-width: 0; font-weight: 600">
                            <span
                                style="width: 8px; height: 8px; border-radius: 3px; flex-shrink: 0"
                                :style="{ background: catColor(b.category_id) }"
                            ></span>
                            <span style="overflow: hidden; text-overflow: ellipsis; white-space: nowrap">{{ budgetName(b) }}</span>
                            <span v-if="b.period !== 'month'" style="color: var(--g-ink-4); font-weight: 500; flex-shrink: 0"
                                >· {{ periodLabels[b.period] ?? b.period }}</span
                            >
                        </span>
                        <span style="font-weight: 600; white-space: nowrap" :style="{ color: b.spent > b.limit ? 'var(--g-bad)' : 'var(--g-ink)' }">
                            {{ eur(b.spent) }} <span style="color: var(--g-ink-3); font-weight: 500">/ {{ eur(b.limit) }}</span>
                        </span>
                    </div>
                    <ProgressBar :pct="budgetPct(b)" :color="budgetColor(b)" :height="6" />
                </div>
            </div>
            <div v-else class="fp-empty">Žiadne rozpočty — <Link href="/budgets" style="text-decoration: underline">nastav si limity</Link>.</div>
        </section>

        <!-- Ročné ciele z Wrapped -->
        <section v-if="data.resolutions" class="fp-card">
            <div class="fp-head">
                <span class="font-display">Ciele na rok {{ data.resolutions.year }}</span>
                <Link href="/wrapped" class="fp-link">Wrapped →</Link>
            </div>
            <div style="margin-top: 12px; font-size: 13px"><ResolutionList :items="data.resolutions.items" compact /></div>
        </section>

        <!-- Sporiace ciele -->
        <section class="fp-card">
            <div class="fp-head">
                <span class="font-display">Sporiace ciele</span>
                <span style="display: flex; gap: 12px">
                    <button type="button" class="fp-link" style="color: var(--g-accent)" @click="openGoal(null)">+ Pridať</button>
                    <Link v-if="data.goals.length" href="/outlook" class="fp-link">Výhľad →</Link>
                </span>
            </div>
            <div v-if="data.goals.length" style="display: flex; flex-direction: column; gap: 11px; margin-top: 12px">
                <button v-for="g in data.goals" :key="g.id" type="button" style="display: block; width: 100%; text-align: left" @click="openGoal(g)">
                    <div style="display: flex; justify-content: space-between; gap: 8px; font-size: 12.5px; margin-bottom: 5px">
                        <span style="display: flex; align-items: center; gap: 7px; min-width: 0; font-weight: 600">
                            <span style="width: 8px; height: 8px; border-radius: 3px; flex-shrink: 0" :style="{ background: g.color }"></span>
                            <span style="overflow: hidden; text-overflow: ellipsis; white-space: nowrap">{{ g.name }}</span>
                        </span>
                        <span style="font-weight: 600; white-space: nowrap">{{ num(goalPct(g), 0) }} %</span>
                    </div>
                    <ProgressBar :pct="goalPct(g)" :color="g.color" :height="6" />
                    <div style="font-size: 11px; font-weight: 500; color: var(--g-ink-3); margin-top: 4px">
                        {{ eur(g.saved_amount) }} z {{ eur(g.target_amount) }}<template v-if="g.deadline"> · do {{ formatDate(g.deadline) }}</template
                        ><template v-if="g.deadline && goalAdvice(g)"> · {{ goalAdvice(g) }}</template>
                    </div>
                </button>
            </div>
            <div v-else class="fp-empty">Pomenuj si, na čo šetríš, a sleduj progres.</div>
        </section>

        <GoalModal v-if="showGoal" :goal="editGoal" @close="showGoal = false" />
    </div>
</template>

<style scoped>
.fp-card {
    background: var(--g-card);
    border-radius: 18px;
    padding: 16px 17px;
    box-shadow: var(--g-shadow);
}
.fp-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    font-weight: 700;
    font-size: 14.5px;
    letter-spacing: -0.2px;
}
.fp-link {
    font-size: 11.5px;
    font-weight: 700;
    color: var(--g-ink-3);
}
.fp-empty {
    color: var(--g-ink-4);
    font-weight: 600;
    font-size: 12.5px;
    padding-top: 10px;
}
</style>
