// Návrh, ktoré položky dokladu sa vrátili, podľa vrátenej sumy.
//
// Vrátenie peňazí na transakcii je len suma; čo konkrétne sa vrátilo, značí
// človek na doklade. Keď sa suma dá poskladať z cien položiek jediným spôsobom,
// vieme mu to ponúknuť na jedno kliknutie.

export interface ReturnableItem {
    id: number;
    name: string;
    kind: string;
    quantity: number | string;
    returned_quantity: number | string;
    total: number | string;
}

export interface ReturnPick {
    id: number;
    name: string;
    /** Koľko kusov sa navrhuje vrátiť navyše. */
    units: number;
    /** Nová hodnota returned_quantity na odoslanie. */
    returned_quantity: number;
}

export interface ReturnSuggestion {
    picks: ReturnPick[];
    /** Rovnako dobre sedí aj iná kombinácia — nedá sa určiť, ktorá je správna. */
    ambiguous: boolean;
}

interface Slot {
    item: ReturnableItem;
    /** Cena jedného kusu (pri váženom tovare celého zvyšku). */
    value: number;
    /** Koľko kusov sa ešte dá vrátiť. */
    available: number;
    /** Kusy sa dajú vracať po jednom; inak len všetko naraz. */
    countable: boolean;
}

const TOLERANCE = 0.011;
const MAX_STEPS = 200_000;

export function suggestReturn(items: ReturnableItem[], target: number): ReturnSuggestion | null {
    if (target < TOLERANCE) return null;

    const slots: Slot[] = [];
    for (const item of items) {
        const quantity = Number(item.quantity);
        const returned = Number(item.returned_quantity ?? 0);
        const total = Number(item.total);
        if (item.kind !== 'item' || quantity <= 0 || total <= 0 || returned >= quantity) continue;

        const countable = Number.isInteger(quantity) && Number.isInteger(returned);
        slots.push(
            countable
                ? { item, value: total / quantity, available: quantity - returned, countable }
                : { item, value: (total * (quantity - returned)) / quantity, available: 1, countable },
        );
    }

    // Hľadá sa kombinácia s najmenším počtom kusov; pri zhode si pamätáme, že ich je viac.
    let best: number[] | null = null;
    let bestUnits = Infinity;
    let ties = 0;
    let steps = 0;
    const counts = new Array<number>(slots.length).fill(0);

    const search = (index: number, remaining: number, units: number) => {
        if (++steps > MAX_STEPS || units > bestUnits) return;

        if (Math.abs(remaining) < TOLERANCE) {
            if (units < bestUnits) {
                best = counts.slice();
                bestUnits = units;
                ties = 1;
            } else {
                ties++;
            }
            return;
        }
        if (remaining < 0 || index >= slots.length) return;

        const slot = slots[index];
        for (let n = slot.available; n >= 0; n--) {
            counts[index] = n;
            search(index + 1, remaining - n * slot.value, units + n);
        }
        counts[index] = 0;
    };
    search(0, target, 0);

    if (!best) return null;

    const picks: ReturnPick[] = [];
    (best as number[]).forEach((n, i) => {
        if (n === 0) return;
        const slot = slots[i];
        picks.push({
            id: slot.item.id,
            name: slot.item.name,
            units: n,
            returned_quantity: slot.countable ? Number(slot.item.returned_quantity ?? 0) + n : Number(slot.item.quantity),
        });
    });

    return { picks, ambiguous: ties > 1 };
}
