<script setup lang="ts">
// Ročná analýza od Clauda: zhrnutie, sekcie s grafmi, odporúčania a návrh cieľov.
import ConfirmDelete from '@/components/gros/ConfirmDelete.vue';
import ResolutionList from '@/components/gros/ResolutionList.vue';
import WrappedChart from '@/components/gros/WrappedChart.vue';
import { useGros } from '@/composables/useGros';
import { GOAL_TYPES, paragraphs, type NextResolution, type WrappedAnalysis, type WrappedData, type WrappedHistoryRow } from '@/lib/wrapped';
import { router } from '@inertiajs/vue3';
import { Check, Target } from 'lucide-vue-next';
import { reactive, ref, watch } from 'vue';

const props = defineProps<{
    year: number;
    data: WrappedData;
    history: WrappedHistoryRow[];
    analysis: WrappedAnalysis;
    nextResolutions: NextResolution[];
}>();

const { formatDate, masked } = useGros();
/** Odseky textu od Clauda, v súkromnom režime bez súm. */
const say = (text: string) => paragraphs(masked(text));

const TONES = { good: 'Darí sa', warn: 'Pozor', neutral: '' };

// návrh cieľov — dá sa odškrtnúť a upraviť cieľovú hodnotu
const draft = reactive<{ on: boolean; target: number }[]>([]);
function resetDraft() {
    draft.splice(0, draft.length, ...props.analysis.goals.map((g) => ({ on: true, target: g.target })));
}
resetDraft();
watch(() => props.analysis, resetDraft);

const showProposal = ref(props.nextResolutions.length === 0);
watch(
    () => props.nextResolutions.length,
    (n) => (showProposal.value = n === 0),
);
const saving = ref(false);

function prefix(i: number): string {
    const g = props.analysis.goals[i];
    if (g.type === 'category_max') return g.label.split(' najviac ')[0] + ' najviac';
    return GOAL_TYPES[g.type]?.label ?? g.label;
}

function saveGoals() {
    saving.value = true;
    const goals = props.analysis.goals
        .filter((g, i) => draft[i].on && draft[i].target > 0)
        .map((g) => ({ type: g.type, target: draft[props.analysis.goals.indexOf(g)].target, categoryId: g.categoryId, reason: g.reason }));
    router.post('/wrapped/' + props.year + '/resolutions', { goals }, { preserveScroll: true, onFinish: () => (saving.value = false) });
}

function removeResolution(id: number) {
    router.delete('/wrapped/resolutions/' + id, { preserveScroll: true });
}
</script>

