<?php

namespace App\Services\Assistant;

use App\Models\Category;
use App\Models\Loan;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AnalyticsService;
use App\Services\CarCostService;
use App\Services\EmergencyFundService;
use App\Services\EventService;
use App\Services\ExpenseClassifier;
use App\Services\FinanceService;
use App\Services\FinancialProfileService;
use App\Services\LoanPlanService;
use App\Services\NetWorthService;
use App\Services\OutlookService;
use App\Services\PortfolioAnalyticsService;
use App\Services\Receipts\ItemCategories;
use App\Services\Receipts\ReceiptItemAnalytics;
use App\Services\RetirementService;
use App\Services\SpendingPlanService;
use App\Support\DefaultCategories;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Všetko, čo asistent o používateľovi vidí — vždy len jeho vlastné dáta,
 * len na čítanie.
 *
 * Dve podoby: **datasety** sú ploché riadky (transakcie, položky z dokladov,
 * obchody s investíciami, imanie po mesiacoch), nad ktorými sa dá ľubovoľne
 * filtrovať a sčítavať (DataQuery); **prehľady** sú hotové výpočty tých istých
 * služieb, z ktorých čerpajú stránky aplikácie, aby asistent hovoril rovnaké
 * čísla ako ony.
 */
class AssistantData
{
    /** Dataset → polia a ich význam (ide do popisu nástroja). */
    public const DATASETS = [
        'transactions' => [
            'about' => 'Každá transakcia na účtoch: výdavky, príjmy, prevody.',
            'fields' => [
                'date' => 'YYYY-MM-DD',
                'month' => 'YYYY-MM',
                'year' => 'rok',
                'weekday' => 'deň v týždni po slovensky',
                'type' => 'expense | income | transfer',
                'amount' => 'suma v eurách; pri výdavku už znížená o vrátené peniaze (0 = vrátilo sa všetko, koľko to bolo, je v refunded)',
                'refunded' => 'koľko sa z výdavku vrátilo',
                'category' => 'kategória (podkategória)',
                'category_group' => 'skupina kategórií',
                'account' => 'účet',
                'to_account' => 'cieľový účet pri prevode',
                'note' => 'poznámka — väčšinou obchod alebo čo to bolo',
                'part_note' => 'pri časti rozdelenej platby čo v nej bolo (note je obchod); inak prázdne',
                'payment' => 'číslo platby; časti jednej rozdelenej platby (objednávka s viacerými kategóriami) ho majú rovnaké. Počet nákupov je count_distinct nad ním, nie count',
                'event' => 'udalosť (dovolenka, svadba…), ak do nejakej patrí',
                'counted' => 'true = ráta sa do analýz; false pri vrátení peňazí a pri transakciách vylúčených z analýz',
                'is_refund' => 'true = prijaté vrátenie peňazí za skorší nákup',
                'is_investment' => 'true = vklad do portfólia alebo iný presun, nie spotreba',
                'has_receipt' => 'true = má priložený doklad s položkami',
                'automatic' => 'true = zapísala ju aplikácia sama (predplatné alebo splátka úveru)',
                'excluded_reason' => 'prečo ju používateľ vylúčil z analýz',
            ],
        ],
        'receipt_items' => [
            'about' => 'Jednotlivé položky z bločkov a faktúr priložených k výdavkom — čo presne sa kúpilo. Pokrýva len nákupy, ku ktorým je doklad.',
            'fields' => [
                'date' => 'YYYY-MM-DD',
                'month' => 'YYYY-MM',
                'year' => 'rok',
                'name' => 'názov výrobku',
                'category' => 'kategória položky',
                'category_group' => 'skupina kategórií položiek',
                'merchant' => 'obchod',
                'purchase_category' => 'do ktorej kategórie transakcií zaradil nákup (alebo jeho časť), v ktorom položka bola',
                'kind' => 'item (tovar) | deposit (záloha za obal) | discount (zľava na celý nákup)',
                'quantity' => 'množstvo po odrátaní vrátených kusov',
                'unit' => 'jednotka (ks, kg, l)',
                'unit_price' => 'cena za jednotku pred zľavou',
                'discount' => 'zľava na položke',
                'total' => 'čo položka reálne stála',
            ],
        ],
        'investment_trades' => [
            'about' => 'Nákupy a predaje v portfóliu. Aktuálny stav pozícií je v prehľade „portfolio".',
            'fields' => [
                'date' => 'YYYY-MM-DD',
                'month' => 'YYYY-MM',
                'year' => 'rok',
                'ticker' => 'ticker',
                'name' => 'názov',
                'asset_kind' => 'druh aktíva',
                'type' => 'buy | sell',
                'units' => 'počet kusov',
                'price' => 'cena za kus',
                'value' => 'units × price',
            ],
        ],
        'net_worth_monthly' => [
            'about' => 'Stav majetku ku koncu každého mesiaca a toky za mesiac.',
            'fields' => [
                'month' => 'YYYY-MM',
                'year' => 'rok',
                'net_worth' => 'čisté imanie',
                'cash' => 'peniaze na účtoch',
                'investments' => 'hodnota portfólia',
                'assets' => 'majetok financovaný úvermi (auto…)',
                'debt' => 'dlh',
                'income' => 'príjmy za mesiac',
                'expense' => 'výdavky za mesiac',
                'invested' => 'nakúpené do portfólia za mesiac',
            ],
        ],
    ];

