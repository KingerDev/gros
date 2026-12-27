<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Support\DefaultCategories;
use App\Support\Period;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AnalyticsService
{
    public function __construct(protected ExpenseClassifier $classifier) {}

    /** Základné súčty za obdobie (bez prevodov). Výdavky sú čisté — po odrátaní vrátení. */
    public function summary(User $user, Period $period): array
    {
        // presuny do portfólia nie sú spotreba — do výdavkov ani do miery úspor nepatria
        $rows = $period->apply($this->classifier->excludeSavings(
            $user->transactions()->analyzed()->where('type', '!=', 'transfer'), $user
        ))->get(['id', 'split_id', 'type', 'amount', 'refunded_amount', 'event_id']);
        $income = (float) $rows->where('type', 'income')->sum('amount');
        $expense = (float) $rows->where('type', 'expense')->sum('net_amount');

        return [
            'income' => $income,
            'expense' => $expense,
            // z toho výdavky z udalostí (dovolenka…) — sú v `expense`, len nie bežné
            'events' => (float) $rows->where('type', 'expense')->whereNotNull('event_id')->sum('net_amount'),
            'net' => $income - $expense,
            'savingsRate' => $income > 0 ? round(($income - $expense) / $income * 100) : 0,
            'count' => $rows->unique(fn (Transaction $t) => $t->paymentId())->count(),
        ];
    }

    /**
     * Súčty podľa kategórie za obdobie a typ, zrolované do skupín — rovnako,
     * ako to počíta rozpočet na skupinu. Podkategórie sú v `children`, aby sa
     * dal rozklad rozbaliť.
     */
    public function byCategory(User $user, Period $period, string $type): Collection
    {
        $rows = $period->apply($this->classifier->excludeSavings(
            $user->transactions()->analyzed()->where('type', $type)->whereNotNull('category_id'), $user
        ))
            ->selectRaw('category_id, '.Transaction::netSum('amount').', count(*) as cnt')
            ->groupBy('category_id')
            ->orderByDesc('amount')
            ->get();

        $parentOf = $user->categories()->pluck('parent_id', 'id');

        $groups = [];
        foreach ($rows as $r) {
            $catId = (int) $r->category_id;
            $groupId = (int) ($parentOf[$catId] ?? $catId);
            $leaf = ['category_id' => $catId, 'amount' => (float) $r->amount, 'count' => (int) $r->cnt];

            $groups[$groupId] ??= ['category_id' => $groupId, 'amount' => 0.0, 'count' => 0, 'children' => []];
            $groups[$groupId]['amount'] += $leaf['amount'];
            $groups[$groupId]['count'] += $leaf['count'];
            $groups[$groupId]['children'][] = $leaf;
        }

        return collect($groups)
            ->map(function (array $g) {
                // Rozklad má zmysel len tam, kde je z čoho vyberať
                $onlySelf = count($g['children']) === 1 && $g['children'][0]['category_id'] === $g['category_id'];
                $g['children'] = $onlySelf ? [] : collect($g['children'])->sortByDesc('amount')->values()->all();
                $g['amount'] = round($g['amount'], 2);

                return $g;
            })
            ->sortByDesc('amount')
            ->values();
    }

    /** Príjmy/výdavky/netto po mesiacoch (posledných N mesiacov); `events` je časť výdavkov z udalostí. */
    public function monthlySeries(User $user, int $months = 24): Collection
    {
        $today = CarbonImmutable::today();
        $start = $today->startOfMonth()->subMonths($months - 1);

        // Výdavky sú tu hrubé (aj s vkladmi do portfólia), príjmy ale musia byť
        // skutočný zárobok — prijatá či vrátená pôžička príjem nie je.
        $rows = $this->classifier->excludeNonIncome($user->transactions()->analyzed(), $user)
            ->where('type', '!=', 'transfer')
            ->where('date', '>=', $start->toDateString())
            ->selectRaw(Transaction::yearMonth().' as ym, type, '.Transaction::netSum('amount'))
            ->groupBy('ym', 'type')
            ->get();

        $events = $user->transactions()->analyzed()
            ->where('type', 'expense')
            ->whereNotNull('event_id')
            ->where('date', '>=', $start->toDateString())
            ->selectRaw(Transaction::yearMonth().' as ym, '.Transaction::netSum('amount'))
            ->groupBy('ym')
            ->pluck('amount', 'ym');

        $out = collect();
        for ($i = 0; $i < $months; $i++) {
            $m = $start->addMonths($i);
            $ym = $m->format('Y-m');
            $income = (float) $rows->where('ym', $ym)->where('type', 'income')->sum('amount');
            $expense = (float) $rows->where('ym', $ym)->where('type', 'expense')->sum('amount');
            $out->push([
                'ym' => $ym,
                'label' => $this->shortMonth($m),
                'income' => $income,
                'expense' => $expense,
                'events' => (float) ($events[$ym] ?? 0),
                'net' => $income - $expense,
            ]);
        }

        return $out;
    }

    /**
     * Príjmy a výdavky posledných N mesiacov s rovnakou definíciou ako summary(),
     * aby stĺpec na prehľade sedel so súčtom za ten mesiac (monthlySeries() má
     * výdavky aj s vkladmi do portfólia). Pre starší zvolený mesiac sa okno
     * posúva o celé N-tice, aby stĺpce pri vyberaní mesiaca nemenili miesto.
     *
     * @return Collection<int, array{ym: string, label: string, income: float, expense: float, events: float, net: float}>
     */
    public function monthlyTotals(User $user, Period $period, int $months = 6): Collection
    {
        $end = CarbonImmutable::today()->startOfMonth();
        if ($period->key === 'month' && $period->from) {
            $back = ($end->year - $period->from->year) * 12 + $end->month - $period->from->month;
            // mesiac v budúcnosti (dopredu zapísané platby) je v okne posledný
            $end = $end->subMonths($back < 0 ? $back : intdiv($back, $months) * $months);
        }
        $start = $end->subMonths($months - 1);

        $rows = $this->classifier->excludeSavings($user->transactions()->analyzed()->where('type', '!=', 'transfer'), $user)
            ->where('date', '>=', $start->toDateString())
            ->where('date', '<', $end->addMonth()->toDateString())
            ->selectRaw(Transaction::yearMonth().' as ym, type, sum(amount) as gross, '.Transaction::netSum('net'))
            ->groupBy('ym', 'type')
            ->get();

        $events = $user->transactions()->analyzed()
            ->where('type', 'expense')
            ->whereNotNull('event_id')
            ->where('date', '>=', $start->toDateString())
            ->selectRaw(Transaction::yearMonth().' as ym, '.Transaction::netSum('amount'))
            ->groupBy('ym')
            ->pluck('amount', 'ym');

        return collect(range(0, $months - 1))->map(function (int $i) use ($start, $rows, $events) {
            $m = $start->addMonths($i);
            $of = fn (string $type) => $rows->first(fn ($r) => $r->ym === $m->format('Y-m') && $r->type === $type);

            $income = (float) ($of('income')?->gross ?? 0);
            $expense = (float) ($of('expense')?->net ?? 0);

            return [
                'ym' => $m->format('Y-m'),
                'label' => $this->shortMonth($m),
                'income' => $income,
                'expense' => $expense,
                'events' => (float) ($events[$m->format('Y-m')] ?? 0),
                'net' => $income - $expense,
            ];
        });
    }

    /**
     * Detail kategórie: mesačný vývoj (kontext okolo obdobia) a súčty
     * s transakciami za zvolené obdobie — tie isté čísla, aké ukazuje graf.
     * Pri skupine zahŕňa aj jej podkategórie, rovnako ako rozpočet na skupinu.
     */
    public function categoryDetail(User $user, int $categoryId, Period $period, int $months = 12): array
    {
        $catIds = collect([$categoryId])
            ->merge($user->categories()->where('parent_id', $categoryId)->pluck('id'))
            ->all();

        // Trend končí posledným mesiacom obdobia, aby zvolený mesiac bolo v grafe vidieť
        $anchor = ($period->to ?? CarbonImmutable::today())->startOfMonth();
        $start = $anchor->subMonths($months - 1);

        $rows = $user->transactions()->analyzed()
            ->whereIn('category_id', $catIds)
            ->where('date', '>=', $start->toDateString())
            ->where('date', '<=', $anchor->endOfMonth()->toDateString())
            ->selectRaw(Transaction::yearMonth().' as ym, '.Transaction::netSum('amount').', count(*) as cnt')
            ->groupBy('ym')
            ->get();

        $monthly = collect();
        for ($i = 0; $i < $months; $i++) {
            $m = $start->addMonths($i);
            $ym = $m->format('Y-m');
            $monthly->push([
                'label' => $this->shortMonth($m),
                'amount' => (float) ($rows->firstWhere('ym', $ym)->amount ?? 0),
                'current' => $period->from && $ym >= $period->from->format('Y-m') && $ym <= $anchor->format('Y-m'),
            ]);
        }

        $all = $period->apply($user->transactions()->analyzed()->whereIn('category_id', $catIds))
            ->get(['id', 'category_id', 'amount', 'refunded_amount', 'note', 'split_note', 'date', 'type']);

        $top = $all->sortByDesc('net_amount')->values()->take(50)->map(fn ($t) => [
            'id' => $t->id,
            'category_id' => $t->category_id,
            'amount' => $t->net_amount,
            'note' => $t->label(),
            'date' => $t->date->toDateString(),
        ])->values();

        return [
            'monthly' => $monthly,
            'top' => $top,
            'total' => (float) $all->sum('net_amount'),
            'count' => $all->count(),
            'avg' => $all->count() ? (float) $all->avg('net_amount') : 0,
            'periodLabel' => $period->label,
            'truncated' => $all->count() > $top->count(),
            'isGroup' => count($catIds) > 1,
        ];
    }

    /** Top obchodníci/miesta z poznámok (výdavky) za obdobie. */
    public function topMerchants(User $user, Period $period, int $limit = 12): Collection
    {
        return $period->apply($this->spending($user)->whereNotNull('note')->where('note', '!=', ''))
            ->selectRaw('TRIM(note) as merchant, '.Transaction::netSum('amount').', '.Transaction::paymentCount())
            ->groupBy('merchant')
            ->orderByDesc('amount')
            ->limit($limit)
            ->get()
            ->map(fn ($r) => ['merchant' => $r->merchant, 'amount' => (float) $r->amount, 'count' => (int) $r->cnt]);
    }

    /**
     * „V kocke" — uzavretý súhrn odvodený od zvoleného obdobia, porovnaný
     * s obdobím pred ním. Vracia null, ak v ňom nie sú žiadne transakcie.
     */
    public function periodReport(User $user, Period $period): ?array
    {
        [$heading, $target] = $this->reportTarget($period);

        $cur = $this->rangeTotals($user, $target);
        if ($cur['count'] === 0) {
            return null;
        }
        $before = ($prev = $target->previous()) ? $this->rangeTotals($user, $prev) : null;

        $top = $target->apply($this->spending($user)->whereNotNull('category_id'))
            ->selectRaw('category_id, '.Transaction::netSum('amount'))
            ->groupBy('category_id')->orderByDesc('amount')->first();

        $big = $this->biggestPayment($target->apply($this->spending($user)));

        $pct = fn (float $now, ?float $base) => $base !== null && $base > 0 ? round(($now - $base) / $base * 100, 1) : null;

        return [
            // Pri kĺzavých rozsahoch je obdobie už v nadpise („Posledných 30 dní v kocke")
            'title' => $heading.($target->key === '30d' ? '' : ' · '.$target->label),
            'prevLabel' => $prev?->label,
            'income' => $cur['income'],
            'expense' => $cur['expense'],
            'net' => $cur['net'],
            'rate' => $cur['rate'],
            'count' => $cur['count'],
            'incomeDeltaPct' => $pct($cur['income'], $before['income'] ?? null),
            'expenseDeltaPct' => $pct($cur['expense'], $before['expense'] ?? null),
            'topCategory' => $top ? ['category_id' => (int) $top->category_id, 'amount' => (float) $top->amount] : null,
            'biggestExpense' => $big ? [
                'note' => $big->note,
                'category_id' => $big->category_id,
                'amount' => $big->net_amount,
                'date' => $big->date->toDateString(),
            ] : null,
        ];
    }

    /**
     * Ktoré obdobie sa má zhrnúť podľa zvoleného filtra. Pri mesiaci a roku sa
     * ukazuje to predchádzajúce — bežiace obdobie je neúplné a porovnanie by
     * klamalo. Kĺzavé rozsahy (30 dní, vlastný) sú už uzavreté, tie berieme tak, ako sú.
     *
     * @return array{0: string, 1: Period}
     */
    protected function reportTarget(Period $period): array
    {
        return match ($period->key) {
            'month' => [__('gros.server.report_month'), $period->previous() ?? $this->lastClosedMonth()],
            'year' => [__('gros.server.report_year'), $period->previous() ?? $this->lastClosedMonth()],
            '30d' => [__('gros.server.report_30d'), $period],
            'custom' => [__('gros.server.report_custom'), $period],
            default => [__('gros.server.report_month'), $this->lastClosedMonth()],
        };
    }

    /** Posledný ukončený mesiac — záloha pre „Celé obdobie", kde niet čo posunúť. */
    protected function lastClosedMonth(): Period
    {
        $m = CarbonImmutable::today()->subMonthsNoOverflow(1)->startOfMonth();

        return new Period('month', $m, $m->endOfMonth(), Period::monthLabel($m), $m->format('Y-m'));
    }

    /**
     * Najväčšia platba spomedzi vybraných výdavkov. Rozdelená platba sa berie
     * celá, inak by veľký nákup prehral s menším len preto, že má viac častí.
     */
    public function biggestPayment($query): ?Transaction
    {
        $top = $query->clone()
            ->selectRaw(Transaction::PAYMENT.' as payment, '.Transaction::netSum('total'))
            ->groupBy('payment')
            ->orderByDesc('total')
            ->toBase()
            ->first();

        return $top ? Transaction::payments($query->where(DB::raw(Transaction::PAYMENT), $top->payment)->get())->first() : null;
    }

    /** Výdavky bez vkladov do portfólia — tá istá definícia, akú má summary(). */
    protected function spending(User $user)
    {
        return $this->classifier->excludeSavings($user->transactions()->analyzed()->where('type', 'expense'), $user);
    }

    /** @return array{income: float, expense: float, net: float, rate: int, count: int} */
    protected function rangeTotals(User $user, Period $period, bool $routineOnly = false): array
    {
        $query = $this->classifier->excludeSavings($user->transactions()->analyzed()->where('type', '!=', 'transfer'), $user);
        if ($routineOnly) {
            $query->routine();
        }

        $rows = $period->apply($query)->get(['id', 'split_id', 'type', 'amount', 'refunded_amount']);

        $income = (float) $rows->where('type', 'income')->sum('amount');
        $expense = (float) $rows->where('type', 'expense')->sum('net_amount');

        return [
            'income' => $income,
            'expense' => $expense,
            'net' => $income - $expense,
            'rate' => $income > 0 ? (int) round(($income - $expense) / $income * 100) : 0,
            'count' => $rows->unique(fn (Transaction $t) => $t->paymentId())->count(),
        ];
    }

    /**
     * Fixné vs. voľné výdavky po mesiacoch. Za fixné považujeme:
     *  a) splátky úverov/lízingov a predplatné — tie appka generuje sama,
     *     takže o ich záväznosti vieme naisto už od prvej splátky; splátka
     *     zapísaná rukou sa spozná podľa kategórie úveru a presnej výšky;
     *  b) ručne zapísané platby s rovnakou poznámkou, ktoré chodia raz do
     *     mesiaca v podobnej sume aspoň 3 mesiace — nájom, energie a podobne.
     *     Samotná poznámka nestačí: obchod, kam chodíš nakupovať, ani liečba
     *     zaplatená na tri rôzne veľké splátky nie sú záväzok.
     */
    public function fixedVsVariable(User $user, int $months = 12): array
    {
        $today = CarbonImmutable::today();
        $start = $today->startOfMonth()->subMonths($months - 1);

        $variable = $this->classifier->excludeLoanPayments($this->spending($user), $user)
            ->where('date', '>=', $start->toDateString())
            ->pluck('id')->flip();
        $rows = $this->spending($user)
            ->where('date', '>=', $start->toDateString())
            ->get(['id', 'split_id', 'amount', 'refunded_amount', 'note', 'date', 'source'])
            // časti rozdelenej platby sú spolu jedna platba, len splátka úveru v nej ostáva zvlášť
            ->groupBy(fn ($t) => $t->paymentId().($variable->has($t->id) ? '' : '-loan'))
            ->map(fn ($parts) => Transaction::payments($parts)->first()->setAttribute('id', $parts->first()->id))
            ->values()
            ->map(fn ($t) => [
                'ym' => $t->date->format('Y-m'),
                'key' => mb_strtolower(trim((string) $t->note)),
                'amount' => $t->net_amount,
                'committed' => $t->source === 'subscription' || ! $variable->has($t->id),
            ]);

        // poznámka → obvyklá suma
        $similar = fn ($r, float $usual) => abs($r['amount'] - $usual) <= $usual * 0.25;
        $recurring = $rows->filter(fn ($r) => $r['key'] !== '' && ! $r['committed'] && $r['amount'] > 0)
            ->groupBy('key')
            // jedna platba navyše je ešte v poriadku (nájom zaplatený dopredu)
            ->filter(fn ($g) => $g->count() <= $g->pluck('ym')->unique()->count() + 1)
            ->map(fn ($g) => $this->classifier->median($g->pluck('amount')->map(fn ($a) => (float) $a)->all()))
            ->filter(fn ($usual, $key) => $rows->filter(fn ($r) => $r['key'] === (string) $key && $similar($r, $usual))
                ->pluck('ym')->unique()->count() >= 3)
            ->all();

        $isFixed = fn ($r) => $r['committed'] || (isset($recurring[$r['key']]) && $similar($r, $recurring[$r['key']]));

        $series = [];
        for ($i = 0; $i < $months; $i++) {
            $m = $start->addMonths($i);
            $ym = $m->format('Y-m');
            $monthRows = $rows->where('ym', $ym);
            $total = (float) $monthRows->sum('amount');
            $fixed = (float) $monthRows->filter($isFixed)->sum('amount');
            $series[] = [
                'ym' => $ym,
                'label' => $this->shortMonth($m),
                'fixed' => round($fixed, 2),
                'variable' => round($total - $fixed, 2),
                'share' => $total > 0 ? (int) round($fixed / $total * 100) : 0,
            ];
        }

        return ['series' => $series, 'recurringCount' => count($recurring)];
    }

    /**
     * Automatické postrehy o zvolenom období. Label je pred textom oddelený „·",
     * lebo skloňovať sa dá „August 2026" aj „Posledných 30 dní" len ťažko.
     */
    public function insights(User $user, Period $period): array
    {
        $out = [];
        $cur = $this->rangeTotals($user, $period);
        if ($cur['count'] === 0) {
            return $out;
        }

        $label = $period->label;

        // Udalosti (dovolenka…) v období: pomenujú sa zvlášť a porovnanie
        // s priemerom beží bez nich — inak by každý mesiac s dovolenkou
        // hlásil „míňaš viac než zvyčajne", hoci bežné míňanie sa nezmenilo.
        $events = $period->apply($user->transactions()->analyzed()->where('type', 'expense')->whereNotNull('event_id'))
            ->with('event:id,name')
            ->get(['event_id', 'amount', 'refunded_amount'])
            ->groupBy('event_id');
        $hasEvents = $events->isNotEmpty();

        foreach ($events as $rows) {
            $out[] = [
                'tone' => 'info',
                'text' => __('gros.insights.event', ['label' => $label, 'name' => $rows->first()->event->name, 'amount' => $this->eur($rows->sum('net_amount'))]),
            ];
        }

        // Priemer bežných výdavkov za tri predchádzajúce obdobia. Z bežiaceho
        // obdobia prešla len časť, preto sa aj z predošlých berú len rovnaké dni —
        // inak by každý rozbehnutý mesiac vyzeral ako úspora.
        $running = $period->running() && CarbonImmutable::today()->lt($period->to->startOfDay());
        $routine = $this->rangeTotals($user, $period->soFar(), routineOnly: true)['expense'];
        $before = [];
        $p = $period;
        while (count($before) < 3 && ($p = $p->previous())) {
            $before[] = $this->rangeTotals($user, $period->sameDaysOf($p), routineOnly: true)['expense'];
        }
        $avg = $before ? array_sum($before) / count($before) : 0;
        // za pár dní je rozdiel len náhoda, kedy prišiel nájom
        $tooSoon = $running && $period->from->diffInDays(CarbonImmutable::today()) < Period::SETTLED_UNTIL_DAY;

        if ($avg > 0 && $routine > 0 && ! $tooSoon) {
            $diff = ($routine - $avg) / $avg * 100;
            if (abs($diff) >= 10) {
                $out[] = [
                    'tone' => $diff > 0 ? 'warn' : 'good',
                    'text' => __('gros.insights.'.($diff > 0 ? 'more' : 'less').($running ? '_so_far' : ''), [
                        'label' => $label,
                        'scope' => $hasEvents ? __('gros.insights.without_events') : '',
                        'pct' => round(abs($diff)),
                    ]),
                ];
            }
        }

        // Splátka by najväčšou kategóriou aj výdavkom bola skoro každý mesiac
        $chosen = fn () => $period->apply($this->classifier->excludeLoanPayments($this->spending($user), $user));
        $scope = $user->loans()->where('kind', 'owe')->exists() ? __('gros.insights.without_loans') : '';

        // Najväčšia kategória obdobia
        $catRow = $chosen()->whereNotNull('category_id')
            ->selectRaw('category_id, '.Transaction::netSum('a'))->groupBy('category_id')->orderByDesc('a')->first();
        if ($catRow && ($cat = Category::find($catRow->category_id))) {
            $out[] = ['tone' => 'info', 'text' => __('gros.insights.top_category', ['label' => $label, 'scope' => $scope, 'name' => DefaultCategories::displayName($cat->name, app()->getLocale()), 'amount' => $this->eur($catRow->a)])];
        }

        // Najväčší jednotlivý výdavok obdobia
        $big = $this->biggestPayment($chosen());
        if ($big) {
            $title = $big->note ?: ($big->category ? DefaultCategories::displayName($big->category->name, app()->getLocale()) : __('gros.insights.expense'));
            $out[] = ['tone' => 'info', 'text' => __('gros.insights.biggest', ['label' => $label, 'scope' => $scope, 'name' => $title, 'amount' => $this->eur($big->net_amount)])];
        }

        if ($cur['income'] > 0) {
            $out[] = [
                'tone' => $cur['rate'] >= 0 ? 'good' : 'warn',
                'text' => __('gros.insights.rate', ['label' => $label, 'rate' => $cur['rate']]),
            ];
        }

        return $out;
    }

    protected function shortMonth(CarbonImmutable $d): string
    {
        return __('gros.months_short')[$d->month].' '.substr((string) $d->year, 2);
    }

    protected function eur(float $n): string
    {
        return app()->getLocale() === 'sk'
            ? number_format($n, 2, ',', ' ').' €'
            : '€'.number_format($n, 2, '.', ',');
    }

    /** Najstaršia a najnovšia transakcia (na medze prepínača období). */
    public function dataRange(User $user): array
    {
        return [
            'min' => $user->transactions()->min('date'),
            'max' => $user->transactions()->max('date'),
        ];
    }
}
