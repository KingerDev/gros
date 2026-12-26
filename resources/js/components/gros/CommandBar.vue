<script setup lang="ts">
// Jedno pole na všetko (⌘K): „obed 12,50" zapíše výdavok, slovo otvorí stránku,
// vyhľadá v transakciách alebo sa opýta asistenta.
import TransactionModal from '@/components/gros/TransactionModal.vue';
import { useCommand } from '@/composables/useCommand';
import { useGros } from '@/composables/useGros';
import { AREAS, SETTINGS_AREA } from '@/lib/nav';
import { parseEntry, type QuickEntry } from '@/lib/quickEntry';
import { router, usePage } from '@inertiajs/vue3';
import { CornerDownLeft, PenLine, Plus, Search, Sparkles } from 'lucide-vue-next';
import { computed, nextTick, ref, watch, type Component } from 'vue';

const { open } = useCommand();
const { eur, categoryById, catGlyph, recentCategoryIds, tintOf, inkOf, formatDate } = useGros();
const page = usePage();

const quick = computed(() => page.props.quick as { accounts: { id: number; name: string }[]; accountId: number | null } | null);

const text = ref('');
const field = ref<HTMLInputElement | null>(null);
const list = ref<HTMLElement | null>(null);
const active = ref(0);

// po zatvorení sa vráti tam, odkiaľ sa pole otvorilo
let opener: HTMLElement | null = null;
watch(open, async (isOpen) => {
    if (!isOpen) {
        opener?.focus?.();
        return;
    }
    opener = document.activeElement as HTMLElement | null;
    text.value = '';
    active.value = 0;
    failed.value = '';
    await nextTick();
    field.value?.focus();
});

// ── Zápis transakcie ────────────────────────────────────────────────────
const entry = computed<QuickEntry | null>(() => (quick.value?.accounts.length ? parseEntry(text.value) : null));
const suggested = ref<number | null>(null);
const picked = ref<number | null>(null);
const accountId = ref<number | null>(null);
const saving = ref(false);
const failed = ref('');

const categoryId = computed(() => {
    const id = picked.value ?? suggested.value;
    return id && categoryById(id)?.type === entry.value?.type ? id : null;
});
const choices = computed(() => {
    const ids = [suggested.value, ...recentCategoryIds.value].filter((id): id is number => !!id && categoryById(id)?.type === entry.value?.type);
    return [...new Set(ids)].slice(0, 6);
});

let timer: ReturnType<typeof setTimeout> | undefined;
watch(
    () => [entry.value?.note, entry.value?.type] as const,
    ([note, type]) => {
        clearTimeout(timer);
        suggested.value = null;
        if (!note || !type || note.length < 3) return;
        timer = setTimeout(async () => {
            try {
                const r = await fetch(`/transactions/suggest-category?${new URLSearchParams({ note, type })}`, {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                });
                const id = (await r.json()).category_id as number | null;
                if (entry.value?.note === note && entry.value.type === type) suggested.value = id;
            } catch {
                // bez návrhu sa kategória vyberie ručne
            }
        }, 180);
    },
);
watch(text, () => {
    active.value = 0;
    failed.value = '';
    if (!text.value) picked.value = null;
});

function save() {
    const e = entry.value;
    if (!e || saving.value) return;
    if (!categoryId.value) return openForm();
    saving.value = true;
    router.post(
        '/transactions',
        { ...e, category_id: categoryId.value, account_id: accountId.value ?? quick.value!.accountId },
        {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => (open.value = false),
            onError: (errors) => (failed.value = Object.values(errors)[0] ?? 'Transakciu sa nepodarilo uložiť.'),
            onFinish: () => (saving.value = false),
        },
    );
}

const form = ref<(Partial<QuickEntry> & { category_id?: number | null; account_id?: number | null }) | null>(null);
function openForm() {
    form.value = entry.value ? { ...entry.value, category_id: categoryId.value, account_id: accountId.value } : {};
    open.value = false;
}

// ── Stránky, hľadanie, asistent ─────────────────────────────────────────
interface Result {
    key: string;
    label: string;
    hint?: string;
    icon: Component;
    run: () => void;
}

const norm = (s: string) =>
    s
        .normalize('NFD')
        .replace(/\p{Diacritic}/gu, '')
        .toLowerCase();

function go(href: string) {
    open.value = false;
    router.visit(href);
}