    /** Prehľad → čo v ňom je (ide do popisu nástroja). */
    public const OVERVIEWS = [
        'summary' => 'čisté imanie, účty a zostatky, portfólio, dlhy, príjmy a výdavky tohto a minulého mesiaca',
        'portfolio' => 'pozície (kusy, nákupná a aktuálna cena, zisk, váha) a výkonnosť portfólia (výnos, riziko, zloženie)',
        'loans' => 'úvery a pôžičky: zostatok, splátka, úrok, plán splácania',
        'budgets' => 'rozpočty kategórií a ich čerpanie',
        'recurring' => 'predplatné a najbližšie platby',
        'goals' => 'ciele sporenia: koľko chýba, aké percento z príjmu odkladať a či to do termínu vyjde',
        'outlook' => 'výhľad účtov na 6 mesiacov: očakávaný príjem po mesiacoch, platby, najnižší zostatok',
        'car' => 'koľko mesačne naozaj stojí auto: úrok, strata hodnoty, prevádzka',
        'reserve' => 'núdzová rezerva: koľko treba, koľko je, nevyhnutné výdavky',
        'retirement' => 'projekcia dôchodku a finančnej nezávislosti',
        'profile' => 'miera úspor a finančný profil',
        'spending_plan' => 'koľko ešte možno tento mesiac minúť',
        'events' => 'udalosti (dovolenky…) a koľko stáli',
        'categories' => 'účty a strom kategórií: presné názvy, koľkokrát ktorú použil a aké poznámky v nej bývajú — na filtrovanie aj na výber kategórie',
    ];

    protected const WEEKDAYS = [1 => 'pondelok', 'utorok', 'streda', 'štvrtok', 'piatok', 'sobota', 'nedeľa'];

    /** Koľko prvkov zoznamu sa z prehľadu pošle modelu. */
    protected const LIST_LIMIT = 40;

    public function __construct(
        protected ExpenseClassifier $classifier,
        protected ReceiptItemAnalytics $items,
        protected ItemCategories $itemCategories,
        protected NetWorthService $netWorth,
    ) {}

    /** @return Collection<int, array<string, mixed>> */
    public function dataset(User $user, string $name): Collection
    {
        return match ($name) {
            'transactions' => $this->transactions($user),
            'receipt_items' => $this->receiptItems($user),
            'investment_trades' => $this->trades($user),
            'net_worth_monthly' => $this->netWorthMonthly($user),
            default => throw new InvalidArgumentException("Neznámy dataset „{$name}\". Dostupné: ".implode(', ', array_keys(self::DATASETS)).'.'),
        };
    }

