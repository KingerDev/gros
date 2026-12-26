<script setup lang="ts">
// Rezerva ako stĺpiky mincí: jeden stĺpik = jeden mesiac nevyhnutných výdavkov.
// Klik na stĺpik nastaví cieľ na toľko mesiacov.
import { computed } from 'vue';

const props = defineProps<{ covered: number; target: number }>();
const emit = defineEmits<{ pick: [months: number] }>();

const COINS = 10;
const count = computed(() => Math.min(12, Math.max(6, Math.ceil(props.target), Math.ceil(props.covered))));
const stacks = computed(() =>
    Array.from({ length: count.value }, (_, i) => ({
        month: i + 1,
        // rozrobený mesiac ukáže aspoň jednu mincu, hotový až všetky
        filled: Math.max(0, Math.min(COINS, props.covered >= i + 1 ? COINS : Math.floor((props.covered - i) * COINS))),
        inTarget: i < props.target,
    })),
);
const word = (n: number) => (n === 1 ? 'mesiac' : n < 5 ? 'mesiace' : 'mesiacov');
</script>

<template>
    <div class="stacks">
        <button
            v-for="s in stacks"
            :key="s.month"
            type="button"
            :class="{ beyond: !s.inTarget, goal: s.month === Math.ceil(target) }"
            :aria-pressed="s.month === target"
            :title="`Cieľ: ${s.month} ${word(s.month)}`"
            @click="emit('pick', s.month)"
        >
            <span class="pile">
                <i v-for="n in COINS" :key="n" :class="{ full: n <= s.filled }" :style="{ '--d': (s.month - 1) * 45 + n * 18 + 'ms' }"></i>
            </span>
            <span class="label">{{ s.month === Math.ceil(target) ? 'cieľ' : s.month }}</span>
        </button>
    </div>
</template>

<style scoped>
.stacks {
    display: flex;
    align-items: flex-end;
    gap: clamp(4px, 1.6cqw, 14px);
}
button {
    flex: 1;
    max-width: 74px;
    min-width: 0;
    border-radius: 12px;
}
.pile {
    display: flex;
    flex-direction: column-reverse;
    padding-top: 10px;
}
/* minca z boku: hrana s vrúbkami, každá trochu posunutá, nech stĺpik nie je z pravítka */
i {
    height: 10px;
    margin-top: 1.5px;
    border-radius: 3.5px;
    background: var(--g-track);
}
i:nth-child(3n) {
    margin-inline: 1.5px -1.5px;
}
i:nth-child(4n + 1) {
    margin-inline: -1.5px 1.5px;
}
i.full {
    background:
        repeating-linear-gradient(90deg, transparent 0 2px, rgba(20, 18, 12, 0.16) 2px 3px),
        linear-gradient(90deg, #7f7c72, #dedbd0 22%, #f6f4ec 40%, #c4c0b3 66%, #75726a);
    box-shadow:
        inset 0 1px 0 rgba(255, 255, 255, 0.6),
        inset 0 -1px 0 rgba(0, 0, 0, 0.3);
    animation: drop 0.4s cubic-bezier(0.3, 0.8, 0.3, 1) var(--d) both;
}
.beyond i:not(.full) {
    opacity: 0.35;
}
.label {
    display: block;
    margin-top: 9px;
    text-align: center;
    font-size: 12px;
    color: var(--g-ink-3);
}
.goal .label {
    color: var(--g-ink);
    font-weight: 600;
}
button:hover .label {
    color: var(--g-ink);
}
@keyframes drop {
    from {
        opacity: 0;
        transform: translateY(-26px);
    }
}
@media (prefers-reduced-motion: reduce) {
    i.full {
        animation: none;
    }
}
</style>
