<?php

namespace App\Services;

use App\Models\Investment;
use App\Models\InvestmentTransaction;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WrappedYear;
use App\Services\Receipts\ReceiptItemAnalytics;
use App\Support\Period;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Groš Wrapped — ročné zhrnutie v štýle „tvoj rok v číslach".
 *
 * Všetky čísla sa počítajú tak isto ako v Analýzach (bez prevodov, bez vkladov
 * do portfólia, výdavky po odrátaní vrátení). Rozbehnutý rok sa porovnáva
 * s rovnakými dňami minulého roka, uzavretý s celým minulým rokom.
 *
 * Výsledok sa ukladá do wrapped_years; po uzavretí roka sa už neprepočítava.
 */
class WrappedService
{
    protected const WEEKDAYS = ['', 'pondelok', 'utorok', 'streda', 'štvrtok', 'piatok', 'sobota', 'nedeľa'];

    /** Zmena kategórie pod touto sumou nie je zaujímavá. */
    protected const MIN_CATEGORY_CHANGE = 20.0;

    public function __construct(
        protected AnalyticsService $analytics,
        protected ExpenseClassifier $classifier,
        protected EventService $events,
        protected NetWorthService $netWorth,
        protected PortfolioHistoryService $portfolio,
        protected ReceiptItemAnalytics $receipts,
        protected FinanceService $finance,
    ) {}

    /**
     * Roky, za ktoré sa dá Wrapped pozrieť: tie s transakciami, aktuálny až od decembra.
     *
     * @return list<int>
     */
    public function availableYears(User $user, ?CarbonImmutable $today = null): array
    {
        $today ??= CarbonImmutable::today();

        return $this->finance->yearlyHistory($user)
            ->pluck('year')
            ->filter(fn (int $y) => $y < $today->year || ($y === $today->year && $today->month === 12))
            ->sort()
            ->values()
            ->all();
    }

    /** Uložené zhrnutie roka; neuzavreté sa pri tom prepočíta. */
    public function forYear(User $user, int $year): WrappedYear
    {
        $row = $user->wrappedYears()->firstOrNew(['year' => $year]);

        if (! $row->isFinal()) {
            $row->data = $this->build($user, $year);
            $row->save();
        }

        return $row;
    }

    /**
     * Súhrn všetkých rokov na porovnanie — uložené (zmrazené) čísla tam, kde sú,
     * inak živý výpočet.
     *
     * @param  list<int>  $years
     * @return list<array<string, mixed>>
     */
    public function history(User $user, array $years): array
    {
        $rows = $user->wrappedYears()->whereIn('year', $years)->get()->keyBy('year');
        $live = $this->finance->yearlyHistory($user)->keyBy('year');

        return collect($years)->map(function (int $year) use ($rows, $live) {
            $row = $rows->get($year);
            if ($row) {
                $d = $row->data;

                return [
                    'year' => $year,
                    'final' => $row->isFinal(),
                    'income' => $d['totals']['income'],
                    'expense' => $d['totals']['expense'],
                    'saved' => $d['totals']['saved'],
                    'savingsRate' => $d['totals']['savingsRate'],
                    'invested' => $d['investments']['bought'] ?? 0.0,
                    'netWorthEnd' => $d['netWorth']['end'] ?? null,
                    'persona' => $d['persona']['title'] ?? null,
                ];
            }

            $l = $live->get($year);

            return [
                'year' => $year,
                'final' => false,
                'income' => round($l['income'], 2),
                'expense' => round($l['expense'], 2),
                'saved' => round($l['net'], 2),
                'savingsRate' => (int) round($l['rate']),
                'invested' => $l['invested'],
                'netWorthEnd' => null,
                'persona' => null,
            ];
        })->values()->all();
    }

