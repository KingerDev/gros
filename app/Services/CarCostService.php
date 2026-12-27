<?php

namespace App\Services;

use App\Models\Loan;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Koľko naozaj stojí auto. Splátka to nie je: časť z nej je istina, teda auto,
 * ktoré ti ostáva. Skutočný náklad je úrok, strata hodnoty a prevádzka.
 */
class CarCostService
{
    protected const WINDOW = 12;

    protected const GROUP = ['vozidlo', 'vehicle'];

    /** Platby za samotné auto (splátky, akontácia) — nahrádza ich úrok a strata hodnoty. */
    protected const FINANCING = ['lízing', 'leasing'];

    public function __construct(
        protected ExpenseClassifier $classifier,
        protected IncomeForecast $income,
    ) {}

    /** @return array<string, mixed> */
    public function forUser(User $user): array
    {
        $ids = $this->classifier->groupIds($user, self::GROUP);
        $loan = $this->carLoan($user, $ids);
        $end = CarbonImmutable::today()->startOfMonth();
        $from = $this->windowStart($user, $ids, $loan, $end);

        if ($from === null) {
            return ['has_data' => false];
        }

        $months = (int) $from->diffInMonths($end);
        [$running, $byMonth] = $this->running($user, $ids, $from, $end, $months);
        $runningTotal = array_sum(array_column($running, 'amount'));

        $interest = $loan ? $this->interest($loan, $months) / $months : 0.0;
        $depreciation = $loan ? $this->depreciation($loan, $from, $end) : 0.0;
        $payment = $loan && (float) $loan->balance > 0 ? (float) $loan->payment : 0.0;

        $income = array_intersect_key($this->income->history($user), array_flip(array_column($byMonth, 'ym')));
        $average = $income ? array_sum($income) / count($income) : 0.0;
        $real = $interest + $depreciation + $runningTotal;
        $value = $loan?->asset_value_now;

        return [
            'has_data' => true,
            'months' => $months,
            'from' => $from->toDateString(),
            // skutočný náklad za mesiac
            'real' => round($real, 2),
            'interest' => round($interest, 2),
            'depreciation' => round($depreciation, 2),
            'running' => $running,
            'running_total' => round($runningTotal, 2),
            'by_month' => $byMonth,
            // čo za mesiac odíde z účtu
            'payment' => round($payment, 2),
            'cash_out' => round($payment + $runningTotal, 2),
            'income_share' => $average > 0 ? round($real / $average * 100, 1) : null,
            'loan' => $loan ? [
                'id' => $loan->id,
                'name' => $loan->name,
                'balance' => (float) $loan->balance,
                'value' => $value,
                // čo by zostalo po predaji auta a splatení úveru
                'equity' => $value === null ? null : round($value - (float) $loan->balance, 2),
                'depreciation_pct' => $loan->asset_depreciation === null ? null : (float) $loan->asset_depreciation,
            ] : null,
        ];
    }

    /**
     * Úver na auto: podľa kategórie, inak podľa názvu.
     *
     * @param  list<int>  $ids
     */
    protected function carLoan(User $user, array $ids): ?Loan
    {
        $loans = $user->loans()->where('kind', 'owe')->orderByDesc('balance')->get();

        return $loans->first(fn (Loan $l) => $l->category_id !== null && in_array((int) $l->category_id, $ids, true))
            ?? $loans->first(fn (Loan $l) => (bool) preg_match('/\b(auto|auta|vozidlo|l[ií]zing|leasing|car)\b/iu', $l->name));
    }

    /**
     * Najviac 12 ukončených mesiacov, ale nie pred kúpou auta ani pred prvým
     * výdavkom naň. Mesiac kúpy je neúplný, preto sa začína až ďalším.
     *
     * @param  list<int>  $ids
     */
    protected function windowStart(User $user, array $ids, ?Loan $loan, CarbonImmutable $end): ?CarbonImmutable
    {
        $first = $ids ? $user->transactions()->analyzed()->where('type', 'expense')->whereIn('category_id', $ids)->min('date') : null;
        $start = $loan?->started_at?->toImmutable();
        if ($start === null) {
            if ($first === null) {
                return null;
            }
            $start = CarbonImmutable::parse($first);
        }

        $start = $start->day === 1 ? $start->startOfDay() : $start->startOfMonth()->addMonth();
        $start = $start->max($end->subMonths(self::WINDOW));

        return $start->lt($end) ? $start : null;
    }

