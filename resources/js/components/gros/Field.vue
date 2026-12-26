<script setup lang="ts">
// Popisok, pole a chyba pod ním. Ostatné atribúty (type, autocomplete…) idú na <input>.
import { ref, useId } from 'vue';

defineOptions({ inheritAttrs: false });
defineProps<{ label: string; error?: string; hint?: string }>();
const model = defineModel<string>();

const id = useId();
const input = ref<HTMLInputElement | null>(null);
defineExpose({ focus: () => input.value?.focus() });
</script>

<template>
    <div>
        <div class="line">
            <label :for="id" class="gros-label">{{ label }}</label>
            <slot name="aside" />
        </div>
        <input
            :id="id"
            ref="input"
            v-model="model"
            v-bind="$attrs"
            class="gros-input"
            :aria-invalid="!!error"
            :aria-describedby="error || hint ? `${id}-note` : undefined"
        />
        <p v-if="error || hint" :id="`${id}-note`" class="g-note" :class="{ 'g-bad': error }">{{ error || hint }}</p>
    </div>
</template>

<style scoped>
.line {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 12px;
    font-size: 13px;
}
.g-note {
    margin-top: 6px;
}
input[aria-invalid='true'] {
    border-color: var(--g-bad-fill);
}
</style>
