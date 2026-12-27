<?php

namespace App\Services;

use App\Models\Budget;
use App\Models\InvestmentTransaction;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Zdieľané finančné výpočty. Vracia surové čísla — formátovanie (€, privacy,
 * desatinné miesta) rieši frontend cez composable useMoney, aby prepínanie
 * súkromia bolo okamžité.
 */
class FinanceService
{
    public function __construct(protected ExpenseClassifier $classifier) {}

    /** Hodnota, vklad a zisk portfólia. */
    public function portfolio(User $user): array
    {
        $value = 0.0;
        $cost = 0.0;
        foreach ($user->investments()->get(['units', 'buy_price', 'current_price']) as $inv) {
            $value += (float) $inv->units * (float) $inv->current_price;
            $cost += (float) $inv->units * (float) $inv->buy_price;
        }
        $gain = $value - $cost;

        return [
            'value' => $value,
            'cost' => $cost,
            'gain' => $gain,
            'pct' => $cost > 0 ? $gain / $cost * 100 : 0,
        ];
    }

    /** Súčet zostatkov na účtoch. */
    public function cash(User $user): float
    {
        return (float) $user->accounts()->sum('balance');
    }

    /**
     * Najbližšie platby v horizonte N dní: predplatné + splátky úverov, zoradené podľa dátumu.
     * Splátka strhávaná z výplaty je v zozname v deň výplaty, ale nie v súčte — z účtu neodíde.
     */
    public function upcomingPayments(User $user, int $days = 30): array
    {
        $limit = CarbonImmutable::today()->addDays($days)->toDateString();

        $subs = $user->subscriptions()
            ->whereNotNull('next_payment')
            ->where('next_payment', '<=', $limit)
            ->get(['name', 'amount', 'next_payment', 'color'])
            ->map(fn ($s) => [
                'name' => $s->name,
                'amount' => (float) $s->amount,
                'date' => $s->next_payment->toDateString(),
                'color' => $s->color,
                'kind' => 'subscription',
            ]);

        $loans = $user->loans()
            ->where('kind', 'owe')
            ->where('payment', '>', 0)
            ->where('balance', '>', 0)
            ->whereNotNull('next_payment')
            ->where('next_payment', '<=', $limit)
            ->get(['name', 'payment', 'next_payment', 'from_wage', 'color']);
        $forecast = app(IncomeForecast::class);
        $months = $loans->contains('from_wage', true) ? $forecast->forUser($user, intdiv($days, 28) + 1)['months'] : [];
        $loans = $loans
            ->map(fn ($l) => [
                'name' => $l->name,
                'amount' => (float) $l->payment,
                'date' => $l->from_wage ? $forecast->deductionDate($months, $l->next_payment->toImmutable()) : $l->next_payment->toDateString(),
                'color' => $l->color,
                'kind' => 'loan',
                'from_wage' => $l->from_wage,
            ])
            ->where('date', '<=', $limit);

        $items = $subs->concat($loans)->sortBy('date')->values();

        return [
            'items' => $items->take(8)->all(),
            'count' => $items->count(),
            'total' => round((float) $items->reject(fn ($i) => $i['from_wage'] ?? false)->sum('amount'), 2),
            'days' => $days,
        ];
    }

    /** Čerpanie rozpočtov v ich aktuálnom období + projekcia tempa. */
    public function budgetProgress(User $user): Collection
    {
        $today = CarbonImmutable::today();

        // Rozpočet na skupinu (nadradenú kategóriu) zahŕňa aj všetky jej podkategórie
        $childrenByParent = $user->categories()
            ->whereNotNull('parent_id')
            ->get(['id', 'parent_id'])
            ->groupBy('parent_id');

        return $user->budgets()->with('categories:id')->orderBy('id')->get()->map(function ($b) use ($user, $today, $childrenByParent) {
            [$from, $total] = $this->budgetPeriod($b->period, $today);

            $chosen = $b->categoryIds();
            $catIds = $this->expandCategories($chosen, $childrenByParent);

            // výdavky z udalostí čerpajú rozpočet udalosti, nie mesačný rozpočet kategórie
            $spent = (float) $user->transactions()->analyzed()->routine()
                ->where('type', 'expense')
                ->whereIn('category_id', $catIds)
                ->where('date', '>=', $from->toDateString())
                ->sum(Transaction::netExpression());

            // Projekcia tempa: koľko sa minie do konca obdobia pri aktuálnom tempe
            $elapsed = max(1, $from->diffInDays($today) + 1);
            $projected = $spent / $elapsed * $total;

            return [
                'id' => $b->id,
                'category_id' => $b->category_id,
                'category_ids' => $chosen,
                'name' => $b->name,
                'limit_amount' => (float) $b->limit_amount,
                'period' => $b->period,
                'spent' => $spent,
                'projected' => round($projected, 2),
                'elapsed' => $elapsed,
                'total' => $total,
                'is_group' => count($catIds) > count($chosen),
            ];
        })->values();
    }

