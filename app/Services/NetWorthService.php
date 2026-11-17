<?php

namespace App\Services;

use App\Models\InvestmentTransaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Séria čistého imania (mesačná, týždenná alebo denná) = hotovosť + portfólio
 * + majetok financovaný úvermi − dlhy.
 * Hotovosť sa rekonštruuje spätne z aktuálnych zostatkov a tokov transakcií,
 * portfólio z PortfolioHistoryService, dlhy sa odhadujú spätne zo splátok a úroku
 * (od začiatku úveru, predtým 0).
 *
 * Každý bod má `ym` (kľúč obdobia: Y-m, pri týždni nedeľa Y-m-d, pri dni Y-m-d) a `from`/`to`
 * (rozsah dní, ktoré pokrýva).
 */
class NetWorthService
{
    public function __construct(protected PortfolioHistoryService $portfolioHistory) {}

    /**
     * @param  int|null  $maxMonths  najviac posledných N mesiacov; null = od prvej transakcie
     * @return array<int, array<string, mixed>>
     */
    public function monthlySeries(User $user, ?int $maxMonths = 24): array
    {
        $end = CarbonImmutable::today()->startOfMonth();

        $firstTx = $user->transactions()->min('date');
        $start = $firstTx ? CarbonImmutable::parse($firstTx)->startOfMonth() : $end;
        if ($maxMonths !== null && $start->diffInMonths($end) + 1 > $maxMonths) {
            $start = $end->subMonths($maxMonths - 1);
        }

        $buckets = [];
        for ($m = $start; $m <= $end; $m = $m->addMonth()) {
            $buckets[$m->format('Y-m')] = [$m, $m->endOfMonth(), $this->label($m->format('Y-m'))];
        }

        $history = collect($this->portfolioHistory->monthlySeries($user)['series'])->pluck('value', 'ym')->all();

        return $this->build($user, $buckets, $history, fn (CarbonImmutable $d) => $d->format('Y-m'));
    }

    /**
     * Posledných N týždňov (pondelok–nedeľa), najskôr od týždňa prvej transakcie.
     *
     * @return array<int, array<string, mixed>>
     */
    public function weeklySeries(User $user, int $weeks): array
    {
        $week = fn (CarbonImmutable $d) => $d->startOfWeek(CarbonInterface::MONDAY);
        $end = $week(CarbonImmutable::today());

        $firstTx = $user->transactions()->min('date');
        $start = $firstTx ? $week(CarbonImmutable::parse($firstTx)) : $end;
        if ((int) $start->diffInWeeks($end) + 1 > $weeks) {
            $start = $end->subWeeks($weeks - 1);
        }

        $buckets = [];
        for ($w = $start; $w <= $end; $w = $w->addWeek()) {
            $sunday = $w->addDays(6);
            $buckets[$sunday->toDateString()] = [$w, $sunday, $sunday->format('j. n.')];
        }

        $history = collect($this->portfolioHistory->weeklySeries($user, $start)['series'])->pluck('value', 'date')->all();

        return $this->build($user, $buckets, $history, fn (CarbonImmutable $d) => $week($d)->addDays(6)->toDateString());
    }

    /**
     * Po dňoch od $from po dnešok, najskôr od dňa prvej transakcie.
     *
     * @return array<int, array<string, mixed>>
     */
    public function dailySeries(User $user, CarbonImmutable $from): array
    {
        $end = CarbonImmutable::today();

        $firstTx = $user->transactions()->min('date');
        $start = $firstTx ? max($from->startOfDay(), CarbonImmutable::parse($firstTx)->startOfDay()) : $end;
        $start = min($start, $end);

        $buckets = [];
        for ($d = $start; $d <= $end; $d = $d->addDay()) {
            $buckets[$d->toDateString()] = [$d, $d, $d->format('j. n.')];
        }

        $history = collect($this->portfolioHistory->dailySeries($user, $start)['series'])->pluck('value', 'date')->all();

        return $this->build($user, $buckets, $history, fn (CarbonImmutable $d) => $d->toDateString());
    }