    /** @return array<string, mixed> */
    public function overview(User $user, string $name): array
    {
        $data = match ($name) {
            'summary' => $this->summary($user),
            'portfolio' => $this->portfolio($user),
            'loans' => [
                'loans' => $user->loans()->orderBy('name')->get()->map(fn (Loan $l) => [
                    'name' => $l->name,
                    'kind' => $l->kind === 'owe' ? 'dlžím' : 'dlžia mne',
                    'balance' => (float) $l->balance,
                    'principal' => (float) $l->principal,
                    'payment' => (float) $l->payment,
                    'rate_pct' => (float) $l->rate,
                    'next_payment' => $l->next_payment,
                    'deducted_from_wage' => $l->from_wage,
                    'started_at' => $l->started_at,
                    'asset_value_now' => $l->asset_value_now,
                ])->all(),
                'plan' => app(LoanPlanService::class)->forUser($user),
            ],
            'budgets' => ['budgets' => app(FinanceService::class)->budgetProgress($user)],
            'recurring' => [
                'subscriptions' => $user->subscriptions()->orderBy('name')->get(['name', 'amount', 'cycle', 'next_payment']),
                'upcoming_payments_60_days' => app(FinanceService::class)->upcomingPayments($user, 60),
            ],
            'goals' => ['goals' => app(OutlookService::class)->forUser($user)['goals']],
            // denné toky sú pre graf, modelu stačí súhrn
            'outlook' => Arr::except(app(OutlookService::class)->forUser($user), ['flows', 'goal_line', 'goals']),
            'car' => app(CarCostService::class)->forUser($user),
            'reserve' => app(EmergencyFundService::class)->forUser($user),
            'retirement' => app(RetirementService::class)->project($user, (float) app(FinanceService::class)->portfolio($user)['value']),
            'profile' => app(FinancialProfileService::class)->forUser($user),
            'spending_plan' => app(SpendingPlanService::class)->current($user),
            'events' => ['events' => app(EventService::class)->overview($user)],
            'categories' => $this->categories($user),
            default => throw new InvalidArgumentException("Neznámy prehľad „{$name}\". Dostupné: ".implode(', ', array_keys(self::OVERVIEWS)).'.'),
        };

        $locale = app()->getLocale();
        $names = [
            'category_id' => $user->categories()->pluck('name', 'id')->map(fn (string $n) => DefaultCategories::displayName($n, $locale))->all(),
            'account_id' => $user->accounts()->pluck('name', 'id')->all(),
        ];

        return $this->compact(json_decode(json_encode($data), true) ?? [], $names);
    }

    /** @return Collection<int, array<string, mixed>> */
    protected function transactions(User $user): Collection
    {
        $savings = array_flip($this->classifier->savingsCategoryIds($user));
        $locale = app()->getLocale();
        $name = fn (?string $n) => $n === null ? null : DefaultCategories::displayName($n, $locale);

        // pri rozdelenej platbe drží doklad prvá časť
        $receipts = $user->receipts()->whereNotNull('transaction_id')->pluck('id', 'transaction_id')->all();

        return $user->transactions()
            ->with(['account:id,name', 'toAccount:id,name', 'category:id,name,parent_id', 'category.parent:id,name', 'event:id,name'])
            ->orderBy('date')->orderBy('id')
            ->get()
            ->map(function (Transaction $t) use ($savings, $name, $receipts) {
                $date = CarbonImmutable::parse($t->date);
                $group = $t->category?->parent ?? $t->category;

                return [
                    'date' => $date->toDateString(),
                    'month' => $date->format('Y-m'),
                    'year' => $date->year,
                    'weekday' => self::WEEKDAYS[$date->dayOfWeekIso],
                    'type' => $t->type,
                    'amount' => $t->type === 'expense' ? $t->net_amount : (float) $t->amount,
                    'refunded' => (float) ($t->refunded_amount ?? 0),
                    'category' => $name($t->category?->name),
                    'category_group' => $name($group?->name),
                    'account' => $t->account?->name,
                    'to_account' => $t->toAccount?->name,
                    'note' => $t->note,
                    'part_note' => $t->split_note,
                    'payment' => $t->paymentId(),
                    'event' => $t->event?->name,
                    'counted' => ! $t->excluded_from_analytics && $t->refund_for_id === null,
                    'is_refund' => $t->refund_for_id !== null,
                    'is_investment' => $t->category_id !== null && isset($savings[$t->category_id]),
                    'has_receipt' => isset($receipts[$t->id]) || isset($receipts[$t->paymentId()]),
                    'automatic' => in_array($t->source, ['subscription', 'loan'], true),
                    'excluded_reason' => $t->excluded_from_analytics ? $t->exclusion_reason : null,
                ];
            });
    }

