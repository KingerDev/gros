<script setup lang="ts">
import { useGros } from '@/composables/useGros';
import GrosLayout from '@/layouts/GrosLayout.vue';
import { Head } from '@inertiajs/vue3';
import { nextTick, ref } from 'vue';

interface Turn {
    role: 'user' | 'assistant';
    content: string;
    steps?: string[];
}

const { primary, primarySoft, hexToRgba } = useGros();

const examples = [
    'Koľko som tento mesiac minul a na čo najviac?',
    'Prečo som minulý mesiac minul viac než zvyčajne?',
    'V ktorom obchode kupujem kávu najlacnejšie?',
    'Ako sa mi tento rok darí s investíciami?',
    'Koľko ma mesačne stoja predplatné a splátky?',
];

// Rozhovor žije len v otvorenej stránke — server si ho neukladá
const turns = ref<Turn[]>([]);
const question = ref('');
const busy = ref(false);
const error = ref('');
const bottom = ref<HTMLElement | null>(null);
const input = ref<HTMLTextAreaElement | null>(null);

const csrfToken = () => document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';

async function scrollDown() {
    await nextTick();
    bottom.value?.scrollIntoView({ behavior: 'smooth', block: 'end' });
}

async function ask(text?: string) {
    const q = (text ?? question.value).trim();
    if (!q || busy.value) return;

    const history = turns.value.map((t) => ({ role: t.role, content: t.content }));
    turns.value.push({ role: 'user', content: q });
    question.value = '';
    error.value = '';
    busy.value = true;
    void scrollDown();

    try {
        const r = await fetch('/assistant/ask', {
            method: 'POST',
            body: JSON.stringify({ question: q, history }),
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrfToken(),
                'X-Requested-With': 'XMLHttpRequest',
            },
            credentials: 'same-origin',
        });

        if (r.ok) {
            const data = (await r.json()) as { answer: string; steps: string[] };
            turns.value.push({ role: 'assistant', content: data.answer, steps: data.steps });
        } else {
            // nezodpovedaná otázka sa vráti do poľa, nech ju netreba písať znova
            turns.value.pop();
            question.value = q;
            if (r.status === 422) {
                const errors = (await r.json()).errors as Record<string, string[]> | undefined;
                error.value = Object.values(errors ?? {})[0]?.[0] ?? 'Na toto sa nepodarilo odpovedať.';
            } else if (r.status === 419) {
                error.value = 'Platnosť stránky vypršala — obnov ju a skús to znova.';
            } else if (r.status === 429) {
                error.value = 'Príliš veľa otázok naraz, skús to o chvíľu.';
            } else {
                error.value = 'Asistent teraz neodpovedá, skús to znova.';
            }
        }
    } catch {
        turns.value.pop();
        question.value = q;
        error.value = 'Spojenie zlyhalo, skús to znova.';
    } finally {
        busy.value = false;
        void scrollDown();
        void nextTick(() => input.value?.focus());
    }
}

function onKey(e: KeyboardEvent) {
    if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) {
        e.preventDefault();
        void ask();
    }
}

function reset() {
    turns.value = [];
    error.value = '';
}

