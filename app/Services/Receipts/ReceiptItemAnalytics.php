<?php

namespace App\Services\Receipts;

use App\Models\ReceiptItem;
use App\Models\Transaction;
use App\Models\User;
use App\Services\ExpenseClassifier;
use App\Support\Period;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Čo kupujem: položky z bločkov a faktúr — podľa skupín, kategórií, obchodov,
 * v čase, a detail jednej položky (história, cena, frekvencia).
 *
 * Obdobie sa berie z dátumu transakcie (rovnako ako všade inde), nie z času
 * na doklade. Transakcie vylúčené z analýzy sa nerátajú; zálohy za obaly sú
 * vedené zvlášť, lebo to nie sú minuté peniaze. Kusy označené ako vrátené
 * sa z útraty aj z množstva odrátajú.
 *
 * Všetko sa počíta v PHP nad jedným načítaním riadkov používateľa — je ich
 * rádovo tisíce a výpočty (prvá/posledná cena, intervaly) sa v SQL, ktoré má
 * bežať na MySQL aj SQLite, píšu zle.
 */
class ReceiptItemAnalytics
{
    protected const CUSTOM_GROUP = 'Vlastné';

    protected const LEGACY_GROUP = 'Staršie zaradenie';

    protected const NO_MERCHANT = 'Neznámy obchod';

    /** Farby skupín v poradí, v akom idú v config/receipts.php (+ vlastné a staršie). */
    protected const COLORS = [
        '#e8544e', '#f08c3a', '#3b8fe0', '#d9534f', '#8a8c9a', '#2bb3a3', '#e05a9b', '#f2b23e', '#8d6e4c',
        '#7a4fd6', '#4c8dff', '#6b8e23', '#20a4c9', '#5c6bc0', '#2ba35a', '#c77dba', '#9a9cab', '#b08d57', '#b0b2bd',
    ];

    public function __construct(protected ItemCategories $categories, protected ExpenseClassifier $classifier) {}

    /** @return array<string, mixed> */
    public function report(User $user, Period $period): array
    {
        $all = $this->rows($user);
        $previous = $period->comparable();

        $current = $all->filter(fn (array $r) => $this->within($r, $period))->values();
        $before = $previous ? $all->filter(fn (array $r) => $this->within($r, $previous))->values() : collect();

        $goods = $current->where('kind', ReceiptItem::KIND_ITEM)->where('kept_quantity', '>', 0);
        $spentRows = $current->where('kind', '!=', ReceiptItem::KIND_DEPOSIT);

        $byCategory = $this->sumBy($goods, 'category');
        $byCategoryBefore = $this->sumBy($before->where('kind', ReceiptItem::KIND_ITEM), 'category');

        $categories = collect(array_unique([...array_keys($byCategory), ...array_keys($byCategoryBefore)]))
            ->map(fn (string $key) => [
                'key' => $key,
                'spent' => $byCategory[$key] ?? 0.0,
                'previous' => $previous ? ($byCategoryBefore[$key] ?? 0.0) : null,
            ])
            ->sortByDesc('spent')
            ->values();

        $discounts = round($goods->sum('kept_discount') + abs($current->where('kind', ReceiptItem::KIND_DISCOUNT)->sum('kept_total')), 2);
        $goodsSpent = $goods->sum('kept_total');

        return [
            'items' => $this->items($goods),
            'categories' => $categories,
            'groups' => $this->groups($user, $categories),
            'previousLabel' => $previous?->label,
            'totals' => [
                'receipts' => $current->pluck('receipt_id')->unique()->count(),
                'spent' => round($spentRows->sum('kept_total'), 2),
                'deposits' => round($current->where('kind', ReceiptItem::KIND_DEPOSIT)->sum('kept_total'), 2),
                'discounts' => $discounts,
                // aká časť útraty bola za tovar v akcii
                'promoSharePct' => $goodsSpent > 0 ? round($goods->where('kept_discount', '>', 0)->sum('kept_total') / $goodsSpent * 100, 1) : 0.0,
            ],
            'coverage' => $this->coverage($user, $period),
            'merchants' => $this->merchants($spentRows),
            'monthly' => $this->monthly($all->where('kind', '!=', ReceiptItem::KIND_DEPOSIT), $period),
            'prices' => $this->prices($all),
            'fresh' => $period->from ? $this->fresh($all, $goods) : [],
            'stopped' => $this->stopped($all),
        ];
    }