<template>
    <div class="g-grid">
        <section class="g-card">
            <p class="g-lead">Rok {{ year }} očami Clauda</p>
            <h2 class="headline font-display">{{ masked(analysis.headline) }}</h2>
            <div class="columns">
                <p v-for="(p, i) in say(analysis.summary)" :key="i" class="text">{{ p }}</p>
            </div>
            <p v-if="analysis.generatedAt" class="g-note" style="margin-top: 14px">
                Napísané {{ formatDate(analysis.generatedAt.slice(0, 10)) }}<template v-if="data.partial"> z predbežných čísel</template>
            </p>
        </section>

        <section v-if="data.resolutions?.length || analysis.resolutionsReview" class="g-card">
            <h2 class="g-h2">Ciele na rok {{ year }}</h2>
            <p v-for="(p, i) in say(analysis.resolutionsReview)" :key="i" class="text">{{ p }}</p>
            <div v-if="data.resolutions?.length" style="margin-top: 16px"><ResolutionList :items="data.resolutions" /></div>
        </section>

        <section
            v-for="(s, i) in analysis.sections"
            :key="i"
            class="g-card half"
            :class="{ wide: analysis.sections.length % 2 && i === analysis.sections.length - 1 }"
        >
            <div class="g-head">
                <h2>{{ masked(s.title) }}</h2>
                <span v-if="TONES[s.tone]" class="g-pill" :class="s.tone">{{ TONES[s.tone] }}</span>
            </div>
            <p v-for="(p, j) in say(s.body)" :key="j" class="text">{{ p }}</p>
            <div v-if="s.chart !== 'none'" style="margin-top: 18px"><WrappedChart :kind="s.chart" :data="data" :history="history" /></div>
        </section>

        <section v-if="analysis.recommendations.length" class="g-card half">
            <h2 class="g-h2">Čo skúsiť v roku {{ year + 1 }}</h2>
            <ol>
                <li v-for="(r, i) in analysis.recommendations" :key="i">
                    <p>
                        <b>{{ masked(r.title) }}</b> <span v-if="r.impact" class="g-good">{{ masked(r.impact) }}</span>
                    </p>
                    <p class="text">{{ masked(r.body) }}</p>
                </li>
            </ol>
        </section>

        <section class="g-card" :class="{ half: analysis.recommendations.length }">
            <div class="g-head">
                <h2>Ciele na rok {{ year + 1 }}</h2>
                <button
                    v-if="nextResolutions.length && !showProposal && analysis.goals.length"
                    type="button"
                    class="g-textlink"
                    @click="showProposal = true"
                >
                    Nahradiť návrhom
                </button>
            </div>

            <div v-if="nextResolutions.length" class="goals">
                <div v-for="r in nextResolutions" :key="r.id" class="goal">
                    <Target :size="17" style="flex: none; color: var(--g-accent)" />
                    <span>
                        <b>{{ masked(r.label) }}</b>
                        <small v-if="r.reason">{{ masked(r.reason) }}</small>
                    </span>
                    <ConfirmDelete label="Zrušiť cieľ" question="Zrušiť?" @confirm="removeResolution(r.id)" />
                </div>
                <p class="g-note">Priebeh bude počas roka {{ year + 1 }} na Prehľade aj tu.</p>
            </div>

            <div v-if="showProposal && analysis.goals.length" class="goals">
                <p class="g-note">Návrh od Clauda. Odškrtni, čo nechceš, a uprav čísla podľa seba.</p>
                <label v-for="(g, i) in analysis.goals" :key="i" class="goal g-tile" :class="{ off: !draft[i].on }">
                    <input v-model="draft[i].on" type="checkbox" />
                    <span>
                        <b
                            >{{ prefix(i) }}
                            <input v-model.number="draft[i].target" type="number" min="0" step="any" aria-label="Cieľ" :disabled="!draft[i].on" />
                            {{ GOAL_TYPES[g.type]?.unit }}</b
                        >
                        <small>{{ masked(g.reason) }}</small>
                    </span>
                </label>
                <div class="actions">
                    <button type="button" class="g-btn primary" :disabled="saving || !draft.some((x) => x.on)" @click="saveGoals">
                        <Check :size="15" /> {{ saving ? 'Ukladám…' : `Prijať ciele na ${year + 1}` }}
                    </button>
                    <button v-if="nextResolutions.length" type="button" class="g-btn" @click="showProposal = false">Zrušiť</button>
                </div>
            </div>
            <p v-else-if="!nextResolutions.length" class="g-note" style="margin-top: 12px">Analýza nenavrhla žiadne ciele.</p>
        </section>
    </div>
</template>

<style scoped>
.headline {
    max-width: 30ch;
    margin-top: 6px;
    font-size: clamp(24px, 3.4cqi, 34px);
    font-weight: 700;
    line-height: 1.15;
    letter-spacing: -0.8px;
    text-wrap: balance;
}
.text {
    max-width: 78ch;
    margin-top: 10px;
    line-height: 1.65;
    color: var(--g-ink-2);
}
.columns {
    columns: 2 380px;
    column-gap: 40px;
    margin-top: 14px;
}
.columns .text {
    margin: 0 0 10px;
    break-inside: avoid;
}
.wide {
    grid-column: 1 / -1;
}
ol {
    display: grid;
    gap: 16px;
    margin-top: 14px;
    counter-reset: tip;
}
li {
    position: relative;
    padding-left: 34px;
    counter-increment: tip;
}
li::before {
    position: absolute;
    left: 0;
    font-family: 'Bricolage Grotesque', ui-sans-serif, system-ui, sans-serif;
    font-size: 20px;
    font-weight: 700;
    line-height: 1.1;
    color: var(--g-ink-4);
    content: counter(tip);
}
li .text {
    margin-top: 3px;
    font-size: 13.5px;
}
b {
    font-weight: 600;
}
.goals {
    display: grid;
    gap: 10px;
    margin-top: 14px;
}
.goal {
    display: flex;
    align-items: center;
    gap: 12px;
}
.goal > span {
    flex: 1;
}
label.goal {
    align-items: flex-start;
    cursor: pointer;
}
.off {
    opacity: 0.55;
}
small {
    display: block;
    margin-top: 3px;
    font-size: 12.5px;
    font-weight: 400;
    line-height: 1.5;
    color: var(--g-ink-3);
}
input[type='checkbox'] {
    width: 18px;
    height: 18px;
    margin-top: 4px;
    border-radius: 5px;
    accent-color: var(--g-primary);
}
input[type='number'] {
    width: 104px;
    margin: 0 4px;
    padding: 4px 9px;
    border: 1px solid var(--g-line-2);
    border-radius: 9px;
    background: var(--g-card);
    font-weight: 600;
    color: var(--g-ink);
}
.actions {
    display: flex;
    gap: 8px;
}
</style>
