<script setup lang="ts">
// Znak appky: malý strieborný groš s perličkovým okrajom (väčší brat je GrosCoin).
withDefaults(defineProps<{ size?: number }>(), { size: 38 });
const uid = `gm-${Math.random().toString(36).slice(2, 8)}`;
const beads = Array.from({ length: 24 }, (_, i) => {
    const a = (i / 24) * Math.PI * 2;
    return { x: 20 + Math.cos(a) * 15.6, y: 20 + Math.sin(a) * 15.6 };
});
</script>

<template>
    <svg :width="size" :height="size" viewBox="0 0 40 40" aria-hidden="true" style="flex-shrink: 0">
        <defs>
            <linearGradient :id="uid" x1="0" y1="0" x2="1" y2="1">
                <stop offset="0" stop-color="#f7f5ee" />
                <stop offset="0.5" stop-color="#c3c0b4" />
                <stop offset="1" stop-color="#8f8c81" />
            </linearGradient>
        </defs>
        <circle cx="20" cy="20" r="19" :fill="`url(#${uid})`" />
        <circle v-for="(b, i) in beads" :key="i" :cx="b.x" :cy="b.y" r="1" fill="#6f6c62" />
        <circle cx="20" cy="20" r="12.6" fill="none" stroke="#7f7c71" stroke-width="0.8" />
        <text x="20" y="26" text-anchor="middle" font-family="'Bricolage Grotesque', sans-serif" font-weight="800" font-size="17" fill="#33322c">
            G
        </text>
    </svg>
</template>
