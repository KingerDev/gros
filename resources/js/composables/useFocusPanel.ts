import type { WrappedResolution } from '@/lib/wrapped';
import { usePage } from '@inertiajs/vue3';
import { useMediaQuery } from '@vueuse/core';
import { computed } from 'vue';

export interface FocusData {
    plan: {
        monthLabel: string;
        safeToSpend: number;
        disposable: number;
        spent: number;
        dailyLimit: number;
        daysLeft: number;
        onTrack: boolean;
        projectedLeftover: number;
    } | null;
    budgets: {
        id: number;
        category_id: number;
        category_ids: number[];
        name: string | null;
        period: string;
        limit: number;
        spent: number;
        projected: number;
    }[];
    resolutions: { year: number; items: WrappedResolution[] } | null;
    goals: { id: number; name: string; target_amount: number; saved_amount: number; color: string; deadline: string | null }[];
    alerts: number;
}

/** Pravý panel s rozpočtami a cieľmi — od tejto šírky je stále otvorený vedľa obsahu. */
export function useFocusPanel() {
    const page = usePage();
    const data = computed(() => (page.props.focus as FocusData | null | undefined) ?? null);
    const wide = useMediaQuery('(min-width: 1600px)');
    /** panel je vedľa obsahu → stránky nemusia tie isté karty ukazovať znova */
    const docked = computed(() => wide.value && !!data.value);
    return { data, wide, docked };
}