    /** @return Collection<int, array<string, mixed>> */
    protected function receiptItems(User $user): Collection
    {
        $labels = $this->itemCategories->labels($user->id);
        $groups = [];
        foreach ($this->itemCategories->groups($user->id) as $group) {
            foreach ($group['options'] as $option) {
                $groups[$option['key']] = $group['label'];
            }
        }

        $locale = app()->getLocale();
        $purchases = $user->transactions()->where(fn ($q) => $q->has('receipt')->orWhereNotNull('split_id'))->with('category:id,name')->get(['id', 'category_id'])
            ->mapWithKeys(fn (Transaction $t) => [$t->id => $t->category ? DefaultCategories::displayName($t->category->name, $locale) : null]);

        return $this->items->rows($user)->map(fn (array $r) => [
            'date' => $r['date'],
            'month' => substr($r['date'], 0, 7),
            'year' => (int) substr($r['date'], 0, 4),
            'name' => $r['name'],
            'category' => $labels[$r['category']] ?? $r['category'],
            'category_group' => $groups[$r['category']] ?? null,
            'merchant' => $r['merchant'],
            'purchase_category' => $purchases[$r['part_id'] ?? $r['transaction_id']] ?? null,
            'kind' => $r['kind'],
            'quantity' => round($r['kept_quantity'], 3),
            'unit' => $r['unit'],
            'unit_price' => round($r['unit_price'], 2),
            'discount' => round($r['kept_discount'], 2),
            'total' => round($r['kept_total'], 2),
        ]);
    }

    /** @return Collection<int, array<string, mixed>> */
    protected function trades(User $user): Collection
    {
        return $user->investments()->with('lots')->get()
            ->flatMap(fn ($inv) => $inv->lots->map(fn ($lot) => [
                'date' => $lot->date->toDateString(),
                'month' => $lot->date->format('Y-m'),
                'year' => $lot->date->year,
                'ticker' => $inv->ticker,
                'name' => $inv->name,
                'asset_kind' => $inv->kind,
                'type' => $lot->type,
                'units' => (float) $lot->units,
                'price' => round((float) $lot->price, 4),
                'value' => round((float) $lot->units * (float) $lot->price, 2),
            ]))
            ->sortBy('date')->values();
    }

    /** @return Collection<int, array<string, mixed>> */
    protected function netWorthMonthly(User $user): Collection
    {
        return collect($this->netWorth->monthlySeries($user, null))->map(fn (array $m) => [
            'month' => $m['ym'],
            'year' => (int) substr($m['ym'], 0, 4),
            'net_worth' => $m['value'],
            'cash' => $m['cash'],
            'investments' => $m['invest'],
            'assets' => $m['assets'],
            'debt' => $m['debt'],
            'income' => $m['income'],
            'expense' => $m['expense'],
            'invested' => $m['bought'],
        ])->values();
    }

    /** @return array<string, mixed> */
    protected function summary(User $user): array
    {
        $finance = app(FinanceService::class);
        $portfolio = $finance->portfolio($user);
        $cash = $finance->cash($user);
        $owed = (float) $user->loans()->where('kind', 'owe')->sum('balance');
        $assets = Loan::assetsOf($user);
        $months = $this->netWorthMonthly($user)->take(-2)->values();

        return [
            'net_worth' => $cash + $portfolio['value'] + $assets - $owed,
            'cash' => $cash,
            'accounts' => $user->accounts()->orderBy('name')->get(['name', 'type', 'balance']),
            'portfolio' => $portfolio,
            'assets_financed_by_loans' => $assets,
            'debt' => $owed,
            'this_month' => $months->last(),
            'previous_month' => $months->count() > 1 ? $months->first() : null,
            'data_range' => app(AnalyticsService::class)->dataRange($user),
        ];
    }

