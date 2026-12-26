// Typy a export obrázka pre Groš Wrapped (ročné zhrnutie).

export interface WrappedCategory {
    id: number;
    name: string;
    color: string;
    icon: string | null;
    amount: number;
    sharePct: number;
    previous: number | null;
    changePct: number | null;
    diff?: number;
}

export interface WrappedMonth {
    month: number;
    label: string;
    name: string;
    income: number;
    expense: number;
}

export interface WrappedTotals {
    income: number;
    expense: number;
    saved: number;
    savingsRate: number;
    events: number;
    count: number;
    perDay: number;
}

export interface WrappedData {
    year: number;
    partial: boolean;
    from: string;
    to: string;
    generatedAt: string;
    totals: WrappedTotals;
    previous: (WrappedTotals & { label: string }) | null;
    categories: { top: WrappedCategory[]; count: number; rise: WrappedCategory | null; drop: WrappedCategory | null };
    months: { list: WrappedMonth[]; max: WrappedMonth | null; min: WrappedMonth | null; average: number };
    weekday: { top: { day: number; name: string; amount: number }; list: { day: number; name: string; amount: number }[] } | null;
    biggestExpense: { amount: number; note: string | null; date: string; category: string | null; color: string } | null;
    days: { tracked: number; noSpend: number; longestStreak: number; streakFrom: string | null; streakTo: string | null };
    events: { name: string; amount: number; color: string; days: number }[];
    subscriptions: { count: number; yearly: number; top: { name: string; yearly: number; color: string }[] } | null;
    receipts: {
        receipts: number;
        spent: number;
        discounts: number;
        topItem: { name: string; spent: number; purchases: number } | null;
        frequentItem: { name: string; spent: number; purchases: number } | null;
        topMerchant: { merchant: string; spent: number; receipts: number } | null;
    } | null;
    investments: {
        bought: number;
        sold: number;
        investedPct: number | null;
        startValue: number | null;
        endValue: number | null;
        gain: number | null;
        gainPct: number | null;
        best: { ticker: string; name: string; color: string; gain: number; pct: number | null } | null;
    } | null;
    netWorth: { start: number | null; end: number; change: number | null; debtRepaid: number; debtEnd: number; newDebt: number } | null;
    goals: string[];
    resolutions?: WrappedResolution[];
    persona: { key: string; title: string; emoji: string; reason: string };
}

export type ResolutionStatus = 'done' | 'on_track' | 'behind' | 'failed' | 'unknown';

/** Ročný cieľ a jeho plnenie (WrappedResolutions::evaluate). */
export interface WrappedResolution {
    id: number;
    type: string;
    label: string;
    unit: string;
    dir: 'min' | 'max';
    target: number;
    actual: number | null;
    expected: number;
    pct: number | null;
    status: ResolutionStatus;
    reason: string | null;
}

export type AnalysisChart = 'none' | 'months' | 'categories' | 'history' | 'weekday';

export interface AnalysisGoal {
    type: string;
    target: number;
    categoryId: number | null;
    label: string;
    reason: string;
}

export interface WrappedAnalysis {
    headline: string;
    summary: string;
    sections: { title: string; body: string; tone: 'good' | 'warn' | 'neutral'; chart: AnalysisChart }[];
    recommendations: { title: string; body: string; impact: string }[];
    goals: AnalysisGoal[];
    resolutionsReview: string;
    model?: string;
    generatedAt?: string;
}

export interface NextResolution {
    id: number;
    type: string;
    target: number;
    label: string;
    reason: string | null;
}

export interface WrappedPayload {
    data: WrappedData;
    comment: string | null;
    analysis: WrappedAnalysis | null;
    analysisStatus: 'pending' | 'done' | 'failed' | null;
    analysisError: string | null;
    final: boolean;
    finalizedAt: string | null;
    seen: boolean;
    canFinalize: boolean;
}

export interface WrappedHistoryRow {
    year: number;
    final: boolean;
    income: number;
    expense: number;
    saved: number;
    savingsRate: number;
    invested: number;
    netWorthEnd: number | null;
    persona: string | null;
}

/** Typy ročných cieľov — zrkadlo WrappedResolutions::TYPES. */
export const GOAL_TYPES: Record<string, { label: string; unit: string; dir: 'min' | 'max' }> = {
    savings_rate_min: { label: 'Miera úspor aspoň', unit: '%', dir: 'min' },
    expense_max: { label: 'Výdavky za rok najviac', unit: '€', dir: 'max' },
    category_max: { label: 'Za kategóriu najviac', unit: '€', dir: 'max' },
    income_min: { label: 'Príjmy za rok aspoň', unit: '€', dir: 'min' },
    invest_min: { label: 'Investovať aspoň', unit: '€', dir: 'min' },
    no_spend_days_min: { label: 'Dní bez míňania aspoň', unit: 'dní', dir: 'min' },
    net_worth_min: { label: 'Čisté imanie na konci roka aspoň', unit: '€', dir: 'min' },
    debt_repaid_min: { label: 'Splatiť dlh aspoň', unit: '€', dir: 'min' },
};