    /** @return array<string, mixed> */
    public function build(User $user, int $year, ?CarbonImmutable $today = null): array
    {
        $today ??= CarbonImmutable::today();
        $start = CarbonImmutable::create($year, 1, 1);
        $yearEnd = $start->endOfYear()->startOfDay();
        $end = $today->lt($yearEnd) ? $today : $yearEnd;
        $partial = $today->lt($yearEnd);

        $period = new Period('year', $start, $end, (string) $year, (string) $year);
        // rozbehnutý rok proti rovnakým dňom minulého, inak celý minulý rok
        $prevStart = $start->subYear();
        $prevEnd = $partial ? $end->subYear() : $prevStart->endOfYear()->startOfDay();
        $prevPeriod = new Period('year', $prevStart, $prevEnd, (string) ($year - 1), (string) ($year - 1));

        $totals = $this->totals($user, $period);
        $prev = $this->totals($user, $prevPeriod);
        $hasPrev = $prev['count'] > 0;

        $rows = $this->rows($user, $period);
        $expenses = $rows->where('type', 'expense');

        $categories = $this->categories($user, $period, $hasPrev ? $prevPeriod : null);
        $investments = $this->investments($user, $year, $totals['income']);
        // obdobie, ktoré je naozaj zapísané: od prvej po poslednú transakciu roka (aj prevody)
        $coverage = $this->coverage($user, $start, $end);
        $days = $this->days($expenses, $coverage[0], $coverage[1]);
        $events = $this->events->inPeriod($user, $period)
            ->map(fn (array $e) => ['name' => $e['name'], 'amount' => $e['amount'], 'color' => $e['color'], 'days' => $e['days']])
            ->take(5)->values()->all();

        $data = [
            'year' => $year,
            'partial' => $partial,
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
            'generatedAt' => now()->toIso8601String(),
            'totals' => $totals,
            'previous' => $hasPrev ? $prev + [
                'label' => $partial ? '1. 1. – '.$prevEnd->format('j. n. Y') : (string) ($year - 1),
            ] : null,
            'categories' => $categories,
            'months' => $this->months($rows, $end, $coverage),
            'weekday' => $this->weekday($expenses),
            'biggestExpense' => $this->biggestExpense($user, $expenses),
            'days' => $days,
            'events' => $events,
            'subscriptions' => $this->subscriptions($user, $yearEnd),
            'receipts' => $this->receiptStats($user, $period),
            'investments' => $investments,
            'netWorth' => $this->netWorthChange($user, $year),
            'goals' => $user->goals()
                ->whereColumn('saved_amount', '>=', 'target_amount')
                ->where('target_amount', '>', 0)
                ->whereBetween('updated_at', [$start, $yearEnd->endOfDay()])
                ->pluck('name')->values()->all(),
        ];

        $data['persona'] = $this->persona($data);
        // ročné ciele na tento rok a ako dopadli (pri uzavretí sa zmrazia spolu s číslami)
        $data['resolutions'] = WrappedResolutions::evaluate(
            $user->wrappedResolutions()->with('category')->where('year', $year)->orderBy('id')->get(),
            $data,
        );

        return $data;
    }

    /**
     * Priebeh ročných cieľov — na dashboard. Prepočet celého roka nie je lacný,
     * preto sa drží v cache, kým sa nezmení žiadna transakcia ani cieľ.
     *
     * @return list<array<string, mixed>>|null
     */
    public function resolutionProgress(User $user, int $year): ?array
    {
        $res = $user->wrappedResolutions()->where('year', $year);
        if (! $res->exists()) {
            return null;
        }

        $stamp = implode('|', [
            $user->transactions()->count(),
            $user->transactions()->max('updated_at'),
            $res->max('updated_at'),
            $res->count(),
        ]);

        return Cache::remember(
            'wrapped-resolutions:'.$user->id.':'.$year.':'.md5($stamp),
            now()->addDay(),
            fn () => $this->build($user, $year)['resolutions'],
        );
    }

    /**
     * Výdavky po kategóriách a mesiacoch — podklad pre analýzu.
     *
     * @return list<array{category: string, months: array<int, float>, total: float}>
     */
    public function categoryMonths(User $user, int $year, int $limit = 15): array
    {
        $start = CarbonImmutable::create($year, 1, 1);
        $end = min(CarbonImmutable::today(), $start->endOfYear()->startOfDay());
        $period = new Period('year', $start, $end, (string) $year, (string) $year);
        $names = $user->categories()->pluck('name', 'id');

        return $this->rows($user, $period)
            ->where('type', 'expense')
            ->groupBy('category_id')
            ->map(function (Collection $g, $id) use ($names) {
                $months = array_fill(1, 12, 0.0);
                foreach ($g as $t) {
                    $months[$t->date->month] += (float) $t->net_amount;
                }

                return [
                    'category' => $names->get($id) ?? 'Bez kategórie',
                    'months' => array_map(fn ($v) => round($v, 2), $months),
                    'total' => round(array_sum($months), 2),
                ];
            })
            ->sortByDesc('total')
            ->take($limit)
            ->values()
            ->all();
    }