    /**
     * Detail jednej položky za celú históriu; null, keď ju používateľ nemá.
     *
     * @return array<string, mixed>|null
     */
    public function detail(User $user, string $name): ?array
    {
        $rows = $this->rows($user)->where('kind', ReceiptItem::KIND_ITEM)->where('name', $name)->values();
        if ($rows->isEmpty()) {
            return null;
        }

        $kept = $rows->where('kept_quantity', '>', 0)->values();
        $dates = $kept->pluck('date')->unique()->sort()->values();
        $spent = round($kept->sum('kept_total'), 2);
        $quantity = round($kept->sum('kept_quantity'), 3);

        $interval = $this->averageInterval($dates);

        // Ročný odhad: útrata rozložená na dobu, ktorú nákupy pokryli (rozpätie + jeden interval
        // na posledný nákup). Až od troch nákupov za aspoň dva týždne — inak je to hádanie.
        $yearly = null;
        if ($interval !== null && $dates->count() >= 3) {
            $span = CarbonImmutable::parse($dates->first())->diffInDays(CarbonImmutable::parse($dates->last()));
            if ($span >= 14) {
                $yearly = round($spent / ($span + $interval) * 365, 2);
            }
        }

        $latest = $rows->last();
        $change = $this->priceChange($rows);
        $changeByMerchant = collect($change['merchants'] ?? [])->keyBy('merchant');

        return [
            'name' => $name,
            'category' => $latest['category'],
            'unit' => $latest['unit'],
            'purchases' => $dates->count(),
            'quantity' => $quantity,
            'spent' => $spent,
            'averagePrice' => $quantity > 0 ? round($spent / $quantity, 2) : null,
            'firstDate' => $dates->first(),
            'lastDate' => $dates->last(),
            'intervalDays' => $interval,
            'yearly' => $yearly,
            // zmena bežnej ceny v rámci toho istého obchodu; null, keď sa nedá porovnať
            'priceChangePct' => $change['changePct'] ?? null,
            // bežná cena za jednotku (pred zľavou) pri každom nákupe
            'prices' => $kept->where('unit_price', '>', 0)
                ->map(fn (array $r) => [
                    'date' => $r['date'],
                    'merchant' => $r['merchant'] ?? self::NO_MERCHANT,
                    'value' => $r['unit_price'],
                    'paid' => round($r['kept_total'] / $r['kept_quantity'], 2),
                ])
                ->values(),
            'merchants' => $kept->groupBy(fn (array $r) => $r['merchant'] ?? self::NO_MERCHANT)
                ->map(fn (Collection $g, string $merchant) => [
                    'merchant' => $merchant,
                    'purchases' => $g->pluck('date')->unique()->count(),
                    'averagePrice' => round($g->sum('kept_total') / max($g->sum('kept_quantity'), 0.001), 2),
                    'lowestPrice' => round($g->min(fn (array $r) => $r['kept_total'] / $r['kept_quantity']), 2),
                    'changePct' => $changeByMerchant[$merchant]['changePct'] ?? null,
                ])
                ->sortBy('averagePrice')
                ->values(),
            'monthly' => $this->monthly($kept, null),
            'history' => $rows->reverse()->take(60)->map(fn (array $r) => [
                'date' => $r['date'],
                'merchant' => $r['merchant'],
                'quantity' => $r['quantity'],
                'returned' => $r['returned_quantity'],
                'unit' => $r['unit'],
                'unit_price' => $r['unit_price'],
                'discount' => $r['discount'],
                'total' => $r['kept_total'],
                'transaction_id' => $r['transaction_id'],
                // doklad, z ktorého nákup je — otvára sa cez ReceiptController@file
                'receipt_id' => $r['receipt_id'],
                'is_image' => $r['is_image'],
            ])->values(),
        ];
    }

