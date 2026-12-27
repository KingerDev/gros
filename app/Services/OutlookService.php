<?php

namespace App\Services;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Výhľad účtov: koľko na nich bude každý deň najbližších mesiacov, ak bude
 * príjem ako pred rokom, míňanie ako doteraz a platby podľa dátumov.
 *
 * Von idú denné toky zvlášť (príjem, míňanie, platby, investície), nech si ich
 * stránka vie poskladať aj bez vkladov do investícií či s veľkým nákupom navyše.
 */
class OutlookService
{
    public const MONTHS = 6;

    /** Koľko za termín cieľa sa hľadá deň, keď naň už bude. */
    protected const SEARCH_MONTHS = 12;

    protected const MAX_MONTHS = 36;

    public function __construct(
        protected IncomeForecast $income,
        protected GoalPlanService $goals,
        protected SpendingPlanService $spending,
        protected FinanceService $finance,
        protected ExpenseClassifier $classifier,
    ) {}

    /** @return array<string, mixed> */
    public function forUser(User $user): array
    {
        $today = CarbonImmutable::today();
        $end = $today->addMonthsNoOverflow(self::MONTHS);
        $goals = $this->goals->forUser($user);

        // simuluje sa aj za koniec grafu, aby sa dalo povedať, či vyjdú ciele
        $last = $end;
        foreach ($goals as $g) {
            if ($g['remaining'] > 0 && $g['deadline'] !== null) {
                $last = $last->max(CarbonImmutable::parse($g['deadline'])->addMonths(self::SEARCH_MONTHS));
            }
        }
        $last = $last->min($today->addMonths(self::MAX_MONTHS));

        $income = $this->income->forUser($user, $this->monthsBetween($today, $last));
        $habits = $this->habits($user);
        $payments = $this->payments($user, $today, $last, $income['months']);
        $cash = $this->finance->cash($user);

        $flows = $this->flows($today, $last, $income['months'], $habits, $payments);
        $balances = $this->balances($cash, $flows);
        $goals = $this->checkGoals($goals, $balances['expected'], $today);

        $n = (int) $today->diffInDays($end);
        $shown = array_map(fn (array $f) => array_slice($f, 0, $n), $flows);

        return [
            'has_data' => $habits['months'] > 0,
            'cash' => round($cash, 2),
            'from' => $today->toDateString(),
            'to' => $end->toDateString(),
            'income' => ['months' => array_slice($income['months'], 0, $this->monthsBetween($today, $end) + 1)] + $income,
            'habits' => $habits,
            'payments' => array_values(array_filter($payments, fn ($p) => $p['date'] <= $end->toDateString())),
            // toky po dňoch, prvý je zajtrajšok
            'flows' => $shown,
            'goal_line' => $this->goalLine($goals, $shown['income'], $today),
            'lowest' => $this->lowest($cash, array_slice($balances['expected'], 0, $n), $today),
            'lowest_low' => $this->lowest($cash, array_slice($balances['low'], 0, $n), $today),
            'goals' => $goals,
        ];
    }

    /**
     * Mesiac po škole: čistá mzda oproti bývaniu, splátkam a dnešnej spotrebe.
     * Čo si používateľ nezadal, berie sa z Dôchodku a potom z priemerov.
     *
     * @return array<string, mixed>
     */
    public function afterSchool(User $user): array
    {
        $own = $user->outlook['after'] ?? [];
        $plan = $user->retire_contribution ?? [];
        $habits = $this->habits($user);

        $pick = function (mixed $own, mixed $retirement, float $default): array {
            return match (true) {
                $own !== null => ['value' => (float) $own, 'source' => 'own'],
                $retirement !== null && $retirement !== '' => ['value' => (float) $retirement, 'source' => 'retirement'],
                default => ['value' => $default, 'source' => 'average'],
            };
        };

        $housing = $this->classifier->groupIds($user, ['bývanie', 'housing']);

        return [
            'income' => $pick($own['income'] ?? null, $plan['later_income'] ?? null, (float) config('gros.average_wage.net_estimate')),
            'housing' => $pick($own['housing'] ?? null, $user->retire_housing, (float) config('gros.average_rent.amount')),
            'extra' => (float) ($own['extra'] ?? 0),
            // dnešné bývanie nahrádza budúce, preto v bežnom míňaní ani v predplatnom nie je
            'everyday' => round(max(0, $habits['everyday'] - $habits['housing']), 2),
            'events' => $habits['events'],
            'subscriptions' => round((float) $user->subscriptions()->get()
                ->reject(fn ($s) => in_array((int) $s->category_id, $housing, true))
                ->sum('monthly_amount'), 2),
            'loans' => $this->runningLoans($user),
            'months' => $habits['months'],
            'wage' => ['year' => config('gros.average_wage.year'), 'net' => config('gros.average_wage.net_estimate')],
            'rent' => config('gros.average_rent'),
        ];
    }

