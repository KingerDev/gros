// Transakcia v zozname (Transakcie, detail účtu) a čo sa o nej dá povedať bez servera.
import type { ReturnableItem } from '@/lib/returnSuggestion';
import type { TxnPart } from '@/lib/split';

interface AccountRef {
    id: number;
    name: string;
    color: string;
}
interface RefundRow {
    id: number;
    amount: number | string;
    date: string;
    note: string | null;
    account_id: number;
    receipt?: { id: number; is_image: boolean } | null;
}

export interface Txn {
    id: number;
    type: string;
    category_id: number | null;
    event_id: number | null;
    amount: number | string;
    account_id: number;
    to_account_id: number | null;
    date: string;
    note: string | null;
    excluded_from_analytics: boolean;
    exclusion_reason: string | null;
    source: string | null;
    refund_for_id: number | null;
    /** Nákup, ku ktorému toto vrátenie patrí (len pri vráteniach). */
    refund_for?: {
        id: number;
        note: string | null;
        split_note: string | null;
        category_id: number | null;
        date: string;
        amount: number | string;
    } | null;
    /** Rozdelená platba: riadok je celá objednávka, tu sú jej časti. */
    parts?: TxnPart[];
    refunded_amount: number | string;
    net_amount: number;
    refunds?: RefundRow[];
    // bloček s položkami nákupu (detail typov je v ReceiptModal)
    // (pri vrátení je to dobropis: status 'attached', bez položiek)
    receipt?: {
        id: number;
        status: 'ok' | 'mismatch' | 'failed' | 'attached';
        is_image: boolean;
        items: (ReturnableItem & { raw_name: string })[];
    } | null;
    account: AccountRef | null;
    to_account: AccountRef | null;
}

/** Suma po odrátaní vrátení — to, čo transakcia reálne stála. */
export const net = (t: Txn) => Number(t.net_amount ?? Number(t.amount) - Number(t.refunded_amount ?? 0));

/** Časti rozdelenej platby, inak transakcia sama — každá má svoju kategóriu a sumu. */
export const pieces = (t: Txn) => t.parts ?? [t];

export const transferPath = (t: Txn) => `${t.account?.name ?? '—'} → ${t.to_account?.name ?? '—'}`;

/** Do udalosti sa dá dať len výdavok (vrátenie ide so svojím nákupom). */
export const selectable = (t: Txn) => t.type === 'expense' && !t.refund_for_id;

/** Rozdeliť na kategórie sa dá len výdavok, ktorý nezapísala appka sama. */
export const splittable = (t: Txn) => selectable(t) && !t.source;

/** O koľko transakcia zmenila zostatok daného účtu. */
export function effectOn(t: Txn, accountId: number): number {
    const amount = Number(t.amount);
    if (t.type === 'transfer') return t.account_id === accountId ? -amount : amount;
    return t.type === 'income' ? amount : -amount;
}
