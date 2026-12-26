<script setup lang="ts">
import { useEventListener, useMediaQuery } from '@vueuse/core';

defineProps<{ title: string; wide?: boolean }>();
const emit = defineEmits<{ close: [] }>();

const isDesktop = useMediaQuery('(min-width: 860px)');

useEventListener('keydown', (e: KeyboardEvent) => {
    if (e.key === 'Escape') emit('close');
});
</script>

<template>
    <Teleport to="body">
        <div
            class="gros-fadein"
            style="
                position: fixed;
                inset: 0;
                background: var(--g-scrim);
                backdrop-filter: blur(3px);
                display: flex;
                align-items: flex-end;
                justify-content: center;
                z-index: 60;
            "
            @click.self="emit('close')"
        >
            <div
                class="gros-pop"
                role="dialog"
                aria-modal="true"
                :aria-label="title"
                style="
                    background: var(--g-card);
                    color: var(--g-ink);
                    padding: 26px;
                    border: 1px solid var(--g-line);
                    width: 100%;
                    box-shadow: 0 30px 80px rgba(20, 18, 30, 0.3);
                    max-height: 92vh;
                    overflow-y: auto;
                "
                :style="{
                    borderRadius: isDesktop ? '26px' : '26px 26px 0 0',
                    maxWidth: isDesktop ? (wide ? '640px' : '480px') : '640px',
                    marginTop: isDesktop ? 'auto' : '0',
                    marginBottom: isDesktop ? 'auto' : '0',
                }"
            >
                <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 20px">
                    <div class="font-display" style="font-weight: 700; font-size: 22px; letter-spacing: -0.5px; color: var(--g-ink)">{{ title }}</div>
                    <button
                        type="button"
                        aria-label="Zavrieť"
                        style="
                            width: 34px;
                            height: 34px;
                            border-radius: 11px;
                            background: var(--g-track);
                            display: flex;
                            align-items: center;
                            justify-content: center;
                            color: var(--g-ink-2);
                        "
                        @click="emit('close')"
                    >
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round">
                            <path d="M6 6l12 12M18 6L6 18" />
                        </svg>
                    </button>
                </div>
                <slot />
            </div>
        </div>
    </Teleport>
</template>