    /**
     * Ako človek míňa a investuje, z ukončených mesiacov (najviac 12). Bežné
     * míňanie je bez udalostí, splátok a predplatného, ktoré idú do výhľadu
     * zvlášť podľa dátumu, a bez jednorazoviek: strojček či akontácia by inak
     * strašili každý ďalší mesiac. Čo z nich sa opakuje, určuje používateľ —
     * spoločne s Rezervou.
     *
     * @return array{months: int, everyday: float, housing: float, events: float, invest_share: float, invest: float, one_offs: list<array<string, mixed>>}
     */
    public function habits(User $user): array
    {
        $history = array_slice($this->income->history($user), -12, null, true);
        $yms = array_keys($history);
        $count = count($yms);
        if ($count === 0) {
            return ['months' => 0, 'everyday' => 0.0, 'housing' => 0.0, 'events' => 0.0, 'invest_share' => 0.0, 'invest' => 0.0, 'one_offs' => []];
        }

        $from = CarbonImmutable::parse($yms[0].'-01');
        $to = CarbonImmutable::parse(end($yms).'-01')->endOfMonth();
        $within = fn ($query) => $query->where('type', 'expense')
            ->whereDate('date', '>=', $from->toDateString())->whereDate('date', '<=', $to->toDateString());

        $rows = $within($this->classifier->excludeLoanPayments(
            $this->classifier->excludeSavings($user->transactions()->analyzed(), $user), $user
        ))
            ->where(fn ($q) => $q->whereNull('source')->orWhere('source', '!=', 'subscription'))
            ->get(['id', 'split_id', 'event_id', 'category_id', 'date', 'note', 'split_note', 'amount', 'refunded_amount']);

        // predplatné zapísané rukou je vo výhľade už podľa dátumu
        $byHand = $rows->groupBy(fn ($t) => $t->date->format('Y-m'))
            ->flatMap(function (Collection $month, string $ym) use ($user) {
                $first = CarbonImmutable::parse($ym.'-01');

                return $this->spending->subscriptionsPaidByHand($user, $month->values(), $first, $first->endOfMonth());
            });
        $rows = $rows->whereNotIn('id', $byHand->all());

        [$events, $everyday] = $rows->partition(fn ($t) => $t->event_id !== null);
        $flagged = $this->classifier->oneOffIds($everyday, $count);
        $recurring = array_map('intval', $user->reserve_profile['recurring_transaction_ids'] ?? []);
        $oneOffs = $everyday->whereIn('id', $flagged);
        $everyday = $everyday->reject(fn ($t) => in_array($t->id, $flagged, true) && ! in_array($t->id, $recurring, true));
        $housing = $this->classifier->groupIds($user, ['bývanie', 'housing']);

        $savingsIds = $this->classifier->savingsCategoryIds($user);
        $invested = $savingsIds
            ? (float) $within($user->transactions()->analyzed())->whereIn('category_id', $savingsIds)
                // pravidelný vklad vedený ako predplatné je medzi platbami
                ->where(fn ($q) => $q->whereNull('source')->orWhere('source', '!=', 'subscription'))
                ->get(['amount', 'refunded_amount'])->sum('net_amount')
            : 0.0;
        $income = array_sum($history);

        return [
            'months' => $count,
            'everyday' => round((float) $everyday->sum('net_amount') / $count, 2),
            'housing' => round((float) $everyday->whereIn('category_id', $housing)->sum('net_amount') / $count, 2),
            'events' => round((float) $events->sum('net_amount') / $count, 2),
            // podiel z príjmu, nie suma: v slabom mesiaci sa investuje menej
            'invest_share' => $income > 0 ? round(min(1, max(0, $invested / $income)), 4) : 0.0,
            'invest' => round(max(0, $invested) / $count, 2),
            // veľké výdavky, ktoré v bežnom míňaní nie sú (ak nie sú označené ako opakujúce sa)
            'one_offs' => $oneOffs->sortByDesc('net_amount')->map(fn ($t) => [
                'id' => $t->id,
                'date' => $t->date->toDateString(),
                'category_id' => $t->category_id,
                'note' => $t->label(),
                'amount' => round((float) $t->net_amount, 2),
                'recurring' => in_array($t->id, $recurring, true),
            ])->values()->all(),
        ];
    }