    /**
     * Prevádzka po kategóriách v priemere na mesiac a jej súčty po mesiacoch.
     * Ročné platby z Predplatného sa rátajú dvanástinou, nech poistka
     * nenafúkne priemer za menej než rok.
     *
     * @param  list<int>  $ids
     * @return array{0: list<array{category_id: int, amount: float}>, 1: list<array{ym: string, amount: float}>}
     */
    protected function running(User $user, array $ids, CarbonImmutable $from, CarbonImmutable $end, int $months): array
    {
        $financing = $user->categories()->whereIn('id', $ids)->get(['id', 'name'])
            ->filter(fn ($c) => in_array(mb_strtolower($c->name), self::FINANCING, true))->pluck('id')->all();
        $ids = array_values(array_diff($ids, $financing));

        $rows = $this->classifier->excludeLoanPayments($user->transactions()->analyzed()->where('type', 'expense'), $user)
            ->whereIn('category_id', $ids)
            ->where('date', '>=', $from->toDateString())
            ->where('date', '<', $end->toDateString())
            ->get(['id', 'category_id', 'date', 'amount', 'refunded_amount', 'source', 'source_id']);

        $byMonth = [];
        for ($m = $from; $m->lt($end); $m = $m->addMonth()) {
            $byMonth[$m->format('Y-m')] = 0.0;
        }
        foreach ($rows as $t) {
            $byMonth[$t->date->format('Y-m')] += (float) $t->net_amount;
        }

        $yearly = $user->subscriptions()->where('cycle', 'yearly')->whereIn('category_id', $ids)->get(['id', 'category_id', 'amount']);
        $rows = $rows->reject(fn ($t) => $t->source === 'subscription' && $yearly->contains('id', $t->source_id));
        foreach ($yearly as $s) {
            // tá istá platba zapísaná rukou, kým ešte v Predplatnom nebola
            $price = (float) $s->amount;
            $byHand = $rows->first(fn ($t) => $t->source === null && $t->category_id === $s->category_id && abs($t->net_amount - $price) <= $price * 0.1);
            $rows = $byHand ? $rows->where('id', '!=', $byHand->id) : $rows;
        }

        $totals = $rows->groupBy('category_id')->map(fn ($g) => (float) $g->sum('net_amount') / $months);
        foreach ($yearly as $s) {
            $totals[$s->category_id] = ($totals[$s->category_id] ?? 0) + (float) $s->amount / 12;
        }

        return [
            $totals->filter(fn ($v) => $v > 0.005)->sortDesc()
                ->map(fn ($v, $id) => ['category_id' => (int) $id, 'amount' => round($v, 2)])->values()->all(),
            array_map(fn ($ym, $v) => ['ym' => $ym, 'amount' => round($v, 2)], array_keys($byMonth), $byMonth),
        ];
    }

    /** Úrok zaplatený za posledných $months splátok, spätne z dnešného zostatku. */
    protected function interest(Loan $loan, int $months): float
    {
        $rate = (float) $loan->rate / 100 / 12;
        $cap = (float) $loan->principal > 0 ? (float) $loan->principal : INF;
        $balance = (float) $loan->balance;
        $sum = 0.0;
        for ($i = 0; $i < $months && $balance > 0; $i++) {
            $balance = min($cap, ($balance + (float) $loan->payment) / (1 + $rate));
            $sum += $balance * $rate;
        }

        return $sum;
    }

    /** Strata hodnoty za mesiac v danom období. */
    protected function depreciation(Loan $loan, CarbonImmutable $from, CarbonImmutable $end): float
    {
        if ($loan->asset_value === null) {
            return 0.0;
        }

        return max(0.0, ($loan->assetValueAt($from) - $loan->assetValueAt($end)) / max(1, $from->diffInMonths($end)));
    }
}