/** Odpoveď je obyčajný text s **tučným** a riadkami začínajúcimi pomlčkou — nič sa nevkladá ako HTML. */
interface Block {
    list: boolean;
    lines: { text: string; bold: boolean }[][];
}
function inline(text: string) {
    return text
        .split(/(\*\*[^*]+\*\*)/g)
        .filter(Boolean)
        .map((part) => (/^\*\*[^*]+\*\*$/.test(part) ? { text: part.slice(2, -2), bold: true } : { text: part, bold: false }));
}
function blocks(text: string): Block[] {
    const out: Block[] = [];
    for (const raw of text.split('\n')) {
        const line = raw.trim();
        if (!line) continue;
        const item = /^[-•*]\s+/.test(line);
        const content = inline(item ? line.replace(/^[-•*]\s+/, '') : line.replace(/^#+\s*/, ''));
        const last = out[out.length - 1];
        if (item && last?.list) last.lines.push(content);
        else out.push({ list: item, lines: [content] });
    }
    return out;
}
</script>

<template>
    <Head title="Asistent" />
    <GrosLayout title="Asistent" subtitle="Opýtaj sa na svoje peniaze — odpovedá z tvojich dát">
        <template v-if="turns.length" #action>
            <button
                type="button"
                style="padding: 10px 14px; border-radius: 12px; background: #fff; color: #61637a; font-size: 13px; font-weight: 700"
                @click="reset"
            >
                Nový rozhovor
            </button>
        </template>

        <div class="gros-rise" style="max-width: 760px; margin: 0 auto">
            <div v-if="!turns.length" style="background: #fff; border-radius: 20px; padding: 22px; box-shadow: 0 4px 18px rgba(60, 55, 40, 0.05)">
                <div style="font-size: 15px; font-weight: 800; margin-bottom: 4px">Na čo sa môžeš opýtať</div>
                <div style="font-size: 13px; color: #9a9cab; font-weight: 600; line-height: 1.55; margin-bottom: 14px">
                    Asistent vidí tvoje transakcie, položky z dokladov, investície, úvery, rozpočty aj ciele. Čísla si vždy vytiahne z aplikácie, nič
                    nemení a rozhovor sa neukladá.
                </div>
                <div style="display: flex; flex-direction: column; gap: 8px">
                    <button
                        v-for="e in examples"
                        :key="e"
                        type="button"
                        style="
                            text-align: left;
                            padding: 12px 14px;
                            border-radius: 13px;
                            background: #f5f4ef;
                            font-size: 13.5px;
                            font-weight: 700;
                            color: #20212e;
                        "
                        @click="ask(e)"
                    >
                        {{ e }}
                    </button>
                </div>
            </div>

            <div v-else style="display: flex; flex-direction: column; gap: 12px">
                <template v-for="(t, i) in turns" :key="i">
                    <div
                        v-if="t.role === 'user'"
                        style="
                            align-self: flex-end;
                            max-width: 85%;
                            padding: 11px 15px;
                            border-radius: 16px 16px 4px 16px;
                            color: #fff;
                            font-size: 14px;
                            font-weight: 600;
                            white-space: pre-wrap;
                        "
                        :style="{ background: primary }"
                    >
                        {{ t.content }}
                    </div>
                    <div
                        v-else
                        style="
                            align-self: flex-start;
                            max-width: 100%;
                            background: #fff;
                            border-radius: 16px 16px 16px 4px;
                            padding: 14px 16px;
                            box-shadow: 0 4px 18px rgba(60, 55, 40, 0.05);
                        "
                    >
                        <template v-for="(b, bi) in blocks(t.content)" :key="bi">
                            <ul v-if="b.list" style="margin: 6px 0; padding-left: 18px; list-style: disc">
                                <li v-for="(line, li) in b.lines" :key="li" style="font-size: 14px; line-height: 1.55; margin: 3px 0">
                                    <template v-for="(p, pi) in line" :key="pi"
                                        ><strong v-if="p.bold" style="font-weight: 800">{{ p.text }}</strong
                                        ><template v-else>{{ p.text }}</template></template
                                    >
                                </li>
                            </ul>
                            <p v-else style="font-size: 14px; line-height: 1.6; margin: 0 0 8px">
                                <template v-for="(p, pi) in b.lines[0]" :key="pi"
                                    ><strong v-if="p.bold" style="font-weight: 800">{{ p.text }}</strong
                                    ><template v-else>{{ p.text }}</template></template
                                >
                            </p>
                        </template>
                        <details v-if="t.steps?.length" style="margin-top: 6px">
                            <summary style="font-size: 11.5px; font-weight: 700; color: #9a9cab; cursor: pointer">
                                Z čoho to vychádza ({{ t.steps.length }})
                            </summary>
                            <div
                                v-for="(s, si) in t.steps"
                                :key="si"
                                style="font-size: 11.5px; font-weight: 600; color: #9a9cab; margin-top: 4px; line-height: 1.45"
                            >
                                {{ s }}
                            </div>
                        </details>
                    </div>
                </template>

                <div
                    v-if="busy"
                    style="
                        align-self: flex-start;
                        background: #fff;
                        border-radius: 16px;
                        padding: 12px 16px;
                        font-size: 13px;
                        font-weight: 700;
                        color: #9a9cab;
                    "
                >
                    Pozerám sa do tvojich dát…
                </div>
            </div>

            <div v-if="error" style="color: #e8544e; font-size: 12.5px; font-weight: 700; margin-top: 12px">{{ error }}</div>

            <div
                style="
                    display: flex;
                    align-items: flex-end;
                    gap: 10px;
                    background: #fff;
                    border-radius: 18px;
                    padding: 10px 10px 10px 16px;
                    margin-top: 14px;
                    box-shadow: 0 4px 18px rgba(60, 55, 40, 0.05);
                "
                :style="{ outline: `2px solid ${hexToRgba(primary, 0.12)}` }"
            >
                <textarea
                    ref="input"
                    v-model="question"
                    rows="1"
                    maxlength="1000"
                    placeholder="Napíš otázku…"
                    style="
                        flex: 1;
                        resize: none;
                        border: 0;
                        outline: none;
                        background: transparent;
                        font-size: 14.5px;
                        font-weight: 600;
                        line-height: 1.5;
                        padding: 8px 0;
                        max-height: 140px;
                        field-sizing: content;
                    "
                    :disabled="busy"
                    @keydown="onKey"
                ></textarea>
                <button
                    type="button"
                    style="color: #fff; font-weight: 800; font-size: 14px; padding: 11px 16px; border-radius: 13px; flex-shrink: 0"
                    :style="{ background: primary, boxShadow: `0 8px 18px ${primarySoft}`, opacity: busy || !question.trim() ? 0.5 : 1 }"
                    :disabled="busy || !question.trim()"
                    @click="ask()"
                >
                    Opýtať sa
                </button>
            </div>
            <div ref="bottom" style="height: 8px"></div>
        </div>
    </GrosLayout>
</template>