    /**
     * Vybrané kategórie rozpočtu + podkategórie tých, ktoré sú skupinou.
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    protected function expandCategories(array $ids, Collection $childrenByParent): array
    {
        return collect($ids)
            ->flatMap(fn ($id) => collect([$id])->merge($childrenByParent->get($id)?->pluck('id') ?? []))
            ->unique()->values()->all();
    }

    /**
     * Začiatok obdobia rozpočtu a počet jeho dní.
     *
     * @return array{0: CarbonImmutable, 1: int}
     */
    public function budgetPeriod(string $period, ?CarbonImmutable $today = null): array
    {
        $today ??= CarbonImmutable::today();

        return match ($period) {
            'week' => [$today->startOfWeek(), 7],
            'year' => [$today->startOfYear(), (int) $today->daysInYear],
            default => [$today->startOfMonth(), (int) $today->daysInMonth],
        };
    }

    /**
     * Transakcie, z ktorých sa skladá vyčerpaná suma rozpočtu — od najnovšej.
     * Pri rozpočte na skupinu zahŕňa aj podkategórie.
     */
    public function budgetTransactions(User $user, Budget $budget): Collection
    {
        [$from] = $this->budgetPeriod($budget->period);

        $childrenByParent = $user->categories()->whereNotNull('parent_id')->get(['id', 'parent_id'])->groupBy('parent_id');
        $catIds = $this->expandCategories($budget->categoryIds(), $childrenByParent);

        return $user->transactions()->analyzed()->routine()
            ->where('type', 'expense')
            ->whereIn('category_id', $catIds)
            ->where('date', '>=', $from->toDateString())
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->get(['id', 'category_id', 'date', 'note', 'split_note', 'amount', 'refunded_amount'])
            ->map(fn (Transaction $t) => [
                'id' => $t->id,
                'category_id' => $t->category_id,
                'date' => $t->date->toDateString(),
                'note' => $t->label(),
                'amount' => $t->net_amount,
                'refunded' => (float) ($t->refunded_amount ?? 0),
            ])
            ->values();
    }

    /** Príjmy/výdavky za posledných N dní (vrátane dneška). */
    public function flowSince(User $user, CarbonImmutable $from): array
    {
        $rows = $this->classifier->excludeSavings($user->transactions()->analyzed(), $user)
            ->where('date', '>=', $from->toDateString())
            ->get(['type', 'amount', 'refunded_amount']);

        $income = (float) $rows->where('type', 'income')->sum('amount');
        $expense = (float) $rows->where('type', 'expense')->sum('net_amount');

        return [
            'income' => $income,
            'expense' => $expense,
            'saved' => $income - $expense,
        ];
    }

    /** Výdavky zoskupené podľa kategórie (category_id) od dátumu. */
    public function expensesByCategory(User $user, CarbonImmutable $from): Collection
    {
        return $this->classifier->excludeSavings($user->transactions()->analyzed(), $user)
            ->where('type', 'expense')
            ->whereNotNull('category_id')
            ->where('date', '>=', $from->toDateString())
            ->get(['category_id', 'amount', 'refunded_amount'])
            ->groupBy('category_id')
            ->map(fn ($rows, $catId) => [
                'category_id' => (int) $catId,
                'amount' => (float) $rows->sum('net_amount'),
            ])
            ->sortByDesc('amount')
            ->values();
    }

    /** Príjmy/výdavky/čistý tok + investované (nákupy lots) po rokoch (medziročne). */
    public function yearlyHistory(User $user): Collection
    {
        $rows = $this->classifier->excludeSavings($user->transactions()->analyzed(), $user)->get(['type', 'amount', 'refunded_amount', 'date']);

        $lots = InvestmentTransaction::query()
            ->whereIn('investment_id', $user->investments()->select('id'))
            ->get(['type', 'units', 'price', 'date']);

        $txYears = $rows->groupBy(fn ($t) => $t->date->year);
        $lotYears = $lots->groupBy(fn ($l) => $l->date->year);

        return $txYears->keys()
            ->merge($lotYears->keys())
            ->unique()
            ->sort()
            ->values()
            ->map(function ($year) use ($txYears, $lotYears) {
                $yearRows = $txYears->get($year, collect());
                $income = (float) $yearRows->where('type', 'income')->sum('amount');
                $expense = (float) $yearRows->where('type', 'expense')->sum('net_amount');

                $yearLots = $lotYears->get($year, collect());
                $lotValue = fn ($l) => (float) $l->units * (float) $l->price;
                $invested = (float) $yearLots->where('type', 'buy')->sum($lotValue);
                $sold = (float) $yearLots->where('type', 'sell')->sum($lotValue);

                return [
                    'year' => (int) $year,
                    'income' => $income,
                    'expense' => $expense,
                    'net' => $income - $expense,
                    'rate' => $income > 0 ? ($income - $expense) / $income * 100 : 0,
                    'invested' => round($invested, 2),
                    'sold' => round($sold, 2),
                    'investedPct' => $income > 0 ? round($invested / $income * 100, 1) : null,
                ];
            });
    }

    protected function monthLabel(int $month): string
    {
        return __('gros.months_short')[$month];
    }
}