const results = computed<Result[]>(() => {
    const raw = text.value.trim();
    const q = norm(raw);
    const out: Result[] = [];

    if (entry.value) out.push({ key: 'form', label: 'Doplniť vo formulári', hint: 'doklad, udalosť, dátum', icon: PenLine, run: openForm });
    else if (!q || norm('Nová transakcia pridať zapísať výdavok príjem').includes(q))
        out.push({ key: 'new', label: 'Nová transakcia', hint: 'celý formulár', icon: Plus, run: openForm });

    const pages = [...AREAS, SETTINGS_AREA].flatMap((a) => a.items.map((i) => ({ ...i, area: a.label })));
    const hits = q
        ? pages
              .map((p) => ({ p, rank: norm(p.label).startsWith(q) ? 0 : norm(p.label).includes(q) ? 1 : norm(p.words ?? '').includes(q) ? 2 : 9 }))
              .filter((x) => x.rank < 9)
              .sort((a, b) => a.rank - b.rank)
              .map((x) => x.p)
        : pages;
    if (!entry.value)
        for (const p of hits) out.push({ key: p.href, label: p.label, hint: p.area === p.label ? '' : p.area, icon: p.icon, run: () => go(p.href) });

    if (q.length > 1 && !entry.value) {
        out.push({
            key: 'find',
            label: `Hľadať „${raw}“ v transakciách`,
            icon: Search,
            run: () => go(`/transactions?${new URLSearchParams({ period: 'all', q: raw })}`),
        });
        out.push({
            key: 'ask',
            label: `Opýtať sa asistenta: ${raw}`,
            icon: Sparkles,
            run: () => go(`/assistant?${new URLSearchParams({ q: raw })}`),
        });
    }
    return out;
});

// zápis je nultý riadok, výsledky idú za ním
const offset = computed(() => (entry.value ? 1 : 0));
const count = computed(() => results.value.length + offset.value);

function move(by: number) {
    active.value = (active.value + by + count.value) % count.value;
    nextTick(() => list.value?.querySelector('[data-active="true"]')?.scrollIntoView({ block: 'nearest' }));
}
function enter() {
    if (entry.value && active.value === 0) save();
    else results.value[active.value - offset.value]?.run();
}
</script>

<template>
    <Teleport to="body">
        <Transition name="cmd">
            <div v-if="open" class="scrim" @mousedown.self="open = false" @keydown.esc="open = false">
                <div class="panel" role="dialog" aria-modal="true" aria-label="Zapísať alebo hľadať">
                    <label class="field">
                        <Search :size="19" :stroke-width="2.1" />
                        <input
                            ref="field"
                            v-model="text"
                            type="text"
                            placeholder="obed 12,50"
                            autocomplete="off"
                            spellcheck="false"
                            aria-label="Zapísať transakciu, nájsť stránku alebo sa opýtať"
                            @keydown.down.prevent="move(1)"
                            @keydown.up.prevent="move(-1)"
                            @keydown.enter.prevent="enter"
                        />
                        <button type="button" class="esc" @click="open = false">Zavrieť</button>
                    </label>

                    <div ref="list" class="list">
                        <section v-if="entry" class="entry" :class="{ on: active === 0 }" :data-active="active === 0" @mouseenter="active = 0">
                            <div class="what">
                                <span
                                    class="g-avatar"
                                    :style="
                                        categoryId
                                            ? { background: tintOf(categoryById(categoryId)!.color), color: inkOf(categoryById(categoryId)!.color) }
                                            : { background: 'var(--g-track)', color: 'var(--g-ink-3)' }
                                    "
                                    >{{ categoryId ? catGlyph(categoryId) : '?' }}</span
                                >
                                <div>
                                    <strong>{{ entry.note }}</strong>
                                    <small>
                                        {{ entry.type === 'income' ? 'Príjem' : 'Výdavok' }}, {{ formatDate(entry.date) }},
                                        <select
                                            v-if="quick!.accounts.length > 1"
                                            :value="accountId ?? quick!.accountId"
                                            aria-label="Účet"
                                            @change="accountId = Number(($event.target as HTMLSelectElement).value)"
                                        >
                                            <option v-for="a in quick!.accounts" :key="a.id" :value="a.id">{{ a.name }}</option>
                                        </select>
                                        <template v-else>{{ quick!.accounts[0].name }}</template>
                                    </small>
                                </div>
                                <b class="font-display">{{ entry.type === 'income' ? '+' : '−' }}{{ eur(entry.amount) }}</b>
                            </div>
                            <div class="cats">
                                <button
                                    v-for="id in choices"
                                    :key="id"
                                    type="button"
                                    :class="{ on: id === categoryId }"
                                    @click="((picked = id), field?.focus())"
                                >
                                    {{ catGlyph(id) }} {{ categoryById(id)?.name }}
                                </button>
                            </div>
                            <p v-if="failed" class="g-bad">{{ failed }}</p>
                            <button type="button" class="g-btn primary" :disabled="saving" @click="save">
                                <template v-if="categoryId">{{ entry.type === 'income' ? 'Zapísať príjem' : 'Zapísať výdavok' }}</template>
                                <template v-else>Vybrať kategóriu vo formulári</template>
                                <CornerDownLeft :size="15" :stroke-width="2.4" />
                            </button>
                        </section>

                        <button
                            v-for="(r, i) in results"
                            :key="r.key"
                            type="button"
                            class="item"
                            :class="{ on: active === i + offset }"
                            :data-active="active === i + offset"
                            @mousemove="active = i + offset"
                            @click="r.run"
                        >
                            <component :is="r.icon" :size="17" :stroke-width="2.1" />
                            <span>{{ r.label }}</span>
                            <small v-if="r.hint">{{ r.hint }}</small>
                        </button>
                    </div>

                    <p v-if="!text" class="tips">
                        Skús <button type="button" @click="((text = 'káva 3,20 včera'), field?.focus())">káva 3,20 včera</button> alebo
                        <button type="button" @click="((text = '+50 od babky'), field?.focus())">+50 od babky</button>. Mínus písať netreba.
                    </p>
                </div>
            </div>
        </Transition>
    </Teleport>

    <TransactionModal
        v-if="form && quick"
        :accounts="quick.accounts"
        :preset="form"
        :preset-account-id="form.account_id ?? quick.accountId"
        @close="form = null"
    />