    /** @return array<string, mixed> */
    protected function totals(User $user, Period $period): array
    {
        $s = $this->analytics->summary($user, $period);
        $days = max(1, (int) $period->from->diffInDays($period->to) + 1);

        return [
            'income' => round($s['income'], 2),
            'expense' => round($s['expense'], 2),
            'saved' => round($s['net'], 2),
            'savingsRate' => (int) $s['savingsRate'],
            'events' => round($s['events'], 2),
            'count' => $s['count'],
            'perDay' => round($s['expense'] / $days, 2),
        ];
    }

    /**
     * Transakcie roka, ktoré vstupujú do súčtov (rovnaký filter ako summary).
     *
     * @return Collection<int, Transaction>
     */
    protected function rows(User $user, Period $period): Collection
    {
        return $period->apply($this->classifier->excludeSavings(
            $user->transactions()->analyzed()->where('type', '!=', 'transfer'), $user
        ))->get(['id', 'split_id', 'type', 'amount', 'refunded_amount', 'date', 'note', 'category_id', 'event_id']);
    }

    /** @return array<string, mixed> */
    protected function categories(User $user, Period $period, ?Period $prevPeriod): array
    {
        $cats = $user->categories()->get(['id', 'name', 'color', 'icon'])->keyBy('id');
        $cur = $this->analytics->byCategory($user, $period, 'expense')->keyBy('category_id');
        $prev = $prevPeriod ? $this->analytics->byCategory($user, $prevPeriod, 'expense')->keyBy('category_id') : collect();
        $total = max(0.01, $cur->sum('amount'));

        $card = function (int $id, float $amount, ?float $before) use ($cats, $total) {
            $c = $cats->get($id);

            return [
                'id' => $id,
                'name' => $c?->name ?? 'Bez kategórie',
                'color' => $c?->color ?? '#9a9cab',
                'icon' => $c?->icon,
                'amount' => round($amount, 2),
                'sharePct' => round($amount / $total * 100, 1),
                'previous' => $before === null ? null : round($before, 2),
                'changePct' => $before ? round(($amount - $before) / $before * 100, 1) : null,
            ];
        };

        $top = $cur->take(5)->map(fn ($g) => $card($g['category_id'], $g['amount'], $prev->has($g['category_id']) ? $prev[$g['category_id']]['amount'] : ($prevPeriod ? 0.0 : null)))->values()->all();

        $rise = $drop = null;
        if ($prevPeriod) {
            $changes = $cur->keys()->merge($prev->keys())->unique()
                ->map(fn ($id) => ['id' => (int) $id, 'cur' => (float) ($cur[$id]['amount'] ?? 0), 'prev' => (float) ($prev[$id]['amount'] ?? 0)])
                ->map(fn ($r) => $r + ['diff' => $r['cur'] - $r['prev']]);
            $up = $changes->where('diff', '>=', self::MIN_CATEGORY_CHANGE)->sortByDesc('diff')->first();
            $down = $changes->where('diff', '<=', -self::MIN_CATEGORY_CHANGE)->sortBy('diff')->first();
            $rise = $up ? $card($up['id'], $up['cur'], $up['prev']) + ['diff' => round($up['diff'], 2)] : null;
            $drop = $down ? $card($down['id'], $down['cur'], $down['prev']) + ['diff' => round($down['diff'], 2)] : null;
        }

        // všetky kategórie (pre ročné ciele typu „kategória najviac X €")
        $all = $cur->map(fn ($g) => ['id' => (int) $g['category_id'], 'name' => $cats->get($g['category_id'])?->name ?? 'Bez kategórie', 'amount' => round($g['amount'], 2)])->values()->all();

        return ['top' => $top, 'count' => $cur->count(), 'rise' => $rise, 'drop' => $drop, 'all' => $all];
    }

