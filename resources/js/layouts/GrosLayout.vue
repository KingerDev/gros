<script setup lang="ts">
import CommandBar from '@/components/gros/CommandBar.vue';
import FocusPanel from '@/components/gros/FocusPanel.vue';
import GrosMark from '@/components/gros/GrosMark.vue';
import { useCommand } from '@/composables/useCommand';
import { useFocusPanel } from '@/composables/useFocusPanel';
import { useGros } from '@/composables/useGros';
import { useTone } from '@/composables/useTone';
import { AREAS, areaOf, isOn } from '@/lib/nav';
import { Link, usePage } from '@inertiajs/vue3';
import { useEventListener, useMediaQuery } from '@vueuse/core';
import { CircleAlert, CircleCheck, LogOut, Moon, Plus, Search, Settings, Sun, Target, X } from 'lucide-vue-next';
import { computed, ref, watch, watchEffect } from 'vue';

defineProps<{ title: string; subtitle?: string }>();

const page = usePage();
const { primary, eurS, summary } = useGros();
const { tone, toggleTone } = useTone();
const { open: commandOpen } = useCommand();

const isDesktop = useMediaQuery('(min-width: 860px)');

// farba appky platí aj v oknách, ktoré sa vykresľujú mimo layoutu
watchEffect(() => document.documentElement.style.setProperty('--g-primary', primary.value));

useEventListener('keydown', (e: KeyboardEvent) => {
    if ((e.metaKey || e.ctrlKey) && !e.altKey && !e.shiftKey && e.key.toLowerCase() === 'k') {
        e.preventDefault();
        commandOpen.value = !commandOpen.value;
    }
});
const isMac = /mac|iphone|ipad/i.test(navigator.userAgent);

// Pravý panel: na širokej obrazovke stále vedľa obsahu, inak vysúvací
const { data: focus, docked } = useFocusPanel();
const focusOpen = ref(false);
watch(docked, (d) => d && (focusOpen.value = false));

const path = computed(() => new URL(page.props.ziggy?.location ?? window.location.href).pathname);
// po prechode na inú stránku sa vysúvací panel zavrie
watch(path, () => (focusOpen.value = false));

const area = computed(() => areaOf(path.value));
/** Záložky: na mobile vždy, na počítači len v nastaveniach (tie v menu rozpísané nie sú). */
const tabs = computed(() => (area.value && (!isDesktop.value || area.value.key === 'settings') ? area.value.items : []));

// Flash správa
const toast = ref<{ text: string; error: boolean } | null>(null);
let toastTimer: ReturnType<typeof setTimeout> | undefined;
watch(
    () => page.props.flash as { success?: string; error?: string } | undefined,
    (flash) => {
        const text = flash?.success || flash?.error;
        if (!text) return;
        toast.value = { text, error: !flash?.success };
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => (toast.value = null), toast.value.error ? 5000 : 2600);
    },
    { immediate: true, deep: true },
);
</script>

