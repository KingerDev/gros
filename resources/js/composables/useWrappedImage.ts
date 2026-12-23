import { useGros } from '@/composables/useGros';
import { renderSummaryImage, shareOrDownload, type WrappedData } from '@/lib/wrapped';
import { ref } from 'vue';

/** Export súhrnnej karty Wrapped do PNG (rešpektuje režim súkromia). */
export function useWrappedImage() {
    const { eur, num } = useGros();
    const busy = ref(false);

    async function download(d: WrappedData) {
        if (busy.value) return;
        busy.value = true;
        try {
            const lines = [
                { label: 'Zarobil som', value: eur(d.totals.income) },
                { label: 'Minul som', value: eur(d.totals.expense) },
                { label: 'Odložil som', value: num(d.totals.savingsRate) + ' %' },
                d.investments ? { label: 'Investoval som', value: eur(d.investments.bought) } : null,
                { label: 'Dni bez míňania', value: num(d.days.noSpend) },
                d.months.max ? { label: 'Najdrahší mesiac', value: d.months.max.name } : null,
                d.netWorth?.change != null ? { label: 'Imanie za rok', value: (d.netWorth.change >= 0 ? '+' : '−') + eur(d.netWorth.change) } : null,
            ].filter((l): l is { label: string; value: string } => l !== null);

            const blob = await renderSummaryImage({
                year: d.year,
                partial: d.partial,
                persona: d.persona,
                lines,
                top: d.categories.top.map((c) => ({ name: c.name, color: c.color, value: eur(c.amount) })),
            });
            await shareOrDownload(blob, 'gros-wrapped-' + d.year + '.png');
        } finally {
            busy.value = false;
        }
    }

    return { download, busy };
}
