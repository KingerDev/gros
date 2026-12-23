<script setup lang="ts">
// Ročná analýza od Clauda: zhrnutie, sekcie s grafmi, odporúčania a návrh cieľov.
import Card from '@/components/gros/Card.vue';
import ResolutionList from '@/components/gros/ResolutionList.vue';
import WrappedChart from '@/components/gros/WrappedChart.vue';
import { useGros } from '@/composables/useGros';
import { GOAL_TYPES, paragraphs, type NextResolution, type WrappedAnalysis, type WrappedData, type WrappedHistoryRow } from '@/lib/wrapped';
import { router } from '@inertiajs/vue3';
import { Check, Lightbulb, Target, Trash2 } from 'lucide-vue-next';
import { reactive, ref, watch } from 'vue';

const props = defineProps<{
    year: number;
    data: WrappedData;
    history: WrappedHistoryRow[];
    analysis: WrappedAnalysis;
    nextResolutions: NextResolution[];
}>();

const { primary, formatDate } = useGros();

const TONES = {
    good: { color: '#2ba35a', label: 'Darí sa' },
    warn: { color: '#e8a23a', label: 'Pozor' },
    neutral: { color: '#9a9cab', label: '' },
};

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
    <div style="display: flex; flex-direction: column; gap: 18px">
        <!-- zhrnutie -->
        <Card>
            <div style="font-size: 12px; font-weight: 800; letter-spacing: 0.6px; color: #9a9cab; text-transform: uppercase">Analýza roka {{ year }} od Clauda</div>
            <div class="font-display" style="font-size: 24px; font-weight: 800; letter-spacing: -0.5px; margin-top: 8px; line-height: 1.25">{{ analysis.headline }}</div>
            <p v-for="(p, i) in paragraphs(analysis.summary)" :key="i" class="wa-p">{{ p }}</p>
            <div v-if="analysis.generatedAt" style="font-size: 12px; color: #9a9cab; margin-top: 12px">
                Napísané {{ formatDate(analysis.generatedAt.slice(0, 10)) }}<template v-if="data.partial"> · z predbežných čísel</template>
            </div>
        </Card>

        <!-- ako dopadli ciele na tento rok -->
        <Card v-if="data.resolutions?.length || analysis.resolutionsReview" :title="'Ciele na rok ' + year">
            <p v-for="(p, i) in paragraphs(analysis.resolutionsReview)" :key="i" class="wa-p">{{ p }}</p>
            <div v-if="data.resolutions?.length" style="margin-top: 14px">
                <ResolutionList :items="data.resolutions" />
            </div>
        </Card>

        <!-- sekcie -->
        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(340px, 1fr)); gap: 18px">
            <div v-for="(s, i) in analysis.sections" :key="i" class="wa-section" :style="{ borderTopColor: TONES[s.tone].color }">
                <div style="display: flex; justify-content: space-between; align-items: center; gap: 8px">
                    <div class="font-display" style="font-weight: 800; font-size: 17px; letter-spacing: -0.3px">{{ s.title }}</div>
                    <span v-if="TONES[s.tone].label" style="font-size: 11px; font-weight: 800" :style="{ color: TONES[s.tone].color }">{{ TONES[s.tone].label }}</span>
                </div>
                <p v-for="(p, j) in paragraphs(s.body)" :key="j" class="wa-p">{{ p }}</p>
                <div v-if="s.chart !== 'none'" style="margin-top: 16px">
                    <WrappedChart :kind="s.chart" :data="data" :history="history" />
                </div>
            </div>
        </div>

        <!-- odporúčania -->
        <Card v-if="analysis.recommendations.length" :title="'Čo skúsiť v roku ' + (year + 1)">
            <div style="display: flex; flex-direction: column; gap: 14px; margin-top: 14px">
                <div v-for="(r, i) in analysis.recommendations" :key="i" style="display: flex; gap: 12px">
                    <div style="flex: none; width: 30px; height: 30px; border-radius: 10px; display: grid; place-items: center; background: #fff4e0; color: #b46b00">
                        <Lightbulb :size="16" />
                    </div>
                    <div style="flex: 1">
                        <div style="display: flex; flex-wrap: wrap; gap: 8px; align-items: center">
                            <b style="font-size: 15px">{{ r.title }}</b>
                            <span v-if="r.impact" style="font-size: 12px; font-weight: 800; padding: 3px 8px; border-radius: 999px; background: #e6f7ec; color: #1e8449">{{ r.impact }}</span>
                        </div>
                        <div style="font-size: 14px; color: #3a3c4a; line-height: 1.55; margin-top: 4px">{{ r.body }}</div>
                    </div>
                </div>
            </div>
        </Card>

        <!-- ciele na ďalší rok -->
        <Card :title="'Ciele na rok ' + (year + 1)">
            <template #right>
                <button v-if="nextResolutions.length && !showProposal && analysis.goals.length" class="wa-btn" @click="showProposal = true">Nahradiť návrhom</button>
            </template>

            <div v-if="nextResolutions.length" style="display: flex; flex-direction: column; gap: 10px; margin-top: 14px">
                <div v-for="r in nextResolutions" :key="r.id" style="display: flex; align-items: center; gap: 10px; font-size: 14px">
                    <Target :size="16" :style="{ color: primary, flex: 'none' }" />
                    <div style="flex: 1">
                        <b>{{ r.label }}</b>
                        <div v-if="r.reason" style="font-size: 12px; color: #9a9cab">{{ r.reason }}</div>
                    </div>
                    <button class="wa-icon" title="Zrušiť cieľ" @click="removeResolution(r.id)"><Trash2 :size="15" /></button>
                </div>
                <div style="font-size: 12px; color: #9a9cab">Priebeh uvidíš počas roka {{ year + 1 }} na dashboarde a vo Wrapped.</div>
            </div>

            <div v-if="showProposal && analysis.goals.length" style="margin-top: 14px">
                <div style="font-size: 13px; color: #6b6d7b; margin-bottom: 10px">Claude navrhuje tieto ciele. Odškrtni, čo nechceš, a uprav čísla podľa seba.</div>
                <div style="display: flex; flex-direction: column; gap: 12px">
                    <label v-for="(g, i) in analysis.goals" :key="i" class="wa-goal" :style="{ opacity: draft[i].on ? 1 : 0.5 }">
                        <input v-model="draft[i].on" type="checkbox" style="margin-top: 4px" />
                        <div style="flex: 1">
                            <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 6px; font-size: 14px; font-weight: 700">
                                {{ prefix(i) }}
                                <input v-model.number="draft[i].target" type="number" min="0" step="any" class="wa-input" :disabled="!draft[i].on" />
                                {{ GOAL_TYPES[g.type]?.unit }}
                            </div>
                            <div style="font-size: 12px; color: #6b6d7b; margin-top: 3px">{{ g.reason }}</div>
                        </div>
                    </label>
                </div>
                <div style="display: flex; gap: 8px; margin-top: 14px">
                    <button class="wa-btn" :style="{ background: primary, color: '#fff' }" :disabled="saving || !draft.some((x) => x.on)" @click="saveGoals">
                        <Check :size="15" /> {{ saving ? 'Ukladám…' : 'Prijať ciele na ' + (year + 1) }}
                    </button>
                    <button v-if="nextResolutions.length" class="wa-btn" @click="showProposal = false">Zrušiť</button>
                </div>
            </div>
            <div v-else-if="!nextResolutions.length" style="font-size: 13px; color: #9a9cab; margin-top: 12px">Analýza nenavrhla žiadne ciele.</div>
        </Card>
    </div>
</template>

<style scoped>
.wa-p {
    margin-top: 10px;
    font-size: 15px;
    line-height: 1.6;
    color: #3a3c4a;
}
.wa-section {
    background: #fff;
    border-radius: 20px;
    padding: 22px;
    box-shadow: 0 4px 18px rgba(60, 55, 40, 0.05);
    border-top: 4px solid #9a9cab;
}
.wa-btn {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 8px 12px;
    border-radius: 12px;
    background: #fff;
    color: #3a3c4a;
    font-weight: 700;
    font-size: 13px;
    box-shadow: 0 2px 8px rgba(60, 55, 40, 0.08);
}
.wa-btn:disabled {
    opacity: 0.6;
}
.wa-icon {
    padding: 6px;
    border-radius: 8px;
    color: #9a9cab;
}
.wa-icon:hover {
    color: #e8544e;
    background: #fdeaea;
}
.wa-goal {
    display: flex;
    gap: 10px;
    padding: 12px;
    border-radius: 14px;
    background: #f8f7f3;
    cursor: pointer;
}
.wa-input {
    width: 110px;
    padding: 4px 8px;
    border-radius: 8px;
    border: 1px solid #e2e0da;
    background: #fff;
    font-weight: 700;
}
</style>
