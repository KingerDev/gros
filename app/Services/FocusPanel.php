<?php

namespace App\Services;

use App\Models\User;

/**
 * Pravý panel „na očiach" v layoute: čo sa dá tento mesiac minúť, rozpočty,
 * ročné ciele z Wrapped a sporiace ciele. Zdieľaný prop na každej stránke.
 */
class FocusPanel
{
    public function __construct(
        protected SpendingPlanService $plan,
        protected FinanceService $finance,
        protected WrappedService $wrapped,
    ) {}

    /** @return array<string, mixed>|null */
    public function for(User $user): ?array
    {
        $plan = $this->plan->current($user);

        $budgets = $this->finance->budgetProgress($user)
            ->sortByDesc(fn ($b) => $b['limit_amount'] > 0 ? $b['spent'] / $b['limit_amount'] : 0)
            ->map(fn ($b) => [
                'id' => $b['id'],
                'category_id' => $b['category_id'],
                'category_ids' => $b['category_ids'],
                'name' => $b['name'],
                'period' => $b['period'],
                'limit' => $b['limit_amount'],
                'spent' => $b['spent'],
                'projected' => $b['projected'],
            ])
            ->values()
            ->all();

        $year = now()->year;
        $resolutions = $this->wrapped->resolutionProgress($user, $year);

        $goals = $user->goals()->orderBy('created_at')->get()->map(fn ($g) => [
            'id' => $g->id,
            'name' => $g->name,
            'target_amount' => (float) $g->target_amount,
            'saved_amount' => (float) $g->saved_amount,
            'color' => $g->color,
            'deadline' => $g->deadline?->toDateString(),
        ])->all();

        if (! $plan['configured'] && ! $budgets && ! $resolutions && ! $goals) {
            return null;
        }

        // na čo upozorniť odznakom, keď je panel zbalený
        $alerts = collect($budgets)->filter(fn ($b) => $b['spent'] > $b['limit'])->count()
            + collect($resolutions ?? [])->whereIn('status', ['behind', 'failed'])->count()
            + ($plan['configured'] && $plan['safeToSpend'] < 0 ? 1 : 0);

        return [
            'plan' => $plan['configured'] ? [
                'monthLabel' => $plan['monthLabel'],
                'safeToSpend' => $plan['safeToSpend'],
                'disposable' => $plan['disposable'],
                'spent' => $plan['spent'],
                'dailyLimit' => $plan['dailyLimit'],
                'daysLeft' => $plan['daysLeft'],
                'onTrack' => $plan['onTrack'],
                'projectedLeftover' => $plan['projectedLeftover'],
            ] : null,
            'budgets' => $budgets,
            'resolutions' => $resolutions ? ['year' => $year, 'items' => $resolutions] : null,
            'goals' => $goals,
            'alerts' => $alerts,
        ];
    }
}
