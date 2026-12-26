<script setup lang="ts">
// Hlavná akcia stránky v hlavičke; na mobile len plus, nech ostane miesto na názov.
import { Plus } from 'lucide-vue-next';

defineProps<{ label: string }>();
const emit = defineEmits<{ click: [] }>();
</script>

<template>
    <button type="button" class="add" :aria-label="label" :title="label" @click="emit('click')">
        <Plus :size="17" :stroke-width="2.6" />
        <span>{{ label }}</span>
    </button>
</template>

<style scoped>
.add {
    display: flex;
    align-items: center;
    gap: 7px;
    height: 41px;
    padding: 0 17px 0 14px;
    border-radius: 13px;
    background: var(--g-primary);
    color: #fff;
    font-size: 14px;
    font-weight: 600;
    white-space: nowrap;
}
.add:hover {
    filter: brightness(1.08);
}
@media (max-width: 859.9px) {
    .add {
        width: 38px;
        height: 38px;
        padding: 0;
        justify-content: center;
        border-radius: 12px;
    }
    .add span {
        display: none;
    }
}
</style>
