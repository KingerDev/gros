<script setup lang="ts">
import GrosMark from '@/components/gros/GrosMark.vue';
import GrosLayout from '@/layouts/GrosLayout.vue';
import { Head } from '@inertiajs/vue3';
import { ArrowUp } from 'lucide-vue-next';
import { nextTick, onMounted, ref } from 'vue';

interface Turn {
    role: 'user' | 'assistant';
    content: string;
    steps?: string[];
}

const examples = [
    'Koľko som tento mesiac minul a na čo najviac?',
    'Prečo som minulý mesiac minul viac než zvyčajne?',
    'V ktorom obchode kupujem kávu najlacnejšie?',
    'Ako sa mi tento rok darí s investíciami?',
    'Ako zapíšem, keď mi niekto preplatí časť nákupu?',
    'Do akej kategórie patrí darček pre kamaráta?',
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
                error.value = 'Platnosť stránky vypršala, obnov ju a skús to znova.';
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

// Otázka z poľa ⌘K sa položí hneď; z adresy zmizne, nech ju obnovenie stránky neopakuje
onMounted(() => {
    const q = new URLSearchParams(window.location.search).get('q');
    if (!q) return;
    window.history.replaceState(window.history.state, '', window.location.pathname);
    void ask(q);
});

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
    <GrosLayout title="Asistent" subtitle="Pozná tvoje dáta aj appku, nič nemení a rozhovor neukladá">
        <template v-if="turns.length" #action>
            <button type="button" class="g-btn" @click="reset">Nový rozhovor</button>
        </template>

        <div class="g-page talk" :class="{ blank: !turns.length }">
            <div v-if="!turns.length" class="hello">
                <GrosMark :size="64" />
                <h2 class="font-display">Čo chceš vedieť o svojich peniazoch?</h2>
            </div>

            <div v-else class="turns" aria-live="polite">
                <template v-for="(t, i) in turns" :key="i">
                    <p v-if="t.role === 'user'" class="me">{{ t.content }}</p>
                    <div v-else class="answer">
                        <template v-for="(b, bi) in blocks(t.content)" :key="bi">
                            <ul v-if="b.list">
                                <li v-for="(line, li) in b.lines" :key="li">
                                    <template v-for="(p, pi) in line" :key="pi"
                                        ><strong v-if="p.bold">{{ p.text }}</strong
                                        ><template v-else>{{ p.text }}</template></template
                                    >
                                </li>
                            </ul>
                            <p v-else>
                                <template v-for="(p, pi) in b.lines[0]" :key="pi"
                                    ><strong v-if="p.bold">{{ p.text }}</strong
                                    ><template v-else>{{ p.text }}</template></template
                                >
                            </p>
                        </template>
                        <details v-if="t.steps?.length" class="g-note">
                            <summary>Z čoho to vychádza</summary>
                            <p v-for="(s, si) in t.steps" :key="si">{{ s }}</p>
                        </details>
                    </div>
                </template>
                <p v-if="busy" class="g-note busy"><i></i>Pozerám sa do tvojich dát</p>
            </div>

            <div class="ask">
                <p v-if="error" class="g-note g-bad" role="alert">{{ error }}</p>
                <div class="field">
                    <textarea
                        ref="input"
                        v-model="question"
                        rows="1"
                        maxlength="1000"
                        placeholder="Napíš otázku"
                        aria-label="Otázka pre asistenta"
                        :disabled="busy"
                        @keydown="onKey"
                    ></textarea>
                    <button type="button" aria-label="Opýtať sa" :disabled="busy || !question.trim()" @click="ask()">
                        <ArrowUp :size="19" :stroke-width="2.4" />
                    </button>
                </div>
            </div>

            <div v-if="!turns.length" class="examples">
                <button v-for="e in examples" :key="e" type="button" @click="ask(e)">{{ e }}</button>
            </div>
            <div ref="bottom"></div>
        </div>
    </GrosLayout>
</template>

<style scoped>
.talk {
    display: flex;
    flex-direction: column;
    max-width: 760px;
    min-height: calc(100dvh - 180px);
    margin: 0 auto;
}
.blank {
    justify-content: center;
    padding-bottom: 8vh;
}
.hello {
    display: grid;
    justify-items: center;
    gap: 18px;
    margin-bottom: 26px;
    text-align: center;
}
.hello h2 {
    font-size: clamp(23px, 4cqi, 32px);
    font-weight: 700;
    letter-spacing: -0.8px;
    text-wrap: balance;
}
.turns {
    display: flex;
    flex: 1;
    flex-direction: column;
    gap: 22px;
    padding-bottom: 26px;
}
.me {
    align-self: flex-end;
    max-width: 82%;
    padding: 11px 16px;
    border-radius: 18px 18px 5px 18px;
    background: var(--g-accent-bg);
    white-space: pre-wrap;
}
.answer {
    font-size: 15px;
    line-height: 1.65;
}
.answer > * + * {
    margin-top: 10px;
}
.answer ul {
    display: grid;
    gap: 5px;
    padding-left: 19px;
    list-style: disc;
}
.answer li::marker {
    color: var(--g-ink-4);
}
strong {
    font-weight: 600;
}
summary {
    cursor: pointer;
}
details p {
    margin-top: 5px;
}
.busy {
    display: flex;
    align-items: center;
    gap: 9px;
}
.busy i {
    width: 8px;
    height: 8px;
    border-radius: 50%;
    background: var(--g-accent);
    animation: beat 1.1s ease-in-out infinite alternate;
}
@keyframes beat {
    to {
        opacity: 0.25;
        transform: scale(0.7);
    }
}
.ask {
    position: sticky;
    bottom: 0;
    padding: 10px 0 18px;
    background: linear-gradient(transparent, var(--g-bg) 14px);
}
.ask .g-note {
    margin-bottom: 8px;
}
.field {
    display: flex;
    align-items: flex-end;
    gap: 8px;
    padding: 7px 7px 7px 18px;
    border: 1px solid var(--g-line-2);
    border-radius: 20px;
    background: var(--g-card);
    box-shadow: var(--g-shadow);
}
.field:focus-within {
    border-color: var(--g-accent);
}
textarea {
    flex: 1;
    field-sizing: content;
    max-height: 170px;
    padding: 9px 0;
    border: 0;
    background: none;
    font-size: 16px;
    line-height: 1.4;
    color: var(--g-ink);
    outline: none;
    resize: none;
}
textarea::placeholder {
    color: var(--g-ink-3);
}
.field button {
    display: grid;
    width: 40px;
    height: 40px;
    place-items: center;
    border-radius: 14px;
    background: var(--g-primary);
    color: #fff;
}
.field button:disabled {
    background: var(--g-seg);
    color: var(--g-ink-4);
}
.examples {
    display: flex;
    flex-wrap: wrap;
    justify-content: center;
    gap: 8px;
}
.examples button {
    padding: 9px 15px;
    border-radius: 14px;
    background: var(--g-card);
    box-shadow: var(--g-shadow-sm);
    font-size: 13.5px;
    color: var(--g-ink-2);
    text-align: left;
}
.examples button:hover {
    color: var(--g-ink);
}
@media (max-width: 859.9px) {
    .ask {
        bottom: calc(76px + env(safe-area-inset-bottom));
    }
}
</style>
