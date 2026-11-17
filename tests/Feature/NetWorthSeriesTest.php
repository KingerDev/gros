<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Investment;
use App\Models\Loan;
use App\Models\Transaction;
use App\Models\User;
use App\Services\NetWorthService;
use App\Services\PortfolioHistoryService;
use App\Services\RecurringPaymentService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Graf vývoja čistého imania — dlh až od vzniku úveru, splátka znižuje len
 * istinu a pozície bez histórie nákupov nespravia skok v poslednom mesiaci.
 */
class NetWorthSeriesTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Account $account;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->user = User::factory()->create();
        $this->account = Account::create(['user_id' => $this->user->id, 'name' => 'Bežný', 'type' => 'cash', 'balance' => 3_000, 'color' => '#4c8dff']);
    }

    /** Transakcia pred N mesiacmi, aby séria siahala tak ďaleko. */
    protected function seriesFrom(int $monthsAgo): array
    {
        Transaction::create([
            'user_id' => $this->user->id, 'account_id' => $this->account->id, 'type' => 'expense', 'amount' => 1,
            'date' => CarbonImmutable::today()->startOfMonth()->subMonths($monthsAgo)->toDateString(),
        ]);

        return collect(app(NetWorthService::class)->monthlySeries($this->user))->keyBy('ym')->all();
    }

    public function test_debt_is_zero_before_the_loan_started(): void
    {
        $start = CarbonImmutable::today()->startOfMonth()->subMonths(2);
        Loan::create([
            'user_id' => $this->user->id, 'kind' => 'owe', 'name' => 'Lízing',
            'balance' => 9_200, 'principal' => 10_000, 'payment' => 400, 'rate' => 0,
            'next_payment' => CarbonImmutable::today()->addMonth()->toDateString(),
            'started_at' => $start->toDateString(), 'color' => '#4c8dff',
        ]);

        $series = $this->seriesFrom(5);

        $this->assertSame(0.0, (float) $series[$start->subMonth()->format('Y-m')]['debt']);
        $this->assertSame(10_000.0, (float) $series[$start->format('Y-m')]['debt']);
        $this->assertSame(9_200.0, (float) $series[CarbonImmutable::today()->format('Y-m')]['debt']);
    }

    public function test_without_a_start_date_the_principal_is_kept_back_in_time(): void
    {
        Loan::create([
            'user_id' => $this->user->id, 'kind' => 'owe', 'name' => 'Úver',
            'balance' => 9_600, 'principal' => 10_000, 'payment' => 400, 'rate' => 0,
            'next_payment' => CarbonImmutable::today()->addMonth()->toDateString(), 'color' => '#4c8dff',
        ]);

        $series = array_values($this->seriesFrom(4));

        $this->assertSame(10_000.0, (float) $series[0]['debt']);
    }

    public function test_an_instalment_lowers_the_loan_only_by_its_principal_part(): void
    {
        $loan = Loan::create([
            'user_id' => $this->user->id, 'account_id' => $this->account->id, 'kind' => 'owe', 'name' => 'Úver',
            'balance' => 10_000, 'principal' => 10_000, 'payment' => 500, 'rate' => 12.0,
            'next_payment' => CarbonImmutable::today()->toDateString(), 'color' => '#4c8dff',
        ]);

        app(RecurringPaymentService::class)->process(CarbonImmutable::today(), $this->user);

        // 500 € splátka = 100 € úrok (1 % z 10 000) + 400 € istina
        $this->assertSame(9_600.0, (float) $loan->fresh()->balance);
        $this->assertSame(2_500.0, (float) $this->account->fresh()->balance);
    }

    public function test_the_last_instalment_covers_the_remaining_balance_with_interest(): void
    {
        $loan = Loan::create([
            'user_id' => $this->user->id, 'account_id' => $this->account->id, 'kind' => 'owe', 'name' => 'Úver',
            'balance' => 200, 'principal' => 10_000, 'payment' => 500, 'rate' => 12.0,
            'next_payment' => CarbonImmutable::today()->toDateString(), 'color' => '#4c8dff',
        ]);

        app(RecurringPaymentService::class)->process(CarbonImmutable::today(), $this->user);

        $this->assertSame(0.0, (float) $loan->fresh()->balance);
        $this->assertSame(202.0, (float) Transaction::where('source', 'loan')->value('amount'));
    }

    public function test_holdings_without_lots_do_not_jump_in_the_last_month(): void
    {
        $etf = Investment::create([
            'user_id' => $this->user->id, 'ticker' => 'ETF', 'name' => 'ETF', 'kind' => 'etf', 'quote_source' => 'manual',
            'units' => 10, 'buy_price' => 90, 'current_price' => 100, 'color' => '#4c8dff',
        ]);
        $etf->lots()->create(['type' => 'buy', 'units' => 10, 'price' => 90, 'date' => CarbonImmutable::today()->subMonths(3)->toDateString()]);
        Investment::create([
            'user_id' => $this->user->id, 'ticker' => 'OLD', 'name' => 'Starý fond', 'kind' => 'stock', 'quote_source' => 'manual',
            'units' => 5, 'buy_price' => 200, 'current_price' => 200, 'color' => '#2ba35a',
        ]);

        $series = array_values($this->seriesFrom(2));
        $n = count($series);

        $this->assertSame(2_000.0, (float) $series[$n - 2]['invest']);
        $this->assertSame(2_000.0, (float) $series[$n - 1]['invest']);
    }

    public function test_the_whole_history_is_shown_by_default_and_a_chosen_range_is_remembered(): void
    {
        Transaction::create([
            'user_id' => $this->user->id, 'account_id' => $this->account->id, 'type' => 'expense', 'amount' => 1,
            'date' => CarbonImmutable::today()->startOfMonth()->subMonths(35)->toDateString(),
        ]);
        $this->actingAs($this->user);

        $this->get('/dashboard')->assertInertia(fn (Assert $page) => $page
            ->where('netWorthRange', 0)
            ->has('netWorthSeries', 36));

        $this->get('/dashboard?nw=24')->assertInertia(fn (Assert $page) => $page->has('netWorthSeries', 24));
        $this->get('/dashboard')->assertInertia(fn (Assert $page) => $page
            ->where('netWorthRange', 24)
            ->has('netWorthSeries', 24));

        // 1R je po týždňoch
        $this->get('/dashboard?nw=12')->assertInertia(fn (Assert $page) => $page->has('netWorthSeries', 52));

        // neznáma dĺžka sa ignoruje
        $this->get('/dashboard?nw=7')->assertInertia(fn (Assert $page) => $page->where('netWorthRange', 12));
    }

    public function test_dashboard_lists_loan_starts_for_the_chart(): void
    {
        Loan::create([
            'user_id' => $this->user->id, 'kind' => 'owe', 'name' => 'Lízing',
            'balance' => 9_000, 'principal' => 10_000, 'payment' => 400, 'rate' => 0,
            'next_payment' => CarbonImmutable::today()->addMonth()->toDateString(),
            'started_at' => '2025-10-15', 'color' => '#4c8dff',
        ]);

        $this->actingAs($this->user)->get('/dashboard')->assertInertia(fn (Assert $page) => $page
            ->where('netWorthLoans', [['name' => 'Lízing', 'date' => '2025-10-15']]));
    }

    public function test_short_ranges_are_weekly(): void
    {
        CarbonImmutable::setTestNow('2026-11-04 10:00'); // streda
        Transaction::create([
            'user_id' => $this->user->id, 'account_id' => $this->account->id, 'type' => 'income', 'amount' => 500,
            'date' => '2026-10-28',
        ]);
        Transaction::create([
            'user_id' => $this->user->id, 'account_id' => $this->account->id, 'type' => 'expense', 'amount' => 100,
            'date' => '2026-11-03',
        ]);
        Loan::create([
            'user_id' => $this->user->id, 'kind' => 'owe', 'name' => 'Lízing',
            'balance' => 1_000, 'principal' => 1_000, 'payment' => 100, 'rate' => 0,
            'next_payment' => '2026-12-01', 'started_at' => '2026-10-29', 'color' => '#4c8dff',
        ]);

        $series = app(NetWorthService::class)->weeklySeries($this->user, 26);

        // od týždňa prvej transakcie (po 26. 10.) po aktuálny (po 2. 11.)
        $this->assertSame(['2026-11-01', '2026-11-08'], array_column($series, 'ym'));
        $this->assertSame('2026-10-26', $series[0]['from']);
        $this->assertSame('1. 11.', $series[0]['label']);
        // hotovosť na konci minulého týždňa = dnešná + výdavok z tohto týždňa
        $this->assertSame(3_100.0, (float) $series[0]['cash']);
        $this->assertSame(3_000.0, (float) $series[1]['cash']);
        // úver z 29. 10. patrí už do prvého týždňa
        $this->assertSame(1_000.0, (float) $series[0]['debt']);
    }

    public function test_week_and_month_ranges_are_daily(): void
    {
        CarbonImmutable::setTestNow('2026-11-04 10:00');
        $this->seriesFrom(3);
        $this->actingAs($this->user);

        // 1T = dnes a 7 dní dozadu, 1M = od rovnakého dňa minulého mesiaca
        $this->get('/dashboard?nw=-1')->assertInertia(fn (Assert $page) => $page
            ->where('netWorthRange', -1)
            ->has('netWorthSeries', 8)
            ->where('netWorthSeries.0.ym', '2026-10-28')
            ->where('netWorthSeries.7.ym', '2026-11-04'));
        $this->get('/dashboard?nw=1')->assertInertia(fn (Assert $page) => $page->has('netWorthSeries', 32));
    }

    public function test_flows_explain_the_whole_change(): void
    {
        CarbonImmutable::setTestNow('2026-11-04 10:00');
        $tx = fn (string $type, float $amount, string $date) => Transaction::create([
            'user_id' => $this->user->id, 'account_id' => $this->account->id, 'type' => $type, 'amount' => $amount, 'date' => $date,
        ]);
        $tx('expense', 1, '2026-10-01');
        $tx('income', 2_000, '2026-10-20');
        $tx('expense', 300, '2026-11-02');
        Loan::create([
            'user_id' => $this->user->id, 'kind' => 'owe', 'name' => 'Lízing',
            'balance' => 900, 'principal' => 1_000, 'payment' => 100, 'rate' => 0,
            'next_payment' => '2026-12-01', 'started_at' => '2026-01-01', 'color' => '#4c8dff',
        ]);

        $series = app(NetWorthService::class)->dailySeries($this->user, CarbonImmutable::parse('2026-10-04'));
        $rest = array_slice($series, 1);
        $first = $series[0];
        $last = end($series);

        $this->assertSame(2_000.0, array_sum(array_column($rest, 'income')));
        $this->assertSame(300.0, array_sum(array_column($rest, 'expense')));
        // príjmy − výdavky + zmena investícií + splatený dlh = zmena imania
        $explained = array_sum(array_column($rest, 'income')) - array_sum(array_column($rest, 'expense'))
            + ($last['invest'] - $first['invest']) + ($first['debt'] - $last['debt']);
        $this->assertEqualsWithDelta($last['value'] - $first['value'], $explained, 0.01);
    }

    public function test_weekly_range_is_capped(): void
    {
        $this->seriesFrom(24);

        $this->assertCount(26, app(NetWorthService::class)->weeklySeries($this->user, 26));
    }

    public function test_yahoo_closes_are_read_in_the_exchange_timezone(): void
    {
        CarbonImmutable::setTestNow('2026-11-15 10:00');
        Http::fake(['query1.finance.yahoo.com/*' => Http::response(['chart' => ['result' => [[
            'meta' => ['currency' => 'EUR', 'exchangeTimezoneName' => 'Europe/Berlin'],
            // 1. 9. a 1. 10. o polnoci v Berlíne = 31. 8. a 30. 9. 22:00 UTC
            'timestamp' => [CarbonImmutable::parse('2026-08-31 22:00', 'UTC')->timestamp, CarbonImmutable::parse('2026-09-30 22:00', 'UTC')->timestamp],
            'indicators' => ['quote' => [['close' => [100.0, 80.0]]]],
        ]]]])]);
        $etf = Investment::create([
            'user_id' => $this->user->id, 'ticker' => 'VWCE', 'name' => 'ETF', 'kind' => 'etf', 'quote_source' => 'yahoo', 'quote_symbol' => 'VWCE.DE',
            'units' => 10, 'buy_price' => 100, 'current_price' => 90, 'color' => '#4c8dff',
        ]);
        $etf->lots()->create(['type' => 'buy', 'units' => 10, 'price' => 100, 'date' => '2026-09-02']);

        $series = collect(app(PortfolioHistoryService::class)->monthlySeries($this->user)['series'])->pluck('value', 'ym');

        // septembrová cena patrí septembru, nie augustu
        $this->assertSame(1_000.0, (float) $series['2026-09']);
        $this->assertSame(800.0, (float) $series['2026-10']);
        $this->assertSame(900.0, (float) $series['2026-11']);
    }

    public function test_daily_series_splits_investment_change_into_purchases_and_price(): void
    {
        CarbonImmutable::setTestNow('2026-11-04 10:00');
        Http::fake(['query1.finance.yahoo.com/*' => Http::response(['chart' => ['result' => [[
            'meta' => ['currency' => 'EUR', 'exchangeTimezoneName' => 'Europe/Berlin'],
            // denné uzávierky 2. a 3. 11. (09:00 v Berlíne)
            'timestamp' => [CarbonImmutable::parse('2026-11-02 08:00', 'UTC')->timestamp, CarbonImmutable::parse('2026-11-03 08:00', 'UTC')->timestamp],
            'indicators' => ['quote' => [['close' => [100.0, 110.0]]]],
        ]]]])]);
        Transaction::create([
            'user_id' => $this->user->id, 'account_id' => $this->account->id, 'type' => 'expense', 'amount' => 1, 'date' => '2026-10-01',
        ]);
        $etf = Investment::create([
            'user_id' => $this->user->id, 'ticker' => 'VWCE', 'name' => 'ETF', 'kind' => 'etf', 'quote_source' => 'yahoo', 'quote_symbol' => 'VWCE.DE',
            'units' => 10, 'buy_price' => 100, 'current_price' => 120, 'color' => '#4c8dff',
        ]);
        $etf->lots()->create(['type' => 'buy', 'units' => 10, 'price' => 100, 'date' => '2026-11-02']);

        $series = collect(app(NetWorthService::class)->dailySeries($this->user, CarbonImmutable::parse('2026-11-01')))->keyBy('ym');

        $this->assertSame(0.0, (float) $series['2026-11-01']['invest']);
        $this->assertSame(1_000.0, (float) $series['2026-11-02']['invest']);
        $this->assertSame(1_000.0, (float) $series['2026-11-02']['bought']);
        $this->assertSame(1_100.0, (float) $series['2026-11-03']['invest']);
        $this->assertSame(1_200.0, (float) $series['2026-11-04']['invest']);
    }

    public function test_portfolio_history_range_and_breakdown(): void
    {
        CarbonImmutable::setTestNow('2026-11-04 10:00');
        Http::fake(['query1.finance.yahoo.com/*' => Http::response(['chart' => ['result' => [[
            'meta' => ['currency' => 'EUR', 'exchangeTimezoneName' => 'Europe/Berlin'],
            'timestamp' => [CarbonImmutable::parse('2026-10-28 08:00', 'UTC')->timestamp, CarbonImmutable::parse('2026-11-02 08:00', 'UTC')->timestamp],
            'indicators' => ['quote' => [['close' => [100.0, 110.0]]]],
        ]]]])]);
        $etf = Investment::create([
            'user_id' => $this->user->id, 'ticker' => 'VWCE', 'name' => 'ETF', 'kind' => 'etf', 'quote_source' => 'yahoo', 'quote_symbol' => 'VWCE.DE',
            'units' => 15, 'buy_price' => 100, 'current_price' => 120, 'color' => '#4c8dff', 'last_price_at' => now(),
        ]);
        $etf->lots()->create(['type' => 'buy', 'units' => 10, 'price' => 100, 'date' => '2026-01-10']);
        $etf->lots()->create(['type' => 'buy', 'units' => 5, 'price' => 110, 'date' => '2026-11-02']);
        $this->actingAs($this->user);

        $res = $this->getJson('/investments/history?range=-1')->assertOk();

        $this->assertSame(-1, $res->json('range'));
        $this->assertCount(8, $res->json('series'));
        $this->assertSame('2026-10-28', $res->json('series.0.date'));
        // 28. 10.: 10 × 100 = 1 000 → dnes 15 × 120 = 1 800; nákup 550, cena +250
        $this->assertEquals(550, $res->json('breakdown.bought'));
        $this->assertEquals(250, $res->json('breakdown.price'));
        $this->assertEquals(250, $res->json('breakdown.holdings.0.price'));

        // voľba sa pamätá; 1R je po týždňoch, najskôr od týždňa prvého nákupu (5. 1.)
        $this->getJson('/investments/history')->assertJsonPath('range', -1);
        $year = $this->getJson('/investments/history?range=12')->json('series');
        $this->assertCount(44, $year);
        $this->assertSame('2026-01-11', $year[0]['date']);
    }

    public function test_single_investment_history(): void
    {
        CarbonImmutable::setTestNow('2026-11-04 10:00');
        Http::fake(['query1.finance.yahoo.com/*' => Http::response(['chart' => ['result' => [[
            'meta' => ['currency' => 'EUR', 'exchangeTimezoneName' => 'Europe/Berlin'],
            'timestamp' => [CarbonImmutable::parse('2026-10-28 08:00', 'UTC')->timestamp],
            'indicators' => ['quote' => [['close' => [100.0]]]],
        ]]]])]);
        $make = fn (string $ticker, float $price) => tap(Investment::create([
            'user_id' => $this->user->id, 'ticker' => $ticker, 'name' => $ticker, 'kind' => 'etf', 'quote_source' => 'yahoo', 'quote_symbol' => $ticker,
            'units' => 10, 'buy_price' => 100, 'current_price' => $price, 'color' => '#4c8dff', 'last_price_at' => now(),
        ]), fn ($i) => $i->lots()->create(['type' => 'buy', 'units' => 10, 'price' => 100, 'date' => '2026-10-27']));
        $a = $make('AAA', 120);
        $make('BBB', 90);
        $this->actingAs($this->user);

        $res = $this->getJson("/investments/{$a->id}/history?range=-1")->assertOk();

        // len pozícia AAA: 28. 10. 10 × 100, dnes 10 × 120
        $this->assertSame(-1, $res->json('range'));
        $this->assertEquals(1_000, $res->json('series.0.value'));
        $this->assertEquals(1_200, $res->json('series.7.value'));
        $this->assertEquals(200, $res->json('breakdown.price'));

        // cudzia pozícia
        $other = User::factory()->create();
        $this->actingAs($other)->getJson("/investments/{$a->id}/history")->assertForbidden();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_a_financed_asset_offsets_the_debt_and_loses_value_over_time(): void
    {
        $start = CarbonImmutable::today()->startOfMonth()->subMonths(2);
        $loan = Loan::create([
            'user_id' => $this->user->id, 'kind' => 'owe', 'name' => 'Auto',
            'balance' => 9_200, 'principal' => 10_000, 'payment' => 400, 'rate' => 0,
            'next_payment' => CarbonImmutable::today()->addMonth()->toDateString(),
            'started_at' => $start->toDateString(), 'color' => '#4c8dff',
            'asset_value' => 12_000, 'asset_valued_at' => CarbonImmutable::today()->toDateString(), 'asset_depreciation' => 15,
        ]);

        $series = $this->seriesFrom(5);
        $now = $series[CarbonImmutable::today()->format('Y-m')];
        $before = $series[$start->subMonth()->format('Y-m')];
        $atStart = $series[$start->format('Y-m')];

        // dnes: hotovosť + auto − dlh
        $this->assertSame(12_000.0, $now['assets']);
        $this->assertEqualsWithDelta($now['cash'] + 12_000 - 9_200, $now['value'], 0.01);
        // pred kúpou auto neexistovalo, po nej bolo o niečo cennejšie než dnes
        $this->assertSame(0.0, $before['assets']);
        $this->assertGreaterThan(12_000.0, $atStart['assets']);
        // o rok stratí 15 %
        $this->assertEqualsWithDelta(10_200.0, $loan->assetValueAt(CarbonImmutable::today()->addDays(365)), 15.0);

        $this->actingAs($this->user)->get('/dashboard')->assertInertia(fn (Assert $page) => $page
            ->where('stats.assets', fn ($v) => abs($v - 12_000) < 0.01)
            ->where('stats.netWorth', fn ($v) => abs($v - (3_000 + 12_000 - 9_200)) < 0.01));
    }

    public function test_saving_a_loan_revalues_its_asset_as_of_today(): void
    {
        $loan = Loan::create([
            'user_id' => $this->user->id, 'kind' => 'owe', 'name' => 'Auto',
            'balance' => 9_200, 'principal' => 10_000, 'payment' => 400, 'rate' => 0,
            'next_payment' => CarbonImmutable::today()->addMonth()->toDateString(), 'color' => '#4c8dff',
        ]);
        $payload = [
            'kind' => 'owe', 'name' => 'Auto', 'balance' => 9_200, 'principal' => 10_000, 'payment' => 400, 'rate' => 0,
            'next_payment' => CarbonImmutable::today()->addMonth()->toDateString(),
        ];

        $this->actingAs($this->user)->put("/loans/{$loan->id}", $payload + ['asset_value' => 15_000, 'asset_depreciation' => 12])->assertSessionHasNoErrors();
        $loan->refresh();
        $this->assertSame(15_000.0, $loan->asset_value_now);
        $this->assertSame(CarbonImmutable::today()->toDateString(), $loan->asset_valued_at->toDateString());

        // bez hodnoty sa majetok zruší
        $this->actingAs($this->user)->put("/loans/{$loan->id}", $payload)->assertSessionHasNoErrors();
        $this->assertNull($loan->refresh()->asset_value);
        $this->assertSame(0.0, Loan::assetsOf($this->user));
    }
}