    /**
     * @param  array<string, array{0: CarbonImmutable, 1: CarbonImmutable, 2: string}>  $buckets  kľúč → [od, do, popis]
     * @param  array<string, float>  $history  hodnota portfólia po kľúčoch
     * @param  callable(CarbonImmutable): string  $keyOf  dátum → kľúč obdobia
     * @return array<int, array<string, mixed>>
     */
    protected function build(User $user, array $buckets, array $history, callable $keyOf): array
    {
        $keys = array_keys($buckets);
        $start = $buckets[$keys[0]][0];

        [$cash, $income, $expense] = $this->cashSeries($user, $keys, $start, $keyOf);
        $bought = $this->boughtSeries($user, $start, $keyOf);
        $invest = $this->investSeries($user, $keys, $history);
        $debt = $this->debtSeries($user, $buckets);
        $assets = $this->assetSeries($user, $buckets);

        $series = [];
        foreach ($buckets as $key => [$from, $to, $label]) {
            $series[] = [
                'ym' => $key,
                'label' => $label,
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'cash' => round($cash[$key], 2),
                'invest' => round($invest[$key], 2),
                'debt' => round($debt[$key], 2),
                'assets' => round($assets[$key], 2),
                'value' => round($cash[$key] + $invest[$key] + $assets[$key] - $debt[$key], 2),
                // toky v období → rozklad zmeny oproti predošlému bodu
                'income' => round($income[$key] ?? 0, 2),
                'expense' => round($expense[$key] ?? 0, 2),
                'bought' => round($bought[$key] ?? 0, 2),
            ];
        }

        return $series;
    }

    /**
     * Hotovosť na konci obdobia = aktuálny súčet zostatkov mínus čistý tok
     * (príjmy − výdavky) všetkých neskorších období. Prevody sú interné.
     *
     * @param  array<int, string>  $keys
     * @return array{0: array<string, float>, 1: array<string, float>, 2: array<string, float>} hotovosť, príjmy, výdavky
     */
    protected function cashSeries(User $user, array $keys, CarbonImmutable $start, callable $keyOf): array
    {
        $currentCash = (float) $user->accounts()->sum('balance');

        $rows = $user->transactions()
            ->where('type', '!=', 'transfer')
            ->where('date', '>=', $start->toDateString())
            ->get(['type', 'amount', 'date']);

        $income = [];
        $expense = [];
        foreach ($rows as $r) {
            $key = $keyOf(CarbonImmutable::parse($r->date));
            if ($r->type === 'income') {
                $income[$key] = ($income[$key] ?? 0.0) + (float) $r->amount;
            } else {
                $expense[$key] = ($expense[$key] ?? 0.0) + (float) $r->amount;
            }
        }

        $cash = [];
        $running = $currentCash;
        for ($i = count($keys) - 1; $i >= 0; $i--) {
            $cash[$keys[$i]] = $running;
            $running -= ($income[$keys[$i]] ?? 0.0) - ($expense[$keys[$i]] ?? 0.0);
        }

        return [$cash, $income, $expense];
    }

    /**
     * Čisté nákupy investícií (nákupy − predaje) po obdobiach. Odčítané od zmeny
     * hodnoty portfólia dajú zmenu ceny (trh).
     *
     * @return array<string, float>
     */
    protected function boughtSeries(User $user, CarbonImmutable $start, callable $keyOf): array
    {
        $lots = InvestmentTransaction::query()
            ->whereIn('investment_id', $user->investments()->select('id'))
            ->where('date', '>=', $start->toDateString())
            ->get(['type', 'units', 'price', 'date']);

        $out = [];
        foreach ($lots as $l) {
            $key = $keyOf(CarbonImmutable::parse($l->date));
            $out[$key] = ($out[$key] ?? 0.0) + ($l->type === 'buy' ? 1 : -1) * (float) $l->units * (float) $l->price;
        }

        return $out;
    }