<template>
    <div class="shell">
        <aside v-if="isDesktop" class="side">
            <Link href="/dashboard" class="brand">
                <GrosMark :size="36" />
                <span class="font-display">Groš</span>
            </Link>

            <button type="button" class="command" @click="commandOpen = true">
                <Search :size="16" :stroke-width="2.2" />
                <span>Zapísať, hľadať…</span>
                <kbd>{{ isMac ? '⌘K' : 'Ctrl K' }}</kbd>
            </button>

            <nav aria-label="Hlavné menu">
                <template v-for="a in AREAS" :key="a.key">
                    <p v-if="a.key !== 'overview'">{{ a.label }}</p>
                    <Link
                        v-for="item in a.items"
                        :key="item.href"
                        :href="item.href"
                        :class="{ on: isOn(path, item.href) }"
                        :aria-current="isOn(path, item.href) ? 'page' : undefined"
                    >
                        <component :is="item.icon" :size="18" :stroke-width="2" />
                        {{ item.label }}
                    </Link>
                </template>
            </nav>

            <!-- na prehľade je to isté číslo hlavným číslom stránky -->
            <Link v-if="summary && !isOn(path, '/dashboard')" href="/dashboard" class="worth">
                <span>Čisté imanie</span>
                <strong class="font-display">{{ eurS(summary.netWorth) }}</strong>
            </Link>

            <div class="side-foot">
                <Link href="/settings/preferences" class="g-btn" :class="{ on: area?.key === 'settings' }">
                    <Settings :size="16" :stroke-width="2.2" /> Nastavenia
                </Link>
                <Link href="/logout" method="post" as="button" class="g-btn" title="Odhlásiť sa" aria-label="Odhlásiť sa">
                    <LogOut :size="16" :stroke-width="2.2" />
                </Link>
            </div>
        </aside>

        <main>
            <header :class="{ wide: docked }">
                <GrosMark v-if="!isDesktop" :size="32" />
                <div class="title">
                    <h1 class="font-display">{{ title }}</h1>
                    <p v-if="subtitle && isDesktop">{{ subtitle }}</p>
                </div>
                <div class="actions">
                    <button
                        v-if="focus && !docked"
                        type="button"
                        class="square"
                        title="Rozpočty a ciele"
                        :aria-label="focus.alerts ? `Rozpočty a ciele, upozornenia: ${focus.alerts}` : 'Rozpočty a ciele'"
                        @click="focusOpen = true"
                    >
                        <Target :size="18" :stroke-width="2.2" />
                        <span v-if="focus.alerts" class="count">{{ focus.alerts }}</span>
                    </button>
                    <button
                        v-if="isDesktop"
                        type="button"
                        class="square"
                        :title="tone === 'dark' ? 'Svetlý vzhľad' : 'Tmavý vzhľad'"
                        :aria-label="tone === 'dark' ? 'Prepnúť na svetlý vzhľad' : 'Prepnúť na tmavý vzhľad'"
                        @click="toggleTone"
                    >
                        <component :is="tone === 'dark' ? Sun : Moon" :size="18" :stroke-width="2.2" />
                    </button>
                    <Link v-if="!isDesktop" href="/settings/preferences" class="square" aria-label="Nastavenia">
                        <Settings :size="18" :stroke-width="2.2" />
                    </Link>
                    <slot name="action" />
                </div>
            </header>

            <div class="body" :class="{ wide: docked }">
                <div class="content">
                    <nav v-if="tabs.length" class="tabs" :aria-label="area?.label">
                        <Link v-for="t in tabs" :key="t.href" :href="t.href" :class="{ on: isOn(path, t.href) }">{{ t.label }}</Link>
                    </nav>
                    <slot />
                </div>
                <aside v-if="docked && focus" class="dock">
                    <FocusPanel :data="focus" :hide-plan="isOn(path, '/dashboard')" />
                </aside>
            </div>
        </main>

        <!-- Spodná lišta (mobil): štyri oblasti a zápis uprostred -->
        <nav v-if="!isDesktop" class="bottom" aria-label="Hlavné menu">
            <template v-for="(a, i) in AREAS" :key="a.key">
                <button v-if="i === 2" type="button" class="add" aria-label="Zapísať alebo hľadať" @click="commandOpen = true">
                    <Plus :size="24" :stroke-width="2.4" />
                </button>
                <Link :href="a.items[0].href" :class="{ on: area?.key === a.key }">
                    <component :is="a.icon" :size="21" :stroke-width="2" />
                    {{ a.label }}
                </Link>
            </template>
        </nav>

        <!-- Vysúvací panel (užšie okno) -->
        <Transition name="drawer">
            <div v-if="focusOpen && focus && !docked" class="drawer" @keydown.esc="focusOpen = false">
                <div class="scrim" @click="focusOpen = false"></div>
                <div class="drawer-panel">
                    <div class="drawer-head">
                        <h2 class="font-display">Rozpočty a ciele</h2>
                        <button type="button" class="square" aria-label="Zavrieť" @click="focusOpen = false">
                            <X :size="18" :stroke-width="2.2" />
                        </button>
                    </div>
                    <FocusPanel :data="focus" :hide-plan="isOn(path, '/dashboard')" />
                </div>
            </div>
        </Transition>

        <CommandBar />

        <Transition name="toast">
            <div v-if="toast" class="toast" :class="{ error: toast.error }" role="status">
                <component :is="toast.error ? CircleAlert : CircleCheck" :size="18" :stroke-width="2.2" />
                {{ toast.text }}
            </div>
        </Transition>
    </div>
</template>

<style scoped>
.shell {
    display: flex;
    min-height: 100vh;
    background: var(--g-bg);
    color: var(--g-ink);
}

