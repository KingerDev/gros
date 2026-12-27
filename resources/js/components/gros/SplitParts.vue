<script setup lang="ts">
// Rozpis rozdelenej platby pod riadkom v zozname: kategória a suma každej časti.
import { useGros } from '@/composables/useGros';
import type { TxnPart } from '@/lib/split';

defineProps<{ parts: TxnPart[] }>();

const { eur, catName, catColor, categoryById } = useGros();
</script>

<template>
    <span class="parts">
        <span v-for="p in parts" :key="p.id" :title="p.split_note ?? undefined">
            <template v-if="categoryById(p.category_id)?.icon">{{ categoryById(p.category_id)?.icon }}&nbsp;</template>
            <i v-else :style="{ background: catColor(p.category_id) }"></i>
            {{ catName(p.category_id) }} <b>{{ eur(p.net_amount) }}</b>
        </span>
    </span>
</template>

<style scoped>
.parts {
    display: flex;
    flex-wrap: wrap;
    gap: 3px 14px;
    margin-top: 4px;
    font-size: 12px;
    color: var(--g-ink-2);
}
.parts > span {
    font-variant-numeric: tabular-nums;
}
i {
    display: inline-block;
    width: 7px;
    height: 7px;
    margin-right: 6px;
    border-radius: 50%;
    vertical-align: 1px;
}
b {
    font-weight: 600;
    white-space: nowrap;
}
</style>