export const RESOLUTION_STATUS: Record<ResolutionStatus, { label: string; color: string; bg: string }> = {
    done: { label: 'Splnené', color: 'var(--g-good)', bg: 'var(--g-good-bg)' },
    on_track: { label: 'Na dobrej ceste', color: 'var(--g-info)', bg: 'var(--g-info-bg)' },
    behind: { label: 'Zaostáva', color: 'var(--g-warn)', bg: 'var(--g-warn-bg)' },
    failed: { label: 'Nesplnené', color: 'var(--g-bad)', bg: 'var(--g-bad-bg)' },
    unknown: { label: 'Bez dát', color: 'var(--g-ink-2)', bg: 'var(--g-track)' },
};

/** Odseky textu z analýzy (oddelené prázdnym riadkom). */
export function paragraphs(text: string): string[] {
    return text
        .split(/\n\s*\n/)
        .map((p) => p.trim())
        .filter((p) => p.length > 0);
}

/** Percentuálna zmena oproti minulému roku; null, keď sa nedá porovnať. */
export function changePct(cur: number, prev: number | null | undefined): number | null {
    if (prev === null || prev === undefined || prev === 0) return null;
    return ((cur - prev) / Math.abs(prev)) * 100;
}

/** Farebné pozadia slajdov — každý slajd iná nálada. */
export const SLIDE_BACKGROUNDS = [
    'linear-gradient(160deg, #1b1446 0%, #5b2bd6 55%, #f0568c 100%)',
    'linear-gradient(160deg, #0b2e2a 0%, #0f8a6f 60%, #c9e84f 100%)',
    'linear-gradient(160deg, #2a0b1f 0%, #b3245c 55%, #ffb347 100%)',
    'linear-gradient(160deg, #081a3a 0%, #1f5fd6 60%, #5ce1e6 100%)',
    'linear-gradient(160deg, #1f1300 0%, #b45f00 55%, #f5c84a 100%)',
    'linear-gradient(160deg, #12062b 0%, #7a1fd6 50%, #20d3a4 100%)',
];

interface CardLine {
    label: string;
    value: string;
}

/**
 * Súhrnná karta ako PNG na story (1080 × 1920). Kreslí sa priamo na canvas —
 * bez knižnice a bez závislosti od toho, ako stránka práve vyzerá.
 */