/* bočný panel */
.side {
    width: 244px;
    flex-shrink: 0;
    position: sticky;
    top: 0;
    height: 100vh;
    display: flex;
    flex-direction: column;
    gap: 12px;
    padding: 20px 14px 14px;
    background: var(--g-side);
    border-right: 1px solid var(--g-line);
}
.brand {
    display: flex;
    align-items: center;
    gap: 11px;
    padding: 0 8px 4px;
    font-size: 22px;
    font-weight: 800;
    letter-spacing: -0.6px;
}
.command {
    display: flex;
    align-items: center;
    gap: 9px;
    padding: 9px 9px 9px 12px;
    border-radius: 12px;
    background: var(--g-raise);
    color: var(--g-ink-3);
    font-size: 13px;
    font-weight: 500;
    text-align: left;
}
.command:hover {
    color: var(--g-ink);
}
.command span {
    flex: 1;
}
kbd {
    padding: 2px 6px;
    border-radius: 6px;
    background: var(--g-track);
    font-family: inherit;
    font-size: 11.5px;
}
.side nav {
    flex: 1;
    min-height: 0;
    overflow-y: auto;
    scrollbar-width: none;
    margin: 0 -4px;
    padding: 0 4px;
}
.side nav p {
    padding: 10px 12px 4px;
    font-size: 12px;
    font-weight: 500;
    color: var(--g-ink-4);
}
.side nav a {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 6.5px 12px;
    border-radius: 11px;
    font-size: 14px;
    font-weight: 500;
    color: var(--g-ink-2);
}
.side nav a:hover {
    color: var(--g-ink);
}
.side nav a.on {
    background: var(--g-accent-bg);
    color: var(--g-ink);
    font-weight: 600;
}
.side nav a.on svg {
    color: var(--g-accent);
}
.worth {
    padding: 11px 13px;
    border-radius: 14px;
    border: 1px solid var(--g-line);
    font-size: 12px;
    font-weight: 500;
    color: var(--g-ink-3);
}
.worth strong {
    display: block;
    font-size: 20px;
    font-weight: 700;
    letter-spacing: -0.5px;
    line-height: 1.3;
    color: var(--g-ink);
}
.worth:hover {
    background: var(--g-raise);
}
.side-foot {
    display: flex;
    gap: 8px;
}
.side-foot > :first-child {
    flex: 1;
}
.side-foot .g-btn {
    padding: 9px 12px;
    background: var(--g-raise);
    color: var(--g-ink-2);
    font-size: 13px;
    box-shadow: none;
}
.side-foot .g-btn:hover,
.side-foot .g-btn.on {
    color: var(--g-ink);
}

/* hlavička a obsah */
main {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
}
header {
    display: flex;
    align-items: center;
    gap: 14px;
    width: 100%;
    max-width: 1160px;
    padding: 22px 30px 6px;
}
header.wide,
.body.wide {
    max-width: 1680px;
}
.title {
    flex: 1;
    min-width: 0;
}
h1 {
    font-size: 27px;
    font-weight: 800;
    letter-spacing: -0.7px;
    line-height: 1.15;
}
.title p {
    margin-top: 2px;
    font-size: 13px;
    font-weight: 500;
    color: var(--g-ink-3);
}
.actions {
    display: flex;
    align-items: center;
    gap: 8px;
}
.square {
    position: relative;
    width: 41px;
    height: 41px;
    flex-shrink: 0;
    display: grid;
    place-items: center;
    border-radius: 13px;
    background: var(--g-card);
    color: var(--g-ink-2);
    box-shadow: var(--g-shadow-sm);
}
.square:hover {
    color: var(--g-ink);
}
.count {
    position: absolute;
    top: -5px;
    right: -5px;
    min-width: 18px;
    height: 18px;
    padding: 0 5px;
    display: grid;
    place-items: center;
    border-radius: 999px;
    background: #d2433d;
    color: #fff;
    font-size: 11px;
    font-weight: 600;
}
.body {
    display: flex;
    align-items: flex-start;
    gap: 22px;
    width: 100%;
    max-width: 1160px;
    padding: 14px 30px 40px;
}
.content {
    flex: 1;
    min-width: 0;
}
.dock {
    width: 318px;
    flex-shrink: 0;
    position: sticky;
    top: 16px;
    max-height: calc(100vh - 32px);
    overflow-y: auto;
    padding-bottom: 4px;
    scrollbar-width: thin;
}
.tabs {
    display: flex;
    gap: 4px;
    margin-bottom: 16px;
    padding: 4px;
    border-radius: 14px;
    background: var(--g-track);
    width: fit-content;
    max-width: 100%;
    overflow-x: auto;
    scrollbar-width: none;
}
.tabs a {
    padding: 8px 14px;
    border-radius: 11px;
    font-size: 13px;
    font-weight: 500;
    color: var(--g-ink-2);
    white-space: nowrap;
}
.tabs a:hover {
    color: var(--g-ink);
}
.tabs a.on {
    background: var(--g-seg);
    color: var(--g-ink);
    font-weight: 600;
}

