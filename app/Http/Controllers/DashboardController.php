<?php

namespace App\Http\Controllers;

use App\Services\AnalyticsService;
use App\Services\AnomalyDetector;
use App\Services\EmergencyFundService;
use App\Services\FinanceService;
use App\Services\NetWorthService;
use App\Services\SpendingPlanService;
use App\Support\Period;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    /** Rozsah grafu imania je v mesiacoch (0 = celé obdobie); týždeň nemá mesačné číslo. */
    public const NW_WEEK = -1;

    public function __invoke(
        Request $request,
        FinanceService $finance,
        AnalyticsService $analytics,
        SpendingPlanService $plan,
        NetWorthService $netWorth,
        AnomalyDetector $anomalies,
        EmergencyFundService $fund,
    ): Response {
        $user = $request->user();
        $period = Period::fromRequest($request)->settled();

        $portfolio = $finance->portfolio($user);
        $cash = $finance->cash($user);
        $portValue = $portfolio['value'];
        $loanOwed = (float) $user->loans()->where('kind', 'owe')->sum('balance');

        // Obdobím riadené: príjmy/výdavky/úspory, porovnanie s minulým obdobím
        $sum = $analytics->summary($user, $period);
        $prevPeriod = $period->comparable();
        $prevSum = $prevPeriod ? $analytics->summary($user, $prevPeriod) : null;

        // Rozpočty: 4 najviac čerpané (podiel spent/limit)
        $budgets = $finance->budgetProgress($user)
            ->sortByDesc(fn ($b) => $b['limit_amount'] > 0 ? $b['spent'] / $b['limit_amount'] : 0)
            ->take(4)
            ->values();

        return Inertia::render('gros/Dashboard', [
            'period' => $period->toArray(),
            'dataRange' => $analytics->dataRange($user),
            'accounts' => $user->accounts()->orderBy('name')->get(['id', 'name']),
            'stats' => [
                'netWorth' => $cash + $portValue - $loanOwed,
                'grossWorth' => $cash + $portValue,
                'cash' => $cash,
                'income' => $sum['income'],
                'expense' => $sum['expense'],
                'saved' => $sum['net'],
                'savedPct' => $sum['savingsRate'],
            ],
            'prevStats' => $prevSum ? [
                'label' => $prevPeriod->label,
                'income' => $prevSum['income'],
                'expense' => $prevSum['expense'],
                'saved' => $prevSum['net'],
            ] : null,
            'netWorthRange' => $nwRange = $this->netWorthRange($request),
            // 1T, 1M po dňoch; 6M, 1R po týždňoch; inak po mesiacoch
            'netWorthSeries' => match (true) {
                $nwRange === self::NW_WEEK => $netWorth->dailySeries($user, CarbonImmutable::today()->subWeek()),
                $nwRange === 1 => $netWorth->dailySeries($user, CarbonImmutable::today()->subMonth()),
                in_array($nwRange, [6, 12], true) => $netWorth->weeklySeries($user, $nwRange === 6 ? 26 : 52),
                default => $netWorth->monthlySeries($user, $nwRange ?: null),
            },
            // začiatky úverov → značka v grafe (alebo poznámka, ak sú pred jeho začiatkom)
            'netWorthLoans' => $user->loans()->where('kind', 'owe')->whereNotNull('started_at')->orderBy('started_at')->get()
                ->map(fn ($l) => ['name' => $l->name, 'date' => $l->started_at->toDateString()])->values(),
            // to isté číslo ako na stránke Rezerva — jedna definícia výdavkov
            'reserve' => $this->reserveSummary($fund->forUser($user)),
            // nezvyčajné výdavky — čisto štatisticky, bez AI
            'anomalies' => $anomalies->recent($user),
            'insights' => array_slice($analytics->insights($user, $period), 0, 2),
            'portfolio' => $portfolio,
            'upcoming' => $finance->upcomingPayments($user, 30),
            'budgets' => $budgets,
            'goals' => $user->goals()->orderBy('created_at')->get()->map(fn ($g) => [
                'id' => $g->id,
                'name' => $g->name,
                'target_amount' => (float) $g->target_amount,
                'saved_amount' => (float) $g->saved_amount,
                'color' => $g->color,
                'deadline' => $g->deadline?->toDateString(),
            ]),
            'loanOwed' => $loanOwed,
            'plan' => $plan->current($user),
        ]);
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    protected function reserveSummary(array $report): array
    {
        return [
            'essential' => $report['expenses']['essential'],
            'months' => $report['covered_months'],
            'target_months' => $report['months'],
            'gap' => $report['gap'],
            'progress_pct' => $report['progress_pct'],
            'has_data' => $report['expenses']['has_data'],
        ];
    }

    /**
     * Dĺžka grafu čistého imania v mesiacoch (0 = celé obdobie). Voľba z
     * prepínača (?nw=) sa pamätá v session ako obdobie.
     */
    protected function netWorthRange(Request $request): int
    {
        $allowed = [self::NW_WEEK, 1, 6, 12, 24, 60, 0];

        if ($request->has('nw') && in_array($request->integer('nw'), $allowed, true)) {
            $request->session()->put('gros_nw_range', $request->integer('nw'));
        }

        $range = $request->session()->get('gros_nw_range', 0);

        return in_array($range, $allowed, true) ? $range : 0;
    }
}
