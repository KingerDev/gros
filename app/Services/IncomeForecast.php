<?php

namespace App\Services;

use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Príjem v ďalších mesiacoch pri zárobku, ktorý sa cez rok mení.
 *
 * Priemer by v lete podstrelil a v zime sľúbil peniaze, ktoré neprídu. Mesiac sa
 * preto odhaduje podľa toho istého mesiaca pred rokom, a kto vie viac (dohodnuté
 * zmeny), môže si ho prepísať. Vedľa odhadu ide opatrné číslo: toľko, koľko prišlo
 * v najhorších po sebe idúcich mesiacoch, aké v histórii naozaj boli.
 */
class IncomeForecast
{
    /** Z menej mesiacov sa nedá povedať, čo je slabé obdobie. */
    public const MIN_MONTHS = 3;

    protected const AVERAGE_MONTHS = 12;

    /** Menej než štvrtina odhadu nie je výplata, tá ešte len príde. */
    protected const PAID_FROM = 0.25;

    /** Ďalej do minulosti už príjem o dnešku nič nehovorí. */
    protected const HISTORY_MONTHS = 36;

    public function __construct(protected ExpenseClassifier $classifier) {}

    /**
     * Príjem ukončených mesiacov, v ktorých sa evidovalo. Mesiac bez príjmu je
     * nula, mesiac bez záznamov chýba. Prvý mesiac evidencie býva neúplný.
     *
     * @return array<string, float> Y-m → suma, od najstaršieho
     */
    public function history(User $user): array
    {
        $before = CarbonImmutable::today()->startOfMonth()->toDateString();
        $recorded = $user->transactions()->analyzed()
            ->where('type', '!=', 'transfer')
            ->where('date', '<', $before)
            ->selectRaw(Transaction::yearMonth().' as ym')
            ->groupBy('ym')->orderBy('ym')
            ->pluck('ym');
        if ($recorded->count() > self::MIN_MONTHS) {
            $recorded = $recorded->slice(1);
        }

        $income = $this->incomeOf($user)
            ->where('date', '<', $before)
            ->selectRaw(Transaction::yearMonth().' as ym, SUM(amount) as total')
            ->groupBy('ym')
            ->pluck('total', 'ym');

        return $recorded->slice(-self::HISTORY_MONTHS)
            ->mapWithKeys(fn (string $ym) => [$ym => round((float) ($income[$ym] ?? 0), 2)])
            ->all();
    }

    /**
     * Tento mesiac (index 0) a $ahead ďalších.
     *
     * `rest` je to, čo ešte príde a kedy (`date`), `low` to isté opatrne. V tomto
     * mesiaci je v `expected` aj to, čo už prišlo.
     *
     * @return array{months: list<array<string, mixed>>, average: float, weakest: ?float, strongest: ?float, count: int, cautious: bool}
     */
    public function forUser(User $user, int $ahead): array
    {
        $today = CarbonImmutable::today();
        $history = $this->history($user);
        $own = $this->ownMonths($user);
        $recent = array_slice($history, -self::AVERAGE_MONTHS);
        $enough = count($recent) >= self::MIN_MONTHS;

        $average = $recent ? array_sum($recent) / count($recent) : 0.0;
        $fallback = ['average', $average];
        if (! $enough && $user->monthly_income !== null) {
            $fallback = ['setting', (float) $user->monthly_income];
        } elseif (! $recent) {
            $fallback = ['none', 0.0];
        }

        $received = (float) $this->incomeOf($user)
            ->whereDate('date', '>=', $today->startOfMonth()->toDateString())
            ->whereDate('date', '<=', $today->toDateString())
            ->sum('amount');
        $payday = $this->payday($user);

        $months = [];
        $guessed = 0;       // koľko mesiacov dopredu si používateľ nezadal sám
        $ownLow = 0.0;
        $cumulative = 0.0;
        $lowBefore = 0.0;
        for ($i = 0; $i <= $ahead; $i++) {
            $month = $today->startOfMonth()->addMonths($i);
            $ym = $month->format('Y-m');
            $reference = $this->lastYear($history, $month);

            [$source, $expected] = match (true) {
                isset($own[$ym]) => ['own', $own[$ym]],
                $reference !== null => ['last_year', $reference],
                default => $fallback,
            };

            $date = $month->day(min($payday, $month->daysInMonth));
            $rest = $expected;
            if ($i === 0) {
                [$rest, $date] = $this->restOfMonth($expected, $received, $source, $date, $today);
                $expected = $received + $rest;
            }

            $cumulative += $rest;
            if ($source === 'own') {
                $ownLow += $rest;
            } elseif ($i > 0) {
                $guessed++;
            }
            // opatrný súčet nesmie prerásť odhad, inak by čiary vymenili miesta
            $low = min($cumulative, $enough ? $ownLow + $this->worstRun($history, $guessed) : $cumulative);

            $months[] = [
                'ym' => $ym,
                'date' => $date->toDateString(),
                'expected' => round($expected, 2),
                'received' => $i === 0 ? round($received, 2) : 0.0,
                'rest' => round($rest, 2),
                'low' => round($low - $lowBefore, 2),
                'source' => $source,
                'reference' => $reference,
            ];
            $lowBefore = $low;
        }

        return [
            'months' => $months,
            'average' => round($average, 2),
            'weakest' => $recent ? min($recent) : null,
            'strongest' => $recent ? max($recent) : null,
            'count' => count($recent),
            'cautious' => $enough,
        ];
    }

