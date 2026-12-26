<script setup lang="ts">
// Minca, ktorá sa nakláňa za kurzorom a kliknutím sa otočí (lib/coin.ts).
import { CoinRenderer, type CoinFaces } from '@/lib/coin';
import { useElementSize, useMediaQuery } from '@vueuse/core';
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';

const props = defineProps<{ faces: CoinFaces; accent: string; label: string }>();
const flipped = defineModel<boolean>('flipped', { default: false });

const REST = { x: 0.14, y: -0.26 };

const button = ref<HTMLButtonElement | null>(null);
const canvas = ref<HTMLCanvasElement | null>(null);
const failed = ref(false);
const { width } = useElementSize(button);
const still = useMediaQuery('(prefers-reduced-motion: reduce)');

let coin: CoinRenderer | null = null;
let stage: HTMLElement | null = null;
let frame = 0;
let last = 0;
let stiffness = 26; // prvé roztočenie je pomalšie, potom minca reaguje svižne
let aim = { ...REST };
const pose = { x: REST.x, y: REST.y - Math.PI * 4, vx: 0, vy: 0 };

const goalY = () => aim.y + (flipped.value ? Math.PI : 0);

function tick(now: number) {
    const dt = Math.min(0.034, (now - last) / 1000) / 2;
    last = now;
    // pružina, mierne podtlmená — minca sa na konci pohybu trochu zakolíše
    const damping = 2 * Math.sqrt(stiffness) * 0.72;
    for (let i = 0; i < 2; i++) {
        pose.vx += ((aim.x - pose.x) * stiffness - pose.vx * damping) * dt;
        pose.vy += ((goalY() - pose.y) * stiffness - pose.vy * damping) * dt;
        pose.x += pose.vx * dt;
        pose.y += pose.vy * dt;
    }
    coin?.render(pose.x, pose.y);
    const moving = Math.abs(aim.x - pose.x) + Math.abs(goalY() - pose.y) + Math.abs(pose.vx) + Math.abs(pose.vy) > 0.002;
    frame = moving ? requestAnimationFrame(tick) : 0;
}

function wake() {
    if (!coin) return;
    if (still.value) {
        Object.assign(pose, { x: aim.x, y: goalY(), vx: 0, vy: 0 });
        coin.render(pose.x, pose.y);
        return;
    }
    if (!frame) {
        last = performance.now();
        frame = requestAnimationFrame(tick);
    }
}

function onPointer(e: PointerEvent) {
    if (e.pointerType === 'touch' || still.value || !stage || !button.value) return;
    const box = button.value.getBoundingClientRect();
    const dx = (e.clientX - (box.left + box.width / 2)) / box.width;
    const dy = (e.clientY - (box.top + box.height / 2)) / box.height;
    const clamp = (n: number) => Math.max(-1, Math.min(1, n));
    aim = { x: clamp(dy) * 0.5, y: clamp(dx) * 0.62 };
    stiffness = 95;
    wake();
}
function onLeave() {
    aim = { ...REST };
    stiffness = 40;
    wake();
}
function flip() {
    flipped.value = !flipped.value;
}
watch(flipped, () => {
    stiffness = 48;
    wake();
});

async function strike() {
    if (!coin) return;
    await coin.strike(props.faces);
    wake();
}
function lost(e: Event) {
    e.preventDefault();
    failed.value = true;
}

onMounted(async () => {
    if (!canvas.value) return;
    coin = CoinRenderer.create(canvas.value);
    if (!coin) {
        failed.value = true;
        return;
    }
    coin.setAccent(props.accent);
    coin.resize(width.value || button.value?.clientWidth || 260);
    stage = button.value?.closest<HTMLElement>('[data-coin-stage]') ?? button.value;
    stage?.addEventListener('pointermove', onPointer);
    stage?.addEventListener('pointerleave', onLeave);
    await strike();
});
onBeforeUnmount(() => {
    cancelAnimationFrame(frame);
    stage?.removeEventListener('pointermove', onPointer);
    stage?.removeEventListener('pointerleave', onLeave);
    coin?.dispose();
    coin = null;
});

watch(width, (w) => {
    if (!coin || !w) return;
    coin.resize(w);
    coin.render(pose.x, pose.y);
});
// razí sa nanovo, len keď sa naozaj zmenilo, čo je na minci
watch(() => JSON.stringify(props.faces), strike);
watch(
    () => props.accent,
    (hex) => {
        coin?.setAccent(hex);
        coin?.render(pose.x, pose.y);
    },
);
</script>

<template>
    <button ref="button" type="button" class="coin" :aria-label="label" title="Otočiť mincu" @click="flip">
        <canvas v-show="!failed" ref="canvas" aria-hidden="true" @webglcontextlost="lost"></canvas>
        <span v-if="failed" class="flat">
            <small>{{ flipped ? faces.back.top : faces.front.top }}</small>
            <strong class="font-display">{{ flipped ? faces.back.value : faces.front.value }}</strong>
            <small>{{ flipped ? faces.back.unit : faces.front.unit }}</small>
        </span>
    </button>
</template>

<style scoped>
.coin {
    position: relative;
    display: block;
    width: 100%;
    aspect-ratio: 1;
    border-radius: 50%;
    cursor: pointer;
    -webkit-tap-highlight-color: transparent;
}
.coin::before {
    content: '';
    position: absolute;
    inset: auto 14% -1% 14%;
    height: 16%;
    background: radial-gradient(closest-side, rgba(0, 0, 0, 0.42), transparent);
    filter: blur(5px);
}
.coin:focus-visible {
    outline: 2px solid var(--g-accent, #6c5ce7);
    outline-offset: 3px;
}
canvas {
    position: relative;
    width: 100%;
    height: 100%;
    display: block;
}
.flat {
    position: absolute;
    inset: 5%;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 4px;
    border-radius: 50%;
    background: var(--g-silver, #d6d4cb);
    color: #20212e;
    text-align: center;
}
.flat strong {
    font-size: 40px;
    line-height: 1;
}
.flat small {
    font-size: 10.5px;
    font-weight: 700;
}
</style>