</template>

<style scoped>
.scrim {
    position: fixed;
    inset: 0;
    z-index: 70;
    display: flex;
    justify-content: center;
    align-items: flex-start;
    padding: min(13vh, 120px) 14px 14px;
    background: var(--g-scrim);
    backdrop-filter: blur(3px);
}
.panel {
    width: min(580px, 100%);
    max-height: min(74vh, 620px);
    display: flex;
    flex-direction: column;
    overflow: hidden;
    border-radius: 20px;
    background: var(--g-card);
    color: var(--g-ink);
    border: 1px solid var(--g-line);
    box-shadow: 0 30px 80px rgba(10, 9, 18, 0.35);
    font-size: 14px;
    font-weight: 500;
}
.field {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 6px 10px 6px 18px;
    border-bottom: 1px solid var(--g-line);
    color: var(--g-ink-3);
}
.field input {
    flex: 1;
    min-width: 0;
    padding: 13px 0;
    border: 0;
    background: none;
    color: var(--g-ink);
    font-size: 18px;
    font-weight: 500;
    outline: none;
    box-shadow: none;
}
.field input::placeholder {
    color: var(--g-ink-4);
}
.esc {
    padding: 7px 10px;
    border-radius: 9px;
    font-size: 12.5px;
    color: var(--g-ink-3);
}
.esc:hover {
    background: var(--g-raise);
    color: var(--g-ink);
}
.list {
    overflow-y: auto;
    padding: 8px;
}
.item {
    display: flex;
    align-items: center;
    gap: 12px;
    width: 100%;
    padding: 10px 12px;
    border-radius: 12px;
    text-align: left;
    color: var(--g-ink-2);
}
.item.on {
    background: var(--g-raise);
    color: var(--g-ink);
}
.item span {
    flex: 1;
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.item small {
    font-size: 12px;
    color: var(--g-ink-3);
}
.entry {
    padding: 14px;
    margin-bottom: 4px;
    border-radius: 14px;
    border: 1.5px solid transparent;
    background: var(--g-raise);
}
.entry.on {
    border-color: var(--g-accent);
}
.what {
    display: flex;
    align-items: center;
    gap: 13px;
}
.what > div {
    flex: 1;
    min-width: 0;
}
.what strong {
    display: block;
    font-size: 15.5px;
    font-weight: 600;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.what small {
    font-size: 12.5px;
    color: var(--g-ink-3);
}
.what select {
    padding: 0 18px 0 0;
    border: 0;
    background-color: transparent;
    background-position: right -4px center;
    background-size: 16px;
    font-size: 12.5px;
    font-weight: 500;
    color: var(--g-ink-2);
    cursor: pointer;
}
.what select option {
    background: var(--g-card);
    color: var(--g-ink);
}
.what b {
    font-size: 25px;
    font-weight: 700;
    letter-spacing: -0.7px;
    white-space: nowrap;
}
.cats {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    margin: 13px 0;
}
.cats button {
    padding: 6px 11px;
    border-radius: 999px;
    background: var(--g-card);
    color: var(--g-ink-2);
    font-size: 12.5px;
}
.cats button:hover {
    color: var(--g-ink);
}
.cats button.on {
    background: var(--g-ink);
    color: var(--g-card);
    font-weight: 600;
}
.entry .g-bad {
    margin-bottom: 10px;
}
.entry .g-btn {
    width: 100%;
}
.tips {
    padding: 12px 18px;
    border-top: 1px solid var(--g-line);
    font-size: 12.5px;
    color: var(--g-ink-3);
}
.tips button {
    color: var(--g-ink-2);
    font-weight: 600;
    text-decoration: underline;
    text-decoration-color: var(--g-line-2);
    text-underline-offset: 3px;
}
.tips button:hover {
    color: var(--g-ink);
}
.cmd-enter-active,
.cmd-leave-active {
    transition: opacity 0.14s ease;
}
.cmd-enter-active .panel {
    transition: transform 0.2s cubic-bezier(0.2, 0.9, 0.3, 1);
}
.cmd-enter-from,
.cmd-leave-to {
    opacity: 0;
}
.cmd-enter-from .panel {
    transform: translateY(-8px) scale(0.985);
}
@media (prefers-reduced-motion: reduce) {
    .cmd-enter-active .panel {
        transition: none;
    }
}
</style>
