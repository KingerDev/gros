// „obed 12,50 včera" → transakcia. Rozumie len tomu, čo je v texte naozaj napísané;
// kategóriu navrhuje server podľa toho, kam si rovnakú poznámku dával doteraz.

export interface QuickEntry {
    type: 'income' | 'expense';
    amount: number;
    note: string;
    /** YYYY-MM-DD */
    date: string;
}

const strip = (s: string) =>
    s
        .normalize('NFD')
        .replace(/\p{Diacritic}/gu, '')
        .toLowerCase();

export function isoDate(d: Date): string {
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

const WEEKDAYS = ['nedelu', 'pondelok', 'utorok', 'stredu', 'stvrtok', 'piatok', 'sobotu'];
const SHIFTS: Record<string, number> = { dnes: 0, vcera: 1, predvcerom: 2 };

/** Dátum v texte (dnes, včera, v piatok, 24.12.) — vráti aj text bez neho. */
function takeDate(text: string, today: Date): { rest: string; date: Date } {
    const daysAgo = (n: number) => new Date(today.getFullYear(), today.getMonth(), today.getDate() - n);

    // bodka za mesiacom odlišuje dátum „24.12." od sumy „24.12"
    const exact = /(^|\s)(\d{1,2})\.\s?(\d{1,2})\.(?:\s?(\d{4}))?(?=\s|$)/.exec(text);
    if (exact) {
        const [whole, , d, m, y] = exact;
        const date = new Date(y ? Number(y) : today.getFullYear(), Number(m) - 1, Number(d));
        if (date.getMonth() === Number(m) - 1 && date.getDate() === Number(d)) {
            // „30.12." napísané v januári je minulý rok, nie o jedenásť mesiacov
            if (!y && date.getTime() - today.getTime() > 60 * 86_400_000) date.setFullYear(date.getFullYear() - 1);
            return { rest: text.replace(whole, ' '), date };
        }
    }

    const words = text.split(/\s+/);
    for (let i = 0; i < words.length; i++) {
        const w = strip(words[i]);
        if (w in SHIFTS) return { rest: words.filter((_, j) => j !== i).join(' '), date: daysAgo(SHIFTS[w]) };
        const day = WEEKDAYS.indexOf(w);
        if (day >= 0 && i > 0 && /^vo?$/.test(strip(words[i - 1]))) {
            const back = (today.getDay() - day + 7) % 7 || 7;
            return { rest: words.filter((_, j) => j !== i && j !== i - 1).join(' '), date: daysAgo(back) };
        }
    }
    return { rest: text, date: daysAgo(0) };
}

export function parseEntry(input: string, today = new Date()): QuickEntry | null {
    const { rest, date } = takeDate(input.trim(), today);

    const found = [...rest.matchAll(/(?:^|\s)([+-])?\s?(\d{1,3}(?:\s\d{3})+|\d+)(?:[.,](\d{1,2}))?\s?(€|eur|e)?(?=\s|$)/gi)];
    if (!found.length) return null;
    // „2 kávy 7,20" — suma je tá s €, inak tá s halierom, inak posledná
    const m = found.find((f) => f[4]) ?? found.find((f) => f[3]) ?? found[found.length - 1];

    const amount = Number(m[2].replace(/\s/g, '') + '.' + (m[3] ?? '0'));
    const note = (rest.slice(0, m.index) + ' ' + rest.slice(m.index + m[0].length)).replace(/\s+/g, ' ').trim();
    if (!(amount > 0) || amount > 9_999_999 || !note) return null;

    return { type: m[1] === '+' ? 'income' : 'expense', amount, note: note.charAt(0).toUpperCase() + note.slice(1), date: isoDate(date) };
}