    /**
     * Prvý a posledný deň roka, za ktorý sú zapísané transakcie. Dni pred začiatkom
     * histórie či po poslednom zápise by inak vyzerali ako dni bez míňania.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    protected function coverage(User $user, CarbonImmutable $start, CarbonImmutable $end): array
    {
        // < nasledujúci deň: SQLite ukladá dátum aj s časom, <= posledný deň by ho vynechal
        $q = fn () => $user->transactions()->where('date', '>=', $start->toDateString())->where('date', '<', $end->addDay()->toDateString());
        $first = $q()->min('date');
        $last = $q()->max('date');

        return [
            $first ? CarbonImmutable::parse($first)->startOfDay() : $start,
            $last ? CarbonImmutable::parse($last)->startOfDay() : $end,
        ];
    }

    /**
     * @param  Collection<int, Transaction>  $rows
     * @param  array{0: CarbonImmutable, 1: CarbonImmutable}  $coverage
     * @return array<string, mixed>
     */
    protected function months(Collection $rows, CarbonImmutable $end, array $coverage): array
    {
        $byMonth = $rows->groupBy(fn (Transaction $t) => $t->date->month);
        $list = [];
        for ($m = 1; $m <= $end->month; $m++) {
            $g = $byMonth->get($m, collect());
            $list[] = [
                'month' => $m,
                'label' => __('gros.months_short')[$m],
                'name' => __('gros.months')[$m],
                'income' => round((float) $g->where('type', 'income')->sum('amount'), 2),
                'expense' => round((float) $g->where('type', 'expense')->sum('net_amount'), 2),
            ];
        }

        // len mesiace, v ktorých sa niečo dialo (prázdny začiatok histórie nie je „najlacnejší mesiac")
        $active = collect($list)->filter(fn ($m) => $m['expense'] > 0);
        // ako najlacnejší sa berú len mesiace zapísané celé — nie začiatok histórie,
        // posledný (rozpísaný) mesiac ani rozbehnutý aktuálny
        [$first, $last] = $coverage;
        $complete = $active->filter(function ($m) use ($first, $last, $end) {
            $from = CarbonImmutable::create($end->year, $m['month'], 1);

            return $first->lte($from) && $last->gte($from->endOfMonth()->startOfDay()) && $end->gte($from->endOfMonth()->startOfDay());
        });

        return [
            'list' => $list,
            'max' => $active->sortByDesc('expense')->first(),
            'min' => $complete->count() >= 2 ? $complete->sortBy('expense')->first() : null,
            'average' => $active->count() ? round($active->avg('expense'), 2) : 0.0,
        ];
    }

    /**
     * @param  Collection<int, Transaction>  $expenses
     * @return array<string, mixed>|null
     */
    protected function weekday(Collection $expenses): ?array
    {
        if ($expenses->isEmpty()) {
            return null;
        }

        $by = $expenses->groupBy(fn (Transaction $t) => $t->date->dayOfWeekIso)
            ->map(fn ($g) => (float) $g->sum('net_amount'));
        $list = [];
        for ($d = 1; $d <= 7; $d++) {
            $list[] = ['day' => $d, 'name' => self::WEEKDAYS[$d], 'amount' => round($by->get($d, 0.0), 2)];
        }
        $top = collect($list)->sortByDesc('amount')->first();

        return ['top' => $top, 'list' => $list];
    }

    /**
     * @param  Collection<int, Transaction>  $expenses
     * @return array<string, mixed>|null
     */
    protected function biggestExpense(User $user, Collection $expenses): ?array
    {
        /** @var Transaction|null $t */
        $t = Transaction::payments($expenses)->sortByDesc('net_amount')->first();
        if (! $t) {
            return null;
        }
        $cat = $t->category_id ? $user->categories()->find($t->category_id, ['name', 'color']) : null;

        return [
            'amount' => round((float) $t->net_amount, 2),
            'note' => $t->note,
            'date' => $t->date->toDateString(),
            'category' => $cat?->name,
            'color' => $cat?->color ?? '#9a9cab',
        ];
    }

    /**
     * Dni bez míňania a najdlhšia séria v rámci zapísaného obdobia.
     *
     * @param  Collection<int, Transaction>  $expenses
     * @return array<string, mixed>
     */
    protected function days(Collection $expenses, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $spent = $expenses->map(fn (Transaction $t) => $t->date->toDateString())->unique()->flip();

        $free = $streak = $best = 0;
        $bestEnd = null;
        $tracked = 0;
        for ($d = $start; $d <= $end; $d = $d->addDay()) {
            $tracked++;
            if ($spent->has($d->toDateString())) {
                $streak = 0;

                continue;
            }
            $free++;
            $streak++;
            if ($streak > $best) {
                [$best, $bestEnd] = [$streak, $d];
            }
        }

        return [
            'tracked' => $tracked,
            'noSpend' => $free,
            'longestStreak' => $best,
            'streakFrom' => $bestEnd?->subDays($best - 1)->toDateString(),
            'streakTo' => $bestEnd?->toDateString(),
        ];
    }

