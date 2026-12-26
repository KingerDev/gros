<script setup lang="ts">
// Mazanie na dva kliky: prvý sa opýta, druhý zmaže. Bez okna, no ani nie omylom.
import { Trash2 } from 'lucide-vue-next';
import { onBeforeUnmount, ref } from 'vue';

withDefaults(defineProps<{ label?: string; question?: string; big?: boolean }>(), { label: 'Zmazať', question: 'Zmazať?', big: false });
const emit = defineEmits<{ confirm: [] }>();

const armed = ref(false);
let timer: ReturnType<typeof setTimeout> | undefined;

function click() {
    clearTimeout(timer);
    if (armed.value) {
        armed.value = false;
        emit('confirm');
        return;
    }
    armed.value = true;
    timer = setTimeout(() => (armed.value = false), 3500);
}
onBeforeUnmount(() => clearTimeout(timer));
</script>

<template>
    <button
        type="button"
        class="g-icon-btn"
        :class="{ armed, big }"
        :title="label"
        :aria-label="armed ? question : label"
        @click.stop="click"
        @blur="armed = false"
    >
        <template v-if="armed">{{ question }}</template>
        <Trash2 v-else :size="16" :stroke-width="2.1" />
    </button>
</template>

<style scoped>
.armed {
    width: auto;
    padding: 0 11px;
    background: var(--g-bad-bg);
    color: var(--g-bad);
    font-size: 12.5px;
    font-weight: 600;
}
.big {
    width: auto;
    min-width: 52px;
    height: auto;
    min-height: 50px;
    border-radius: 14px;
    background: var(--g-bad-bg);
    color: var(--g-bad);
}
.big:hover {
    background: var(--g-bad-bg);
    color: var(--g-bad);
}
.big.armed {
    padding: 0 16px;
    background: var(--g-bad-fill);
    color: var(--g-card);
    font-size: 14px;
}
</style>
