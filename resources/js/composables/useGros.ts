import {
    formatDate,
    formatRange,
    gradient,
    hexToRgba,
    inkOf,
    shift,
    soft,
    tintOf,
    type Category,
    type CategoryNode,
    type GrosEvent,
    type GrosRef,
    type GrosSettings,
    type GrosSummary,
} from '@/lib/gros';
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

/**
 * Centrálny prístup k nastaveniam Groš, formátovaniu peňazí a kategóriám
 * (stromová štruktúra, mapa id → kategória, nedávno použité).
 */
export function useGros() {
    const page = usePage();

    const settings = computed<GrosSettings>(
        () => (page.props.settings as GrosSettings) ?? { accent: '#6c5ce7', showDecimals: true, privacyMode: false },
    );
    const ref = computed<GrosRef>(() => page.props.catalog as GrosRef);
    const summary = computed<GrosSummary | null>(() => (page.props.summary as GrosSummary) ?? null);

    const categories = computed<Category[]>(() => (page.props.categories as Category[]) ?? []);
    const recentCategoryIds = computed<number[]>(() => (page.props.recentCategoryIds as number[]) ?? []);
    const events = computed<GrosEvent[]>(() => (page.props.events as GrosEvent[]) ?? []);

    function eventById(id: number | null | undefined): GrosEvent | undefined {
        return id == null ? undefined : events.value.find((e) => e.id === id);
    }

    /** Udalosť, do ktorej dátum padá (napr. ako návrh pri novej transakcii). */
    function eventOn(date: string): GrosEvent | undefined {
        const d = date.slice(0, 10);
        return events.value.find((e) => e.starts_on <= d && d <= e.ends_on);
    }

    const categoryMap = computed(() => {
        const m = new Map<number, Category>();
        for (const c of categories.value) m.set(c.id, c);
        return m;
    });

    /** Strom: skupiny (parent_id === null) s poľom children. */
    const categoryTree = computed<CategoryNode[]>(() => {
        const groups = categories.value.filter((c) => c.parent_id === null);
        return groups.map((g) => ({
            ...g,
            children: categories.value.filter((c) => c.parent_id === g.id),
        }));
    });

    /** Listy (priraditeľné na transakciu) daného typu, zoskupené pod svojou skupinou. */
    function leafGroups(type: 'income' | 'expense'): CategoryNode[] {
        return categoryTree.value.filter((g) => g.type === type).map((g) => ({ ...g, children: g.children.length ? g.children : [] }));
    }

    const primary = computed(() => settings.value.accent || '#6c5ce7');
    const grad = computed(() => gradient(primary.value));
    const primarySoft = computed(() => soft(primary.value));

    //   = nezalomiteľná medzera, aby sa suma a € nerozdelili na dva riadky
    function eur(n: number): string {
        if (settings.value.privacyMode) return '••••• €';
        const dec = settings.value.showDecimals === false ? 0 : 2;
        return new Intl.NumberFormat('sk-SK', { minimumFractionDigits: dec, maximumFractionDigits: dec }).format(Math.abs(n)) + ' €';
    }

    function eurS(n: number): string {
        if (settings.value.privacyMode) return '••••• €';
        return (n < 0 ? '− ' : '') + eur(n);
    }

    /** Odhad: tri platné číslice bez centov („285 000 €“), nech projekcia nepredstiera presnosť. */
    function eurAbout(n: number): string {
        const unit = Math.pow(10, Math.max(0, Math.floor(Math.log10(Math.max(1, Math.abs(n)))) - 2));
        return eur(Math.round(n / unit) * unit).replace(/,00(?=\s)/, '');
    }

    /** Text zo servera alebo od Clauda: v súkromnom režime sa sumy v ňom skryjú. */
    function masked(text: string): string {
        return settings.value.privacyMode ? text.replace(/\d[\d\s.,]*€/g, '••••• €') : text;
    }

    function num(n: number, d = 0): string {
        return new Intl.NumberFormat('sk-SK', { minimumFractionDigits: d, maximumFractionDigits: d }).format(n);
    }

    /** Počet kusov — až 8 desatinných miest, bez núteného zaokrúhľovania (napr. BTC). */
    function fmtUnits(n: number): string {
        return new Intl.NumberFormat('sk-SK', { maximumFractionDigits: 8 }).format(n);
    }

    function categoryById(id: number | null | undefined): Category | undefined {
        return id == null ? undefined : categoryMap.value.get(id);
    }
    function catName(id: number | null | undefined): string {
        return categoryById(id)?.name ?? 'Bez kategórie';
    }
    function catColor(id: number | null | undefined): string {
        return categoryById(id)?.color ?? '#94a3b8';
    }
    function catIcon(id: number | null | undefined): string | null {
        return categoryById(id)?.icon ?? null;
    }
    /** Ikona alebo prvé písmeno názvu (fallback pre avatar). */
    function catGlyph(id: number | null | undefined): string {
        const c = categoryById(id);
        return c?.icon || (c?.name?.[0] ?? '?');
    }

    /** Názov rozpočtu: vlastný, inak kategórie za sebou („Bar + Reštaurácie"). */
    function budgetName(b: { category_id: number; category_ids?: number[]; name?: string | null }): string {
        if (b.name) return b.name;
        const ids = b.category_ids?.length ? b.category_ids : [b.category_id];
        return ids.map((id) => catName(id)).join(' + ');
    }

    function kindLabel(kind: string): string {
        return ref.value?.kindLabels?.[kind] ?? kind;
    }

    return {
        settings,
        ref,
        summary,
        categories,
        recentCategoryIds,
        events,
        eventById,
        eventOn,
        categoryMap,
        categoryTree,
        leafGroups,
        categoryById,
        catName,
        catColor,
        catIcon,
        catGlyph,
        budgetName,
        primary,
        grad,
        primarySoft,
        eur,
        eurS,
        eurAbout,
        masked,
        num,
        fmtUnits,
        kindLabel,
        formatDate,
        formatRange,
        hexToRgba,
        inkOf,
        tintOf,
        gradient,
        shift,
        soft,
    };
}