    /**
     * Kedy sa prejaví splátka strhávaná z výplaty: v deň, keď má v mesiaci
     * splátky prísť výplata. Kým nie je zapísaná, výplata ešte len príde.
     *
     * @param  list<array<string, mixed>>  $months  mesiace z forUser()
     */
    public function deductionDate(array $months, CarbonImmutable $due): string
    {
        $today = CarbonImmutable::today();
        $ym = max($due->format('Y-m'), $today->format('Y-m'));
        $date = array_column($months, 'date', 'ym')[$ym] ?? $due->toDateString();

        return max($date, $today->addDay()->toDateString());
    }

    /**
     * Príjem, ktorý si používateľ pre mesiac zadal sám.
     *
     * @return array<string, float>
     */
    public function ownMonths(User $user): array
    {
        return array_map('floatval', (array) ($user->outlook['income'] ?? []));
    }

    /**
     * Koľko z odhadu ešte príde do konca mesiaca. Keď výplatný deň už bol
     * a peniaze prišli, mesiac sa berie ako uzavretý — okrem sumy, ktorú si
     * používateľ zadal sám.
     *
     * @return array{0: float, 1: CarbonImmutable}
     */
    protected function restOfMonth(float $expected, float $received, string $source, CarbonImmutable $payday, CarbonImmutable $today): array
    {
        $rest = max(0.0, $expected - $received);
        $last = $today->endOfMonth()->startOfDay();
        if ($today->gte($last) || ($payday->lte($today) && $received > 0 && $received >= $expected * self::PAID_FROM && $source !== 'own')) {
            return [0.0, $last];
        }

        return [$rest, $payday->gt($today) ? $payday : $last];
    }

    /** @param array<string, float> $history */
    protected function lastYear(array $history, CarbonImmutable $month): ?float
    {
        for ($years = 1; $years <= 3; $years++) {
            $ym = $month->subYears($years)->format('Y-m');
            if (isset($history[$ym])) {
                return $history[$ym];
            }
        }

        return null;
    }

    /**
     * Najmenej, čo prišlo za $n po sebe idúcich mesiacov histórie. Na dlhšie
     * obdobie, než je história, sa jej súčet predĺži v rovnakom pomere.
     *
     * @param  array<string, float>  $history
     */
    protected function worstRun(array $history, int $n): float
    {
        $values = array_values($history);
        $count = count($values);
        if ($n <= 0 || $count === 0) {
            return 0.0;
        }
        if ($n > $count) {
            return array_sum($values) * $n / $count;
        }

        $sum = $worst = array_sum(array_slice($values, 0, $n));
        for ($i = $n; $i < $count; $i++) {
            $sum += $values[$i] - $values[$i - $n];
            $worst = min($worst, $sum);
        }

        return max(0.0, $worst);
    }

    /** Deň v mesiaci, do ktorého zvyčajne príde aspoň polovica peňazí. */
    protected function payday(User $user): int
    {
        $byDay = [];
        $rows = $this->incomeOf($user)
            ->whereDate('date', '>=', CarbonImmutable::today()->subYear()->toDateString())
            ->get(['date', 'amount']);
        foreach ($rows as $t) {
            $byDay[$t->date->day] = ($byDay[$t->date->day] ?? 0) + (float) $t->amount;
        }
        ksort($byDay);

        $half = array_sum($byDay) / 2;
        $sum = 0.0;
        foreach ($byDay as $day => $amount) {
            $sum += $amount;
            if ($sum >= $half) {
                return $day;
            }
        }

        return 15;
    }

    /** Zárobok bez prijatých a vrátených pôžičiek. */
    protected function incomeOf(User $user)
    {
        return $this->classifier->excludeSavings($user->transactions()->analyzed(), $user)->where('type', 'income');
    }
}