    /**
     * Všetky riadky dokladov používateľa, ktoré vstupujú do analýzy, od najstaršieho.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function rows(User $user): Collection
    {
        return DB::table('receipt_items')
            ->join('receipts', 'receipts.id', '=', 'receipt_items.receipt_id')
            ->join('transactions', 'transactions.id', '=', 'receipts.transaction_id')
            ->where('receipts.user_id', $user->id)
            ->where('receipts.status', '<>', 'failed')
            ->where('transactions.excluded_from_analytics', false)
            ->orderBy('transactions.date')
            ->orderBy('receipt_items.id')
            ->get([
                'receipt_items.receipt_id', 'receipt_items.name', 'receipt_items.category', 'receipt_items.kind',
                'receipt_items.quantity', 'receipt_items.returned_quantity', 'receipt_items.unit',
                'receipt_items.unit_price', 'receipt_items.discount', 'receipt_items.total',
                'receipts.merchant', 'receipts.transaction_id', 'receipts.file_path', 'transactions.date',
                'receipt_items.transaction_id as part_id',
            ])
            ->map(function (object $r) {
                $quantity = (float) $r->quantity;
                $returned = min((float) $r->returned_quantity, max($quantity, 0));
                // podiel, ktorý po vrátení ostal; riadok bez množstva (zľava na nákup) ostáva celý
                $share = $quantity > 0 ? ($quantity - $returned) / $quantity : 1.0;

                return [
                    'receipt_id' => (int) $r->receipt_id,
                    'transaction_id' => (int) $r->transaction_id,
                    // časť rozdelenej platby, do ktorej položka patrí
                    'part_id' => $r->part_id === null ? null : (int) $r->part_id,
                    // fotky sa ukladajú ako JPEG, všetko ostatné je PDF (Receipt::isImage)
                    'is_image' => str_ends_with((string) $r->file_path, '.jpg'),
                    'name' => $r->name,
                    'category' => $r->category,
                    'kind' => $r->kind,
                    'unit' => $r->unit,
                    'merchant' => $r->merchant,
                    'date' => substr((string) $r->date, 0, 10),
                    'quantity' => $quantity,
                    'returned_quantity' => $returned,
                    'unit_price' => (float) $r->unit_price,
                    'discount' => (float) $r->discount,
                    'kept_quantity' => $quantity > 0 ? $quantity - $returned : 0.0,
                    'kept_total' => (float) $r->total * $share,
                    'kept_discount' => (float) $r->discount * $share,
                ];
            });
    }

    /** @param  array<string, mixed>  $row */
    protected function within(array $row, Period $period): bool
    {
        return (! $period->from || $row['date'] >= $period->from->toDateString())
            && (! $period->to || $row['date'] <= $period->to->toDateString());
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<string, float>
     */
    protected function sumBy(Collection $rows, string $key): array
    {
        return $rows->groupBy($key)->map(fn (Collection $g) => round($g->sum('kept_total'), 2))->all();
    }

    /**
     * Rebríček položiek obdobia.
     *
     * @param  Collection<int, array<string, mixed>>  $goods
     * @return Collection<int, array<string, mixed>>
     */
    protected function items(Collection $goods): Collection
    {
        return $goods->groupBy(fn (array $r) => $r['name']."\n".$r['category'])
            ->map(function (Collection $g) {
                $quantity = $g->sum('kept_quantity');
                $spent = $g->sum('kept_total');

                return [
                    'name' => $g->first()['name'],
                    'category' => $g->first()['category'],
                    'spent' => round($spent, 2),
                    'purchases' => $g->pluck('receipt_id')->unique()->count(),
                    'quantity' => round($quantity, 3),
                    'unit' => $g->pluck('unit')->filter()->last(),
                    'averagePrice' => $quantity > 0 ? round($spent / $quantity, 2) : null,
                    'discount' => round($g->sum('kept_discount'), 2),
                ];
            })
            ->sortByDesc('spent')
            ->take(300)
            ->values();
    }

    /**
     * Kategórie zložené do skupín (Potraviny, Nápoje…) na rozklik.
     *
     * @param  Collection<int, array{key: string, spent: float, previous: ?float}>  $categories
     * @return list<array<string, mixed>>
     */
    protected function groups(User $user, Collection $categories): array
    {
        $labels = $this->categories->labels($user->id);

        $groupOf = [];
        $order = [];
        foreach (config('receipts.groups') as $group => $keys) {
            $order[] = $group;
            foreach (array_keys($keys) as $key) {
                $groupOf[$key] = $group;
            }
        }
        foreach (array_keys(config('receipts.legacy')) as $key) {
            $groupOf[$key] = self::LEGACY_GROUP;
        }
        $order = [...$order, self::CUSTOM_GROUP, self::LEGACY_GROUP];

        return $categories
            ->groupBy(fn (array $c) => $groupOf[$c['key']] ?? self::CUSTOM_GROUP)
            ->map(function (Collection $g, string $label) use ($labels, $order) {
                $position = array_search($label, $order, true);

                return [
                    'label' => $label,
                    'color' => self::COLORS[$position === false ? count(self::COLORS) - 1 : $position % count(self::COLORS)],
                    'spent' => round($g->sum('spent'), 2),
                    'previous' => $g->first()['previous'] === null ? null : round($g->sum('previous'), 2),
                    'categories' => $g->map(fn (array $c) => $c + ['label' => $labels[$c['key']] ?? $c['key']])->sortByDesc('spent')->values()->all(),
                ];
            })
            ->sortByDesc('spent')
            ->values()
            ->all();
    }

    /**
     * Aká časť výdavkov obdobia má priložený doklad — nakoľko sú čísla na stránke úplné.
     * Presuny do úspor a investícií nie sú nákupy, doklad k nim nikto nemá.
     *
     * @return array{transactions: int, withReceipt: int, amount: float, amountWithReceipt: float}
     */
    protected function coverage(User $user, Period $period): array
    {
        $withReceipt = fn ($q) => $q->where('status', '<>', 'failed');
        // doklad drží prvá časť rozdelenej platby, platí pre všetky
        $hasReceipt = fn ($q) => $q->whereHas('receipt', $withReceipt)
            ->orWhereIn('transactions.split_id', $user->receipts()->where('status', '<>', 'failed')->whereNotNull('transaction_id')->select('transaction_id'));
        $receiptless = $this->classifier->receiptlessCategoryIds($user);
        // výdavky, pri ktorých sa doklad čaká; lízing či vklad do portfólia sa
        // ráta, len keď k nemu doklad výnimočne je
        $expenses = fn () => $period->apply(
            $user->transactions()->analyzed()->where('type', 'expense')->where(fn ($q) => $q
                ->whereNull('category_id')
                ->orWhereNotIn('category_id', $receiptless)
                ->orWhere($hasReceipt)),
            'transactions.date',
        );
        $covered = fn () => $expenses()->where($hasReceipt);
        $payments = fn ($query) => (int) $query->selectRaw(Transaction::paymentCount())->value('cnt');

        return [
            'transactions' => $payments($expenses()),
            'withReceipt' => $payments($covered()),
            'amount' => round((float) $expenses()->sum(Transaction::netExpression()), 2),
            'amountWithReceipt' => round((float) $covered()->sum(Transaction::netExpression()), 2),
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return list<array{merchant: string, spent: float, receipts: int}>
     */
    protected function merchants(Collection $rows): array
    {
        return $rows->groupBy(fn (array $r) => $r['merchant'] ?? self::NO_MERCHANT)
            ->map(fn (Collection $g, string $merchant) => [
                'merchant' => $merchant,
                'spent' => round($g->sum('kept_total'), 2),
                'receipts' => $g->pluck('receipt_id')->unique()->count(),
            ])
            ->sortByDesc('spent')
            ->take(12)
            ->values()
            ->all();
    }

    /**
     * Útrata po mesiacoch — posledných 12 mesiacov končiacich mesiacom, kde končí obdobie.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return list<array{month: string, label: string, spent: float, current: bool}>
     */
    protected function monthly(Collection $rows, ?Period $period): array
    {
        $today = CarbonImmutable::today();
        $end = ($period?->to && $period->to->lt($today) ? $period->to : $today)->startOfMonth();

        $byMonth = $rows->groupBy(fn (array $r) => substr($r['date'], 0, 7))->map(fn (Collection $g) => round($g->sum('kept_total'), 2));

        $months = [];
        for ($i = 11; $i >= 0; $i--) {
            $month = $end->subMonthsNoOverflow($i);
            $key = $month->format('Y-m');
            $months[] = [
                'month' => $key,
                'label' => __('gros.months_short')[$month->month],
                'spent' => (float) ($byMonth[$key] ?? 0),
                // mesiace, ktoré patria do zvoleného obdobia — graf ich zvýrazní
                'current' => $period !== null && $period->from !== null
                    && $month->endOfMonth()->gte($period->from) && (! $period->to || $month->lte($period->to)),
            ];
        }

        return $months;
    }

    /**
     * Zdraženie „môjho košíka": ako sa zmenila bežná cena za jednotku (pred zľavou,
     * nech to neskresľujú akcie) medzi prvým a posledným nákupom — vždy v tom istom
     * obchode. Rožok z Lidla oproti rožku z Billy nie je zdraženie, len iný obchod.
     *
     * @param  Collection<int, array<string, mixed>>  $all
     * @return array{basketChangePct: ?float, compared: int, items: list<array<string, mixed>>}
     */
    protected function prices(Collection $all): array
    {
        $changes = $all->where('kind', ReceiptItem::KIND_ITEM)
            ->groupBy('name')
            ->map(function (Collection $g, string $name) {
                $change = $this->priceChange($g);
                if ($change === null) {
                    return null;
                }

                // na ukážku obchod, kde to kupujem najčastejšie
                $main = collect($change['merchants'])->sortByDesc('purchases')->first();

                return [
                    'name' => $name,
                    'category' => $g->last()['category'],
                    'unit' => $main['unit'],
                    'merchant' => $main['merchant'],
                    'otherMerchants' => count($change['merchants']) - 1,
                    'firstPrice' => $main['firstPrice'],
                    'firstDate' => $main['firstDate'],
                    'lastPrice' => $main['lastPrice'],
                    'lastDate' => $main['lastDate'],
                    'changePct' => $change['changePct'],
                    'then' => $change['then'],
                    'now' => $change['now'],
                ];
            })
            ->filter()
            ->values();

        $then = $changes->sum('then');
        $now = $changes->sum('now');

        return [
            'basketChangePct' => $then > 0 ? round(($now - $then) / $then * 100, 1) : null,
            'compared' => $changes->count(),
            'items' => $changes->filter(fn (array $c) => abs($c['changePct']) >= 0.5)
                ->sortByDesc(fn (array $c) => abs($c['changePct']))
                ->take(12)
                ->map(fn (array $c) => collect($c)->except(['then', 'now'])->all())
                ->values()
                ->all(),
        ];
    }

    /**
     * Zmena ceny jednej položky po obchodoch. V každom obchode, kde som ju kúpil
     * aspoň v dva rôzne dni (v rovnakej jednotke), sa porovná prvá a posledná bežná
     * cena; výsledok je priemer cez obchody vážený tým, koľko tam toho kupujem.
     * Null, keď sa nedá porovnať v žiadnom obchode.
     *
     * @param  Collection<int, array<string, mixed>>  $rows  riadky jednej položky od najstaršieho
     * @return array{changePct: float, then: float, now: float, merchants: list<array<string, mixed>>}|null
     */
    protected function priceChange(Collection $rows): ?array
    {
        $merchants = $rows->where('kept_quantity', '>', 0)->where('unit_price', '>', 0)
            ->groupBy(fn (array $r) => $r['merchant'] ?? self::NO_MERCHANT)
            ->map(function (Collection $g, string $merchant) {
                $first = $g->first();
                $last = $g->last();
                if ($first['date'] === $last['date'] || $first['unit'] !== $last['unit']) {
                    return null;
                }

                return [
                    'merchant' => $merchant,
                    'unit' => $last['unit'],
                    'purchases' => $g->pluck('date')->unique()->count(),
                    'firstPrice' => $first['unit_price'],
                    'firstDate' => $first['date'],
                    'lastPrice' => $last['unit_price'],
                    'lastDate' => $last['date'],
                    'changePct' => round(($last['unit_price'] - $first['unit_price']) / $first['unit_price'] * 100, 1),
                    // váha v košíku: koľko toho v tomto obchode dokopy kupujem
                    'weight' => $g->sum('kept_quantity'),
                ];
            })
            ->filter()
            ->values();

        if ($merchants->isEmpty()) {
            return null;
        }

        $then = $merchants->sum(fn (array $m) => $m['firstPrice'] * $m['weight']);
        $now = $merchants->sum(fn (array $m) => $m['lastPrice'] * $m['weight']);

        return [
            'changePct' => round(($now - $then) / $then * 100, 1),
            'then' => $then,
            'now' => $now,
            'merchants' => $merchants->map(fn (array $m) => collect($m)->except('weight')->all())->all(),
        ];
    }

    /**
     * Položky kúpené v tomto období prvýkrát vôbec.
     *
     * @param  Collection<int, array<string, mixed>>  $all
     * @param  Collection<int, array<string, mixed>>  $goods
     * @return list<array<string, mixed>>
     */
    protected function fresh(Collection $all, Collection $goods): array
    {
        $firstSeen = $all->where('kind', ReceiptItem::KIND_ITEM)->groupBy('name')->map(fn (Collection $g) => $g->first()['date']);
        $periodStart = $goods->min('date');

        // keď sú všetky doklady z tohto obdobia, „nové" by bolo všetko — nič to nehovorí
        if ($periodStart === null || $firstSeen->min() >= $periodStart) {
            return [];
        }

        return $goods->groupBy('name')
            ->filter(fn (Collection $g, string $name) => $firstSeen[$name] >= $periodStart)
            ->map(fn (Collection $g, string $name) => [
                'name' => $name,
                'category' => $g->first()['category'],
                'date' => $g->first()['date'],
                'spent' => round($g->sum('kept_total'), 2),
            ])
            ->sortByDesc('spent')
            ->take(10)
            ->values()
            ->all();
    }

    /**
     * Čo som kupoval pravidelne a prestal: aspoň tri nákupy a od posledného
     * ubehlo výrazne viac než bežný odstup (a aspoň mesiac).
     *
     * @param  Collection<int, array<string, mixed>>  $all
     * @return list<array<string, mixed>>
     */
    protected function stopped(Collection $all): array
    {
        $today = CarbonImmutable::today();

        return $all->where('kind', ReceiptItem::KIND_ITEM)->where('kept_quantity', '>', 0)
            ->groupBy('name')
            ->map(function (Collection $g, string $name) use ($today) {
                $dates = $g->pluck('date')->unique()->sort()->values();
                $interval = $this->averageInterval($dates);
                if ($dates->count() < 3 || $interval === null) {
                    return null;
                }

                $since = (int) CarbonImmutable::parse($dates->last())->diffInDays($today);
                if ($since < max(30, 3 * $interval)) {
                    return null;
                }

                return [
                    'name' => $name,
                    'category' => $g->last()['category'],
                    'lastDate' => $dates->last(),
                    'daysSince' => $since,
                    'purchases' => $dates->count(),
                    'intervalDays' => $interval,
                ];
            })
            ->filter()
            ->sortByDesc('purchases')
            ->take(10)
            ->values()
            ->all();
    }

    /**
     * Priemerný odstup medzi nákupmi v dňoch; null pri menej než dvoch dňoch nákupu.
     *
     * @param  Collection<int, string>  $dates  zoradené, bez duplicít
     */
    protected function averageInterval(Collection $dates): ?float
    {
        if ($dates->count() < 2) {
            return null;
        }

        $span = CarbonImmutable::parse($dates->first())->diffInDays(CarbonImmutable::parse($dates->last()));

        return round($span / ($dates->count() - 1), 1);
    }
}