    /**
     * Hodnota portfólia po obdobiach. Pozície so zadanými nákupmi/predajmi
     * idú z histórie (pred prvým nákupom 0), pozície bez nich nemajú históriu,
     * takže sa rátajú dnešnou hodnotou naplocho — inak by graf v poslednom
     * období skočil o ich celú hodnotu.
     *
     * @param  array<int, string>  $keys
     * @param  array<string, float>  $history
     * @return array<string, float>
     */
    protected function investSeries(User $user, array $keys, array $history): array
    {
        $currentValue = 0.0;
        $withoutLots = 0.0;
        foreach ($user->investments()->withCount('lots')->get(['id', 'units', 'current_price']) as $inv) {
            $value = (float) $inv->units * (float) $inv->current_price;
            $currentValue += $value;
            if ($inv->lots_count === 0) {
                $withoutLots += $value;
            }
        }

        $out = [];
        $last = 0.0;
        foreach ($keys as $key) {
            $last = $history[$key] ?? $last;
            $out[$key] = $last + $withoutLots;
        }

        // najnovšie obdobie vždy živá hodnota
        if ($keys) {
            $out[end($keys)] = $currentValue;
        }

        return $out;
    }

    /**
     * Dlhy (kind=owe) spätne: každá splátka sa rozdelí na úrok a istinu, takže
     * zostatok pred mesiacom = (dnešný zostatok + splátka) / (1 + mesačná
     * sadzba). Ohraničené istinou. Splátky sú mesačné, takže v týždennej sérii
     * sa dlh mení raz za mesiac. Pred začiatkom úveru (started_at) je dlh 0;
     * bez zadaného začiatku sa istina drží naspäť donekonečna.
     *
     * @param  array<string, array{0: CarbonImmutable, 1: CarbonImmutable, 2: string}>  $buckets
     * @return array<string, float>
     */
    protected function debtSeries(User $user, array $buckets): array
    {
        $loans = $user->loans()->where('kind', 'owe')->get(['balance', 'principal', 'payment', 'rate', 'started_at']);
        $thisMonth = CarbonImmutable::today()->startOfMonth();

        $out = [];
        foreach ($buckets as $key => [, $to]) {
            $monthsAgo = max(0, (int) $to->startOfMonth()->diffInMonths($thisMonth));
            $sum = 0.0;
            foreach ($loans as $loan) {
                // úver vzniknutý po tomto období ešte neexistoval
                if ($loan->started_at && $loan->started_at->startOfDay()->gt($to)) {
                    continue;
                }
                $est = (float) $loan->balance;
                $monthlyRate = (float) $loan->rate / 100 / 12;
                $cap = (float) $loan->principal > 0 ? (float) $loan->principal : INF;
                for ($i = 0; $i < $monthsAgo && $est < $cap; $i++) {
                    $est = ($est + (float) $loan->payment) / (1 + $monthlyRate);
                }
                $sum += min($est, $cap);
            }
            $out[$key] = $sum;
        }

        return $out;
    }

    /**
     * Majetok financovaný úvermi po obdobiach — od začiatku úveru, s ročnou
     * stratou hodnoty. Posledné obdobie sa oceňuje k dnešku, nie ku koncu mesiaca.
     *
     * @param  array<string, array{0: CarbonImmutable, 1: CarbonImmutable, 2: string}>  $buckets
     * @return array<string, float>
     */
    protected function assetSeries(User $user, array $buckets): array
    {
        $loans = $user->loans()->where('kind', 'owe')->whereNotNull('asset_value')->get();
        $today = CarbonImmutable::today();

        $out = [];
        foreach ($buckets as $key => [, $to]) {
            $at = $to->gt($today) ? $today : $to;
            $out[$key] = (float) $loans->sum(fn ($loan) => $loan->assetValueAt($at));
        }

        return $out;
    }

    protected function label(string $ym): string
    {
        [$y, $m] = explode('-', $ym);

        return __('gros.months_short')[(int) $m].' '.substr($y, 2);
    }
}