    /**
     * Predplatné, ktoré boli v Groši evidované do konca roka, prepočítané na rok.
     *
     * @return array<string, mixed>|null
     */
    protected function subscriptions(User $user, CarbonImmutable $yearEnd): ?array
    {
        $subs = $user->subscriptions()->where('created_at', '<=', $yearEnd->endOfDay())->get();
        if ($subs->isEmpty()) {
            return null;
        }

        return [
            'count' => $subs->count(),
            'yearly' => round($subs->sum(fn ($s) => $s->monthly_amount * 12), 2),
            'top' => $subs->sortByDesc('monthly_amount')->take(3)
                ->map(fn ($s) => ['name' => $s->name, 'yearly' => round($s->monthly_amount * 12, 2), 'color' => $s->color])
                ->values()->all(),
        ];
    }

    /** @return array<string, mixed>|null */
    protected function receiptStats(User $user, Period $period): ?array
    {
        $r = $this->receipts->report($user, $period);
        if (($r['totals']['receipts'] ?? 0) === 0) {
            return null;
        }
        $items = collect($r['items']);
        $top = $items->first();
        $frequent = $items->sortByDesc('purchases')->first();

        return [
            'receipts' => $r['totals']['receipts'],
            'spent' => $r['totals']['spent'],
            'discounts' => $r['totals']['discounts'],
            'topItem' => $top ? ['name' => $top['name'], 'spent' => $top['spent'], 'purchases' => $top['purchases']] : null,
            'frequentItem' => $frequent ? ['name' => $frequent['name'], 'spent' => $frequent['spent'], 'purchases' => $frequent['purchases']] : null,
            'topMerchant' => $r['merchants'][0] ?? null,
        ];
    }

    /**
     * Nákupy, predaje a zhodnotenie portfólia za rok. Zhodnotenie = zmena hodnoty
     * mínus čisté nákupy; ceny sú z histórie (Yahoo), preto môže chýbať.
     *
     * @return array<string, mixed>|null
     */
    protected function investments(User $user, int $year, float $income): ?array
    {
        $lots = InvestmentTransaction::query()
            ->whereIn('investment_id', $user->investments()->select('id'))
            ->whereYear('date', $year)
            ->get(['investment_id', 'type', 'units', 'price']);
        $value = fn ($l) => (float) $l->units * (float) $l->price;
        $bought = round((float) $lots->where('type', 'buy')->sum($value), 2);
        $sold = round((float) $lots->where('type', 'sell')->sum($value), 2);

        if (! $user->investments()->exists()) {
            return null;
        }

        $startKey = ($year - 1).'-12';
        $endKey = $year.'-12';
        $gain = $startValue = $endValue = null;
        $best = null;

        try {
            $series = collect($this->portfolio->monthlySeries($user)['series'])->keyBy('ym');
            $yearPoints = $series->filter(fn ($p, $ym) => str_starts_with((string) $ym, $year.'-'));
            if ($yearPoints->isNotEmpty()) {
                $startValue = (float) ($series[$startKey]['value'] ?? 0);
                $endValue = (float) ($series[$endKey]['value'] ?? $yearPoints->last()['value']);
                $gain = round($endValue - $startValue - ($bought - $sold), 2);
            }

            $best = $user->investments()->with('lots')->get()
                ->filter(fn (Investment $i) => $i->lots->isNotEmpty())
                ->map(function (Investment $i) use ($startKey, $endKey, $year, $lots, $value) {
                    $s = collect($this->portfolio->investmentSeries($i, 'month')['series'])->keyBy('ym');
                    $inYear = $s->filter(fn ($p, $ym) => str_starts_with((string) $ym, $year.'-'));
                    if ($inYear->isEmpty()) {
                        return null;
                    }
                    $own = $lots->where('investment_id', $i->id);
                    $net = (float) $own->where('type', 'buy')->sum($value) - (float) $own->where('type', 'sell')->sum($value);
                    $from = (float) ($s[$startKey]['value'] ?? 0);
                    $to = (float) ($s[$endKey]['value'] ?? $inYear->last()['value']);
                    $g = $to - $from - $net;
                    $base = $from + max($net, 0);

                    return [
                        'ticker' => $i->ticker,
                        'name' => $i->name,
                        'color' => $i->color,
                        'gain' => round($g, 2),
                        'pct' => $base > 0 ? round($g / $base * 100, 1) : null,
                    ];
                })
                ->filter()
                ->sortByDesc('gain')
                ->first();
        } catch (Throwable $e) {
            Log::warning('Wrapped: história portfólia sa nenačítala', ['error' => $e->getMessage()]);
        }

        if ($bought == 0.0 && $sold == 0.0 && $endValue === null) {
            return null;
        }

        return [
            'bought' => $bought,
            'sold' => $sold,
            'investedPct' => $income > 0 ? round($bought / $income * 100, 1) : null,
            'startValue' => $startValue === null ? null : round($startValue, 2),
            'endValue' => $endValue === null ? null : round($endValue, 2),
            'gain' => $gain,
            'gainPct' => $gain !== null && ($startValue + max($bought - $sold, 0)) > 0
                ? round($gain / ($startValue + max($bought - $sold, 0)) * 100, 1) : null,
            'best' => $best,
        ];
    }

