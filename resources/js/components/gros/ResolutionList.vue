<script setup lang="ts">
// Ročné ciele z Wrapped a ich plnenie — na stránke Wrapped aj na dashboarde.
import { useGros } from '@/composables/useGros';
import { RESOLUTION_STATUS, type WrappedResolution } from '@/lib/wrapped';

defineProps<{ items: WrappedResolution[]; compact?: boolean }>();

const { eur, eurS, num, masked } = useGros();

function fmt(r: WrappedResolution, v: number | null): string {
    if (v === null) return '–';
    if (r.unit === '€') return r.type === 'net_worth_min' ? eurS(v) : eur(v);
    if (r.unit === '%') return num(v) + ' %';
    return num(v) + ' ' + r.unit;
}

function barColor(r: WrappedResolution): string {
    return RESOLUTION_STATUS[r.status].color;
}
</script>

<template>
    <div style="display: flex; flex-direction: column" :style="{ gap: compact ? '12px' : '16px' }">
        <div v-for="r in items" :key="r.id">
            <div style="display: flex; justify-content: space-between; align-items: center; gap: 10px; font-size: 14px">
                <span style="font-weight: 600">{{ masked(r.label) }}</span>
                <span class="status" :style="{ '--status': RESOLUTION_STATUS[r.status].color, '--status-bg': RESOLUTION_STATUS[r.status].bg }">
                    {{ RESOLUTION_STATUS[r.status].label }}
                </span>
            </div>
            <div style="position: relative; height: 8px; border-radius: 8px; background: var(--g-track); overflow: hidden; margin-top: 6px">
                <div
                    style="height: 100%; border-radius: 8px"
                    :style="{ width: Math.min(100, Math.max(0, r.pct ?? 0)) + '%', background: barColor(r) }"
                />
                <!-- kde by mal byť priebežný cieľ k dnešku -->
                <div
                    v-if="r.expected !== r.target && r.target > 0"
                    style="position: absolute; top: -2px; bottom: -2px; width: 2px; background: var(--g-ink); opacity: 0.35"
                    :style="{ left: Math.min(100, (r.expected / r.target) * 100) + '%' }"
                />
            </div>
            <div style="display: flex; justify-content: space-between; gap: 8px; font-size: 12px; color: var(--g-ink-2); margin-top: 4px">
                <span>
                    {{ fmt(r, r.actual) }} z {{ fmt(r, r.target) }}
                    <template v-if="r.expected !== r.target">
                        · k dnešku {{ r.dir === 'max' ? 'najviac' : 'aspoň' }} {{ fmt(r, r.expected) }}</template
                    >
                </span>
            </div>
            <div v-if="!compact && r.reason" style="font-size: 12px; color: var(--g-ink-3); margin-top: 4px">{{ r.reason }}</div>
        </div>
    </div>
</template>

<style scoped>
.status {
    font-size: 11px;
    font-weight: 800;
    padding: 3px 8px;
    border-radius: 999px;
    white-space: nowrap;
    color: var(--status);
    background: var(--status-bg);
}
[data-tone='dark'] .status {
    color: color-mix(in oklab, var(--status) 45%, white);
    background: color-mix(in srgb, var(--status) 34%, transparent);
}
</style>