export async function renderSummaryImage(opts: {
    year: number;
    partial: boolean;
    persona: { emoji: string; title: string; reason: string };
    lines: CardLine[];
    top: { name: string; color: string; value: string }[];
}): Promise<Blob> {
    const W = 1080;
    const H = 1920;
    const canvas = document.createElement('canvas');
    canvas.width = W;
    canvas.height = H;
    const ctx = canvas.getContext('2d')!;

    // načítať webfonty, inak canvas použije náhradný
    try {
        await Promise.all([document.fonts.load('800 80px "Bricolage Grotesque"'), document.fonts.load('600 40px "Instrument Sans"')]);
    } catch {
        /* nevadí — padne na systémové písmo */
    }
    const display = '"Bricolage Grotesque", system-ui, sans-serif';
    const sans = '"Instrument Sans", system-ui, sans-serif';

    const bg = ctx.createLinearGradient(0, 0, W * 0.6, H);
    bg.addColorStop(0, '#1b1446');
    bg.addColorStop(0.55, '#5b2bd6');
    bg.addColorStop(1, '#f0568c');
    ctx.fillStyle = bg;
    ctx.fillRect(0, 0, W, H);

    // dekoratívne kruhy
    ctx.globalAlpha = 0.12;
    ctx.fillStyle = '#ffffff';
    ctx.beginPath();
    ctx.arc(W - 80, 260, 260, 0, Math.PI * 2);
    ctx.fill();
    ctx.beginPath();
    ctx.arc(60, H - 200, 200, 0, Math.PI * 2);
    ctx.fill();
    ctx.globalAlpha = 1;

    ctx.fillStyle = '#ffffff';
    ctx.textBaseline = 'alphabetic';
    ctx.font = '700 40px ' + sans;
    ctx.globalAlpha = 0.8;
    ctx.fillText('GROŠ WRAPPED', 90, 170);
    ctx.globalAlpha = 1;
    ctx.font = '800 220px ' + display;
    ctx.fillText(String(opts.year), 80, 380);
    if (opts.partial) {
        ctx.font = '600 34px ' + sans;
        ctx.globalAlpha = 0.75;
        ctx.fillText('predbežné', 90, 440);
        ctx.globalAlpha = 1;
    }

    // osobnosť
    roundRect(ctx, 80, 500, W - 160, 300, 44, 'rgba(255,255,255,0.14)');
    ctx.font = '120px system-ui, "Apple Color Emoji", "Segoe UI Emoji", sans-serif';
    ctx.fillText(opts.persona.emoji, 130, 690);
    ctx.font = '600 32px ' + sans;
    ctx.globalAlpha = 0.8;
    ctx.fillText('Tvoja osobnosť roka', 300, 600);
    ctx.globalAlpha = 1;
    ctx.font = '800 72px ' + display;
    ctx.fillText(fit(ctx, opts.persona.title, W - 420), 300, 690);
    ctx.font = '500 30px ' + sans;
    ctx.globalAlpha = 0.85;
    ctx.fillText(fit(ctx, opts.persona.reason, W - 420), 300, 750);
    ctx.globalAlpha = 1;

    // čísla 2 × N
    const colW = (W - 160 - 40) / 2;
    const lines = opts.lines.slice(0, 6);
    lines.forEach((l, i) => {
        const x = 80 + (i % 2) * (colW + 40);
        const y = 870 + Math.floor(i / 2) * 200;
        roundRect(ctx, x, y, colW, 170, 36, 'rgba(255,255,255,0.10)');
        ctx.font = '600 28px ' + sans;
        ctx.globalAlpha = 0.75;
        ctx.fillText(l.label, x + 36, y + 60);
        ctx.globalAlpha = 1;
        ctx.font = '800 54px ' + display;
        ctx.fillText(fit(ctx, l.value, colW - 72), x + 36, y + 130);
    });

    // top kategórie
    const topY = 870 + Math.ceil(lines.length / 2) * 200 + 30;
    ctx.font = '700 32px ' + sans;
    ctx.globalAlpha = 0.8;
    ctx.fillText('Najviac išlo na', 90, topY);
    ctx.globalAlpha = 1;
    opts.top.slice(0, 3).forEach((c, i) => {
        const y = topY + 50 + i * 78;
        ctx.fillStyle = c.color;
        ctx.beginPath();
        ctx.arc(108, y + 18, 16, 0, Math.PI * 2);
        ctx.fill();
        ctx.fillStyle = '#ffffff';
        ctx.font = '600 36px ' + sans;
        const w = ctx.measureText(c.value).width;
        ctx.fillText(c.value, W - 90 - w, y + 32);
        ctx.font = '700 42px ' + display;
        ctx.fillText(i + 1 + '. ' + fit(ctx, c.name, W - 145 - w - 130), 145, y + 34);
    });

    ctx.font = '600 28px ' + sans;
    ctx.globalAlpha = 0.6;
    ctx.fillText('groš · môj rok v číslach', 90, H - 80);
    ctx.globalAlpha = 1;

    return new Promise((resolve, reject) =>
        canvas.toBlob((b) => (b ? resolve(b) : reject(new Error('Obrázok sa nepodarilo vytvoriť'))), 'image/png'),
    );
}

function roundRect(ctx: CanvasRenderingContext2D, x: number, y: number, w: number, h: number, r: number, fill: string) {
    ctx.save();
    ctx.fillStyle = fill;
    ctx.beginPath();
    ctx.moveTo(x + r, y);
    ctx.arcTo(x + w, y, x + w, y + h, r);
    ctx.arcTo(x + w, y + h, x, y + h, r);
    ctx.arcTo(x, y + h, x, y, r);
    ctx.arcTo(x, y, x + w, y, r);
    ctx.closePath();
    ctx.fill();
    ctx.restore();
}

/** Skráti text s „…", aby sa zmestil do šírky. */
function fit(ctx: CanvasRenderingContext2D, text: string, max: number): string {
    if (ctx.measureText(text).width <= max) return text;
    let t = text;
    while (t.length > 1 && ctx.measureText(t + '…').width > max) t = t.slice(0, -1);
    return t + '…';
}

/** Uloží alebo (na mobile) rovno zdieľa obrázok. */
export async function shareOrDownload(blob: Blob, filename: string): Promise<void> {
    const f = new File([blob], filename, { type: 'image/png' });
    const nav = navigator as Navigator & { canShare?: (d: ShareData) => boolean };
    if (nav.canShare?.({ files: [f] }) && /Mobi|Android|iPhone|iPad/i.test(navigator.userAgent)) {
        try {
            await nav.share({ files: [f], title: 'Môj Groš Wrapped' });
            return;
        } catch {
            /* zrušené — padne na stiahnutie */
        }
    }
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = filename;
    a.click();
    setTimeout(() => URL.revokeObjectURL(url), 2000);
}