    /** @return array<string, mixed>|null */
    protected function netWorthChange(User $user, int $year): ?array
    {
        try {
            $series = collect($this->netWorth->monthlySeries($user, null))->keyBy('ym');
        } catch (Throwable $e) {
            Log::warning('Wrapped: imanie sa nenačítalo', ['error' => $e->getMessage()]);

            return null;
        }

        $inYear = $series->filter(fn ($p, $ym) => str_starts_with((string) $ym, $year.'-'));
        if ($inYear->isEmpty()) {
            return null;
        }
        $startPoint = $series->get(($year - 1).'-12');
        $endPoint = $series->get($year.'-12') ?? $inYear->last();

        $newDebt = (float) $user->loans()->where('kind', 'owe')->whereYear('started_at', $year)->sum('principal');
        $debtStart = (float) ($startPoint['debt'] ?? 0);
        $debtEnd = (float) $endPoint['debt'];

        return [
            'start' => $startPoint ? round($startPoint['value'], 2) : null,
            'end' => round($endPoint['value'], 2),
            'change' => $startPoint ? round($endPoint['value'] - $startPoint['value'], 2) : null,
            'debtRepaid' => round(max(0, $debtStart + $newDebt - $debtEnd), 2),
            'debtEnd' => round($debtEnd, 2),
            'newDebt' => round($newDebt, 2),
        ];
    }

    /**
     * Osobnosť roka podľa jednoduchých pravidiel — prvé, ktoré sedí.
     *
     * @param  array<string, mixed>  $d
     * @return array{key: string, title: string, emoji: string, reason: string}
     */
    public function persona(array $d): array
    {
        $t = $d['totals'];
        $rate = $t['savingsRate'];
        $investedPct = $d['investments']['investedPct'] ?? 0;
        $eventsShare = $t['expense'] > 0 ? $t['events'] / $t['expense'] * 100 : 0;
        $top = $d['categories']['top'][0] ?? null;
        $noSpendShare = $d['days']['tracked'] > 0 ? $d['days']['noSpend'] / $d['days']['tracked'] * 100 : 0;
        $pct = fn (float $n) => number_format($n, 0, ',', ' ').' %';

        $rules = [
            [$rate >= 40, 'sporitel', 'Majster sporenia', '🏆', 'Odložil si '.$pct($rate).' z toho, čo si zarobil.'],
            [$investedPct >= 15, 'investor', 'Investor', '📈', 'Do investícií išlo '.$pct($investedPct).' príjmu.'],
            [$eventsShare >= 20, 'cestovatel', 'Cestovateľ', '✈️', 'Na udalosti a výlety išlo '.$pct($eventsShare).' výdavkov.'],
            [$top && preg_match('/jedl|reštaur|potrav|gastro|káv/iu', $top['name']), 'gurman', 'Gurmán', '🍽️', 'Najviac peňazí išlo na „'.($top['name'] ?? '').'".'],
            [$noSpendShare >= 40, 'minimalista', 'Minimalista', '🧘', 'Až '.$pct($noSpendShare).' dní si neminul ani cent.'],
            [$rate >= 15, 'rozvazny', 'Rozvážny', '🧭', 'Míňal si s rozumom a odložil '.$pct($rate).'.'],
            [$rate < 0, 'pozitivny', 'Užívateľ života', '🎉', 'Minul si viac, než si zarobil — rok si si užil.'],
        ];

        foreach ($rules as [$ok, $key, $title, $emoji, $reason]) {
            if ($ok) {
                return compact('key', 'title', 'emoji', 'reason');
            }
        }

        return ['key' => 'vyvazeny', 'title' => 'Vyvážený', 'emoji' => '⚖️', 'reason' => 'Príjmy a výdavky si držal v rovnováhe.'];
    }
}