/* mobil */
.bottom {
    position: fixed;
    inset: auto 0 0;
    z-index: 40;
    display: grid;
    grid-template-columns: 1fr 1fr 64px 1fr 1fr;
    align-items: center;
    padding: 6px 6px calc(6px + env(safe-area-inset-bottom));
    background: color-mix(in srgb, var(--g-side) 92%, transparent);
    backdrop-filter: blur(16px);
    border-top: 1px solid var(--g-line);
}
.bottom a {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 3px;
    padding: 7px 0;
    font-size: 11px;
    font-weight: 500;
    color: var(--g-ink-3);
}
.bottom a.on {
    color: var(--g-accent);
    font-weight: 600;
}
.add {
    width: 48px;
    height: 48px;
    justify-self: center;
    display: grid;
    place-items: center;
    border-radius: 50%;
    background: var(--g-primary);
    color: #fff;
}
@media (max-width: 859.9px) {
    .shell {
        padding-bottom: 86px;
    }
    header {
        gap: 11px;
        padding: 16px 16px 4px;
    }
    h1 {
        font-size: clamp(17px, 5.6vw, 22px);
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }
    .body {
        padding: 12px 16px 24px;
    }
    .tabs {
        width: 100%;
    }
    .tabs a {
        flex: 1;
        padding: 8px 10px;
        text-align: center;
    }
    .square {
        width: 38px;
        height: 38px;
        border-radius: 12px;
    }
}

/* vysúvací panel a správa */
.drawer {
    position: fixed;
    inset: 0;
    z-index: 60;
    display: flex;
    justify-content: flex-end;
}
.scrim {
    position: absolute;
    inset: 0;
    background: var(--g-scrim);
}
.drawer-panel {
    position: relative;
    width: min(370px, 92vw);
    height: 100%;
    overflow-y: auto;
    padding: 18px 16px 30px;
    background: var(--g-bg);
}
.drawer-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 12px;
}
.drawer-head h2 {
    font-size: 19px;
    font-weight: 700;
    letter-spacing: -0.4px;
}
.toast {
    position: fixed;
    bottom: 24px;
    left: 50%;
    z-index: 80;
    display: flex;
    align-items: center;
    gap: 9px;
    max-width: calc(100vw - 32px);
    padding: 12px 18px;
    border-radius: 14px;
    background: var(--g-pop);
    color: #fff;
    font-size: 14px;
    font-weight: 500;
    transform: translateX(-50%);
    box-shadow: 0 12px 30px rgba(20, 18, 30, 0.3);
}
.toast svg {
    flex-shrink: 0;
    color: var(--g-pop-good);
}
.toast.error svg {
    color: var(--g-pop-bad);
}
@media (max-width: 859.9px) {
    .toast {
        bottom: 98px;
    }
}
.drawer-enter-active,
.drawer-leave-active {
    transition: opacity 0.2s ease;
}
.drawer-enter-active .drawer-panel,
.drawer-leave-active .drawer-panel {
    transition: transform 0.25s ease;
}
.drawer-enter-from,
.drawer-leave-to {
    opacity: 0;
}
.drawer-enter-from .drawer-panel,
.drawer-leave-to .drawer-panel {
    transform: translateX(100%);
}
.toast-enter-active,
.toast-leave-active {
    transition:
        opacity 0.25s ease,
        transform 0.25s ease;
}
.toast-enter-from,
.toast-leave-to {
    opacity: 0;
    transform: translate(-50%, 12px);
}
</style>
