// Rozdelená platba: jedna objednávka s viacerými kategóriami. Ráta sa v centoch,
// aby časti dali presne celú sumu.

/** Časť rozdelenej platby, ako ju posiela server v zložených riadkoch zoznamu. */
export interface TxnPart {
    id: number;
    category_id: number | null;
    amount: number;
    refunded_amount: number;
    net_amount: number;
    /** Čo v časti bolo („slúchadlá"); obchod je v poznámke celej platby. */
    split_note: string | null;
}

/** Riadok v editore. */
export interface SplitRow {
    key: number;
    id: number | null;
    category_id: number | null;
    amount: string;
    note: string;
    item_ids: number[];
}

/** Časť tak, ako sa ukladá. */
export type SplitPayload = {
    id: number | null;
    category_id: number | null;
    amount: number;
    split_note: string | null;
    item_ids: number[];
};

/** Položka dokladu s navrhnutou kategóriou výdavku. */
export interface SplitItem {
    id: number;
    name: string;
    quantity: number;
    total: number;
    category_id: number | null;
    /** Doprava, zľava, záloha: pripočíta sa k najväčšej časti. */
    spread: boolean;
}

export const toCents = (v: string | number) =>
    Math.round((typeof v === 'number' ? v : parseFloat(v.replace(/\s/g, '').replace(',', '.')) || 0) * 100);
export const fromCents = (c: number) => (c / 100).toFixed(2).replace('.', ',');

/** Text položky do náhľadu: „časť, časti, častí". */
export const partsLabel = (n: number) => `${n} ${n === 1 ? 'časť' : n < 5 ? 'časti' : 'častí'}`;

/**
 * Časti podľa položiek dokladu, od najväčšej. Čo nemá vlastnú kategóriu
 * (doprava, zľavy) a rozdiel medzi dokladom a platbou, ide do najväčšej.
 */
export function partsFromItems(items: SplitItem[], total: number, existing: TxnPart[]) {
    const groups = new Map<number | null, { cents: number; ids: number[] }>();
    let spread = 0;
    for (const i of items) {
        if (i.spread) {
            spread += toCents(i.total);
            continue;
        }
        const g = groups.get(i.category_id) ?? { cents: 0, ids: [] };
        g.cents += toCents(i.total);
        g.ids.push(i.id);
        groups.set(i.category_id, g);
    }

    const sorted = [...groups].map(([category_id, g]) => ({ category_id, ...g })).sort((a, b) => b.cents - a.cents);
    const items_total = sorted.reduce((s, g) => s + g.cents, 0);
    // bez zadanej sumy platí doklad
    const rest = (total || items_total + spread) - items_total;
    if (sorted.length) sorted[0].cents += rest;

    const parts: SplitPayload[] = sorted
        .filter((g) => g.cents !== 0)
        .map((g) => ({
            id: existing.find((p) => p.category_id === g.category_id)?.id ?? null,
            category_id: g.category_id,
            amount: g.cents / 100,
            split_note: null,
            item_ids: g.ids,
        }));

    return { parts, spread, difference: rest - spread };
}