    /**
     * Platby so známym dátumom od zajtra do $last; príjem zo splátok pôžičky je záporný.
     * Splátka strhávaná z výplaty odíde v ten istý deň, keď výplata príde.
     *
     * @param  list<array<string, mixed>>  $months  odhad príjmu po mesiacoch
     * @return list<array{date: string, name: string, amount: float, kind: string, yearly: bool}>
     */
    protected function payments(User $user, CarbonImmutable $today, CarbonImmutable $last, array $months): array
    {
        $out = [];

        foreach ($user->subscriptions()->whereNotNull('next_payment')->get() as $s) {
            $yearly = $s->cycle === 'yearly';
            foreach ($this->dates($s->next_payment->toImmutable(), $yearly ? 12 : 1, $today, $last) as $date) {
                $out[] = ['date' => $date, 'name' => $s->name, 'amount' => (float) $s->amount, 'kind' => 'subscription', 'yearly' => $yearly];
            }
        }

        foreach ($user->loans()->whereNotNull('next_payment')->where('payment', '>', 0)->where('balance', '>', 0)->get() as $l) {
            $balance = (float) $l->balance;
            $first = $l->next_payment->toImmutable();
            $dates = $l->from_wage
                ? $this->wageDates($first, $today, $last, $months)
                : $this->dates($first, 1, $today, $last);
            foreach ($dates as $date) {
                // posledná splátka nepresiahne zostatok s úrokom — ako RecurringPaymentService
                $interest = round($balance * (float) $l->rate / 100 / 12, 2);
                $amount = min((float) $l->payment, $balance + $interest);
                $balance -= $amount - $interest;
                $out[] = ['date' => $date, 'name' => $l->name, 'amount' => round($l->kind === 'lent' ? -$amount : $amount, 2), 'kind' => $l->kind === 'lent' ? 'lent' : 'loan', 'yearly' => false];
                if ($balance <= 0.005) {
                    break;
                }
            }
        }

        // naplánovaná udalosť s rozpočtom: čo z neho ešte nie je minuté
        $events = $user->events()->where('budget', '>', 0)->whereDate('ends_on', '>', $today->toDateString())->whereDate('starts_on', '<=', $last->toDateString())
            ->with('transactions:id,event_id,type,amount,refunded_amount')->get();
        foreach ($events as $e) {
            $left = (float) $e->budget - (float) $e->transactions->where('type', 'expense')->sum('net_amount');
            if ($left > 0) {
                $date = $e->starts_on->toImmutable()->max($today->addDay());
                $out[] = ['date' => $date->toDateString(), 'name' => $e->name, 'amount' => round($left, 2), 'kind' => 'event', 'yearly' => false];
            }
        }

        usort($out, fn ($a, $b) => [$a['date'], $b['amount']] <=> [$b['date'], $a['amount']]);

        return $out;
    }

    /**
     * Dni výplat od mesiaca najbližšej splátky.
     *
     * @param  list<array<string, mixed>>  $months
     * @return list<string>
     */
    protected function wageDates(CarbonImmutable $first, CarbonImmutable $today, CarbonImmutable $last, array $months): array
    {
        $out = [];
        for ($m = $first->max($today)->startOfMonth(); $m->lte($last); $m = $m->addMonth()) {
            $date = $this->income->deductionDate($months, $m);
            if ($date <= $last->toDateString()) {
                $out[] = $date;
            }
        }

        return $out;
    }

