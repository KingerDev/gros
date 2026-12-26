<script setup lang="ts">
// Stránky pred prihlásením: minca, nadpis a jeden formulár.
import GrosMark from '@/components/gros/GrosMark.vue';
import '@/composables/useTone';
import { Head, Link } from '@inertiajs/vue3';

defineProps<{ title: string; description?: string; status?: string }>();
</script>

<template>
    <Head :title="title" />
    <main class="gate">
        <div class="gros-rise">
            <Link href="/" aria-label="Groš, úvod"><GrosMark :size="60" /></Link>
            <h1 class="font-display">{{ title }}</h1>
            <p v-if="description" class="g-lead">{{ description }}</p>
            <p v-if="status" class="status" role="status">{{ status }}</p>
            <div class="g-card"><slot /></div>
            <p v-if="$slots.footer" class="foot g-note"><slot name="footer" /></p>
        </div>
    </main>
</template>

<style scoped>
.gate {
    display: grid;
    min-height: 100dvh;
    place-items: center;
    padding: 32px 16px;
    background: var(--g-bg);
    color: var(--g-ink);
}
.gate > div {
    display: grid;
    width: min(400px, 100%);
    justify-items: center;
    text-align: center;
}
h1 {
    margin-top: 18px;
    font-size: 28px;
    font-weight: 700;
    letter-spacing: -0.8px;
    text-wrap: balance;
}
.g-lead {
    margin-top: 5px;
    text-wrap: balance;
}
.status {
    margin-top: 14px;
    padding: 9px 14px;
    border-radius: 12px;
    background: var(--g-good-bg);
    font-size: 13.5px;
    color: var(--g-good);
}
.g-card {
    width: 100%;
    margin-top: 24px;
    text-align: left;
}
.g-card :deep(form) {
    display: grid;
    gap: 16px;
}
.g-card :deep(.g-btn) {
    height: 48px;
    width: 100%;
}
.foot {
    margin-top: 18px;
}
</style>
