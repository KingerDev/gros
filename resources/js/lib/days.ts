// Dátumy v zozname po dňoch. Počíta sa s miestnym dňom, nie s UTC.
import { isoDate } from '@/lib/quickEntry';

const fmtDay = new Intl.DateTimeFormat('sk-SK', { weekday: 'long', day: 'numeric', month: 'long' });
const fmtDayYear = new Intl.DateTimeFormat('sk-SK', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });

export const today = (): string => isoDate(new Date());

/** „2026-12-24…" alebo „2026-12" → miestna polnoc. */
export const parseDay = (iso: string): Date => new Date(Number(iso.slice(0, 4)), Number(iso.slice(5, 7)) - 1, Number(iso.slice(8, 10) || 1));

export function addDays(iso: string, n: number): string {
    const d = parseDay(iso);
    d.setDate(d.getDate() + n);
    return isoDate(d);
}

/** Počet dní medzi dvoma dátumami (cez zmenu času sa zaokrúhli správne). */
export const daysBetween = (from: string, to: string): number => Math.round((parseDay(to).getTime() - parseDay(from).getTime()) / 86_400_000);

/** „Dnes", „Včera", „Štvrtok 24. decembra", pri inom roku aj s rokom. */
export function dayName(iso: string): string {
    const now = today();
    if (iso.slice(0, 10) === now) return 'Dnes';
    if (iso.slice(0, 10) === addDays(now, -1)) return 'Včera';
    const s = (iso.slice(0, 4) === now.slice(0, 4) ? fmtDay : fmtDayYear).format(parseDay(iso));
    return s.charAt(0).toUpperCase() + s.slice(1);
}