    /** @return array<string, mixed> */
    protected function portfolio(User $user): array
    {
        $positions = $user->investments()->orderBy('name')->get()->map(function ($i) {
            $value = (float) $i->units * (float) $i->current_price;
            $cost = (float) $i->units * (float) $i->buy_price;

            return [
                'ticker' => $i->ticker,
                'name' => $i->name,
                'kind' => $i->kind,
                'units' => (float) $i->units,
                'avg_buy_price' => (float) $i->buy_price,
                'current_price' => (float) $i->current_price,
                'value' => $value,
                'cost' => $cost,
                'gain' => $value - $cost,
                'gain_pct' => $cost > 0 ? ($value - $cost) / $cost * 100 : null,
                'regular_contributions' => (bool) $i->contributing,
                'price_updated_at' => $i->last_price_at,
            ];
        });
        $total = $positions->sum('value');

        return [
            'positions' => $positions->map(fn (array $p) => $p + ['weight_pct' => $total > 0 ? $p['value'] / $total * 100 : 0])->sortByDesc('value')->values(),
            'performance' => app(PortfolioAnalyticsService::class)->forUser($user),
        ];
    }

    /** @return array<string, mixed> */
    protected function categories(User $user): array
    {
        $locale = app()->getLocale();
        $all = $user->categories()->orderBy('position')->get(['id', 'parent_id', 'name', 'type']);
        $moves = array_flip($this->classifier->savingsCategoryIds($user));
        $notes = $user->transactions()->whereNotNull('category_id')->orderByDesc('date')->get(['category_id', 'note', 'split_note'])->groupBy('category_id');

        // príklady sú jeho vlastné zvyky — asistent podľa nich radí, kam čo patrí
        $habits = function (Category $c) use ($moves, $notes) {
            $rows = $notes->get($c->id, collect());

            return ['used' => $rows->count()] + array_filter([
                'usual_notes' => $rows->map(fn (Transaction $t) => $t->label())->filter()->countBy()->sortDesc()->keys()->take(4)
                    ->map(fn ($n) => Str::limit((string) $n, 40))->all(),
                'only_moves_money' => isset($moves[$c->id]),
            ]);
        };

        return [
            'accounts' => $user->accounts()->orderBy('name')->pluck('name'),
            'category_groups' => $all->whereNull('parent_id')->map(fn ($g) => [
                'group' => DefaultCategories::displayName($g->name, $locale),
                'type' => $g->type,
                ...$habits($g),
                'categories' => $all->where('parent_id', $g->id)
                    ->map(fn ($c) => ['name' => DefaultCategories::displayName($c->name, $locale)] + $habits($c))->values(),
            ])->values(),
        ];
    }

    /**
     * Prehľady vznikli pre obrazovky: nesú farby, ikony a dlhé rady pre grafy.
     * Modelu z toho stačia čísla — zvyšok by len zaberal miesto. Odkazy na
     * kategóriu a účet sa nahradia názvom, lebo id modelu nič nepovie.
     *
     * @param  array<string, array<int, string>>  $names
     */
    protected function compact(mixed $value, array $names = []): mixed
    {
        if (is_float($value)) {
            return round($value, 2);
        }
        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            $out = array_map(fn ($v) => $this->compact($v, $names), array_slice($value, 0, self::LIST_LIMIT));
            if (count($value) > self::LIST_LIMIT) {
                $out[] = '… a ďalších '.(count($value) - self::LIST_LIMIT).' (skrátené)';
            }

            return $out;
        }

        $out = [];
        foreach ($value as $key => $v) {
            if (isset($names[$key])) {
                if ($v !== null) {
                    $out[substr($key, 0, -3)] = $names[$key][$v] ?? null;
                }

                continue;
            }
            if (in_array($key, ['color', 'icon', 'id', 'user_id', 'created_at', 'updated_at'], true)) {
                continue;
            }
            $out[$key] = $this->compact($v, $names);
        }

        return $out;
    }
}
