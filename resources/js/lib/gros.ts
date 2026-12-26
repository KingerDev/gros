// Groš — zdieľané typy a čisté pomocné funkcie (farby, formátovanie).

export interface GrosSettings {
    accent: string;
    showDecimals: boolean;
    privacyMode: boolean;
}

export interface GrosSummary {
    cash: number;
    portfolio: number;
    netWorth: number;
    accountCount: number;
}

export interface GrosRef {
    kindLabels: Record<string, string>;
    palette: string[];
    accentOptions: string[];
}

export interface Category {
    id: number;
    parent_id: number | null;
    name: string;
    type: 'income' | 'expense';
    color: string;
    icon: string | null;
    /** Sporenie — presun do portfólia, nie výdavok. */
    is_savings?: boolean;
    /** K transakciám tejto kategórie doklad nebýva. */
    no_receipt?: boolean;
}

/** Udalosť (dovolenka, svadba…) — skupina výdavkov naprieč kategóriami. */
export interface GrosEvent {
    id: number;
    name: string;
    starts_on: string;
    ends_on: string;
    color: string;
    icon: string | null;
}

export interface CategoryNode extends Category {
    children: Category[];
}

/** Posun farby pre gradient (identické s pôvodným dizajnom). */
export function shift(hex: string): string {
    const h = hex.replace('#', '');
    let r = parseInt(h.substr(0, 2), 16);
    let g = parseInt(h.substr(2, 2), 16);
    let b = parseInt(h.substr(4, 2), 16);
    r = Math.min(255, Math.round(r * 0.7 + 40));
    g = Math.min(255, Math.round(g * 0.6 + 30));
    b = Math.min(255, Math.round(b * 0.95 + 20));
    return '#' + [r, g, b].map((x) => x.toString(16).padStart(2, '0')).join('');
}

export function hexToRgba(hex: string, a: number): string {
    const h = hex.replace('#', '');
    const r = parseInt(h.substr(0, 2), 16);
    const g = parseInt(h.substr(2, 2), 16);
    const b = parseInt(h.substr(4, 2), 16);
    return `rgba(${r},${g},${b},${a})`;
}

/** Farba kategórie, účtu… ako text — v tmavom vzhľade zosvetlená, nech sa dá čítať. */
export function inkOf(color: string): string {
    return `color-mix(in oklab, ${color} var(--g-mix), var(--g-ink))`;
}

/** Jemný podklad v tej istej farbe (ikona, štítok). */
export function tintOf(color: string): string {
    return `color-mix(in srgb, ${color} var(--g-tint), transparent)`;
}

/** 135° gradient z farby → jej posun. */
export function gradient(hex: string): string {
    return `linear-gradient(135deg,${hex},${shift(hex)})`;
}

/** Mäkký tieň farby. */
export function soft(hex: string): string {
    return hexToRgba(hex, 0.34);
}

/** „10. – 17. 9. 2026" — rozsah dátumov udalosti, bez opakovania mesiaca a roka. */
export function formatRange(from: string, to: string): string {
    const [fy, fm, fd] = from.slice(0, 10).split('-').map(Number);
    const [ty, tm, td] = to.slice(0, 10).split('-').map(Number);
    if (from.slice(0, 10) === to.slice(0, 10)) return `${fd}. ${fm}. ${fy}`;
    if (fy === ty && fm === tm) return `${fd}. – ${td}. ${tm}. ${ty}`;
    if (fy === ty) return `${fd}. ${fm}. – ${td}. ${tm}. ${ty}`;
    return `${fd}. ${fm}. ${fy} – ${td}. ${tm}. ${ty}`;
}

/** DD.MM.YYYY z ISO reťazca alebo Date. */
export function formatDate(iso: string): string {
    const d = String(iso).slice(0, 10).split('-');
    return d.length === 3 ? `${d[2]}.${d[1]}.${d[0]}` : iso;
}

// Dĺžka časového grafu (server: App\Support\ChartRange) — mesiace, 0 = celé, -1 = týždeň.
export const CHART_RANGES = [
    { months: -1, label: '1T' },
    { months: 1, label: '1M' },
    { months: 6, label: '6M' },
    { months: 12, label: '1R' },
    { months: 24, label: '2R' },
    { months: 60, label: '5R' },
    { months: 0, label: 'Celé' },
];

const CHANGE_LABELS: Record<number, string> = { [-1]: 'za týždeň', 1: 'za mesiac', 6: 'za 6 mes.', 12: 'za rok', 24: 'za 2 roky', 60: 'za 5 rokov' };

/** „za týždeň", „za rok"…; pre celé obdobie null (popis závisí od grafu). */
export function rangeChangeLabel(months: number): string | null {
    return CHANGE_LABELS[months] ?? null;
}