    /**
     * Termíny po dnešku; 31. sa v kratšom mesiaci platí posledný deň.
     *
     * @return list<string>
     */
    protected function dates(CarbonImmutable $first, int $step, CarbonImmutable $today, CarbonImmutable $last): array
    {
        $out = [];
        // zmeškaný termín bez účtu sa neposúva sám, preto môže ležať dávno v minulosti
        $n = $first->lt($today) ? intdiv((int) $first->diffInMonths($today), $step) * $step : 0;
        for (; ($date = $first->addMonthsNoOverflow($n))->lte($last); $n += $step) {
            if ($date->gt($today)) {
                $out[] = $date->toDateString();
            }
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $months
     * @param  array<string, mixed>  $habits
     * @param  list<array<string, mixed>>  $payments
     * @return array{income: list<float>, low: list<float>, spend: list<float>, fixed: list<float>, invest: list<float>, invest_low: list<float>}
     */
    protected function flows(CarbonImmutable $today, CarbonImmutable $last, array $months, array $habits, array $payments): array
    {
        $incomeOn = [];
        foreach ($months as $m) {
            $incomeOn[$m['date']] = [$m['rest'], $m['low']];
        }
        $fixedOn = [];
        foreach ($payments as $p) {
            $fixedOn[$p['date']] = ($fixedOn[$p['date']] ?? 0) + $p['amount'];
        }

        $out = ['income' => [], 'low' => [], 'spend' => [], 'fixed' => [], 'invest' => [], 'invest_low' => []];
        for ($d = $today->addDay(); $d->lte($last); $d = $d->addDay()) {
            $date = $d->toDateString();
            [$income, $low] = $incomeOn[$date] ?? [0.0, 0.0];
            $out['income'][] = round($income, 2);
            $out['low'][] = round($low, 2);
            $out['spend'][] = round($habits['everyday'] / $d->daysInMonth, 4);
            $out['fixed'][] = round($fixedOn[$date] ?? 0, 2);
            $out['invest'][] = round($income * $habits['invest_share'], 2);
            $out['invest_low'][] = round($low * $habits['invest_share'], 2);
        }

        return $out;
    }

    /**
     * @param  array<string, list<float>>  $flows
     * @return array{expected: list<float>, low: list<float>}
     */
    protected function balances(float $cash, array $flows): array
    {
        $expected = $low = [];
        $a = $b = $cash;
        foreach ($flows['spend'] as $i => $spend) {
            $out = $spend + $flows['fixed'][$i];
            $a += $flows['income'][$i] - $flows['invest'][$i] - $out;
            $b += $flows['low'][$i] - $flows['invest_low'][$i] - $out;
            $expected[] = round($a, 2);
            $low[] = round($b, 2);
        }

        return ['expected' => $expected, 'low' => $low];
    }

    /**
     * Najnižší bod vrátane dneška.
     *
     * @param  list<float>  $balances
     * @return array{date: string, balance: float}
     */
    protected function lowest(float $cash, array $balances, CarbonImmutable $today): array
    {
        $all = [round($cash, 2), ...$balances];
        $min = min($all);

        return ['date' => $today->addDays((int) array_search($min, $all, true))->toDateString(), 'balance' => $min];
    }

    /**
     * Bude v deň termínu na účtoch dosť? Porovnáva sa so všetkým, čo majú ciele
     * dovtedy mať spolu — inak by dva ciele rátali s tými istými peniazmi.
     *
     * @param  list<array<string, mixed>>  $goals
     * @param  list<float>  $balances
     * @return list<array<string, mixed>>
     */
    protected function checkGoals(array $goals, array $balances, CarbonImmutable $today): array
    {
        $saved = array_sum(array_column($goals, 'saved_amount'));

        return array_map(function (array $g) use ($goals, $balances, $today, $saved) {
            $g['missing'] = $g['ready_on'] = null;
            if ($g['remaining'] <= 0 || $g['deadline'] === null || $g['status'] === 'late') {
                return $g;
            }
            $at = max(0, (int) $today->diffInDays(CarbonImmutable::parse($g['deadline'])) - 1);
            if (! isset($balances[$at])) {
                return $g;
            }

            $needed = $saved + array_sum(array_column(array_filter(
                $goals, fn ($o) => $o['deadline'] !== null && $o['deadline'] <= $g['deadline']
            ), 'remaining'));
            $g['missing'] = round(max(0, $needed - $balances[$at]), 2);
            if ($g['missing'] > 0) {
                for ($i = $at; $i < count($balances); $i++) {
                    if ($balances[$i] >= $needed) {
                        $g['ready_on'] = $today->addDays($i + 1)->toDateString();
                        break;
                    }
                }
            }

            return $g;
        }, $goals);
    }

    /**
     * Koľko má byť na účtoch odložené na ciele, keď sa z každého príjmu odloží
     * podiel tých, ktoré sú v mesačnom pláne.
     *
     * @param  list<array<string, mixed>>  $goals
     * @param  list<float>  $income
     * @return list<float>
     */
    protected function goalLine(array $goals, array $income, CarbonImmutable $today): array
    {
        $saved = array_sum(array_column($goals, 'saved_amount'));
        $line = [];
        $come = 0.0;
        foreach ($income as $i => $amount) {
            $come += $amount;
            $line[] = $come;
        }

        return array_map(function (float $sum) use ($goals, $saved) {
            foreach ($goals as $g) {
                if ($g['in_plan']) {
                    $saved += min($g['remaining'], $g['share'] * $sum);
                }
            }

            return round($saved, 2);
        }, $line);
    }

    /**
     * Vlastné úvery, ktoré ešte bežia, a kedy sa skončia.
     *
     * @return list<array{name: string, payment: float, until: ?string}>
     */
    protected function runningLoans(User $user): array
    {
        $plans = app(LoanPlanService::class)->forUser($user)['loans'];

        return $user->loans()->where('kind', 'owe')->where('balance', '>', 0)->where('payment', '>', 0)->orderBy('name')->get()
            ->map(fn ($l) => [
                'name' => $l->name,
                'payment' => (float) $l->payment,
                'until' => ($plans[$l->id]['ok'] ?? false) ? $plans[$l->id]['payoff_date'] : null,
            ])->values()->all();
    }

    protected function monthsBetween(CarbonImmutable $from, CarbonImmutable $to): int
    {
        return (int) $from->startOfMonth()->diffInMonths($to->startOfMonth());
    }
}
