// Sporiaci cieľ s odporúčaním zo servera (App\Services\GoalPlanService).

export interface GoalPlan {
    id: number;
    name: string;
    target_amount: number;
    saved_amount: number;
    /** Odložené tento mesiac. */
    deposited: number;
    color: string;
    deadline: string | null;
    remaining: number;
    status: 'done' | 'open' | 'late' | 'no_income' | 'hard' | 'ok';
    /** Podiel z každého príjmu (0,1 = 10 %), ktorý treba odkladať, aby termín vyšiel. */
    share: number | null;
    /** Koľko to je v najslabšom a najsilnejšom mesiaci do termínu. */
    least: number | null;
    most: number | null;
    income: number | null;
    in_plan: boolean;
}

export const goalPct = (g: { target_amount: number; saved_amount: number }): number =>
    g.target_amount > 0 ? Math.min(100, (g.saved_amount / g.target_amount) * 100) : 0;

/** Krátka rada pod názov cieľa; prázdna, keď niet čo povedať. */
export function goalAdvice(g: GoalPlan): string {
    const pct = Math.round((g.share ?? 0) * 100);
    switch (g.status) {
        case 'ok':
            return `odkladaj ${pct} % z príjmu`;
        case 'hard':
            return `treba až ${pct} % príjmu`;
        case 'late':
            return 'termín už prešiel';
        case 'no_income':
            return 'do termínu už nič nepríde';
        default:
            return '';
    }
}
