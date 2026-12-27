<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Category;
use App\Models\Event;
use App\Models\Goal;
use App\Models\Loan;
use App\Models\Subscription;
use App\Models\Transaction;
use App\Models\User;
use App\Services\GoalPlanService;
use App\Services\IncomeForecast;
use App\Services\OutlookService;
use App\Services\SpendingPlanService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Výhľad pri príjme, ktorý sa cez rok mení: odhad po mesiacoch, ciele ako
 * podiel z príjmu a zostatok na účtoch po dňoch.
 */
class OutlookTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Account $account;

    protected Category $salary;

    protected Category $food;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-20 12:00'));
        $this->user = User::factory()->create();
        $this->account = Account::create(['user_id' => $this->user->id, 'name' => 'Bežný', 'type' => 'cash', 'balance' => 1_000, 'color' => '#4c8dff']);
        $this->salary = $this->category('Mzda', 'income');
        $this->food = $this->category('Potraviny');
    }

    protected function category(string $name, string $type = 'expense', array $extra = []): Category
    {
        return Category::create($extra + ['user_id' => $this->user->id, 'name' => $name, 'type' => $type, 'color' => '#111111']);
    }

    protected function txn(string $date, float $amount, ?Category $category = null, array $extra = []): Transaction
    {
        $category ??= $this->food;

        return Transaction::create($extra + [
            'user_id' => $this->user->id, 'account_id' => $this->account->id, 'category_id' => $category->id,
            'type' => $category->type, 'amount' => $amount, 'date' => $date,
        ]);
    }

    /** Dvanásť ukončených mesiacov: cez leto 1 500 €, inak 500 €, výplata 10. v mesiaci, míňanie 300 €. */
    protected function seasonalYear(): void
    {
        // prvý mesiac evidencie sa nepoužije, býva neúplný
        $this->txn('2025-11-28', 5);
        foreach (range(0, 11) as $i) {
            $month = CarbonImmutable::parse('2025-12-01')->addMonths($i);
            $this->txn($month->day(10)->toDateString(), in_array($month->month, [6, 7, 8], true) ? 1_500 : 500, $this->salary);
            $this->txn($month->day(15)->toDateString(), 300);
        }
        $this->txn('2026-12-10', 500, $this->salary);
    }

    // ── Príjem ──────────────────────────────────────────────────────────

    public function test_a_month_is_expected_to_bring_what_it_did_a_year_ago(): void
    {
        $this->seasonalYear();

        $income = app(IncomeForecast::class)->forUser($this->user, 7);
        $months = collect($income['months'])->keyBy('ym');

        $this->assertSame(500.0, $months['2027-01']['expected']);
        $this->assertSame(1_500.0, $months['2027-06']['expected']);
        $this->assertSame('last_year', $months['2027-06']['source']);
        $this->assertSame('2027-06-10', $months['2027-06']['date']);
        // výplata za december už prišla, nič ďalšie sa v ňom nečaká
        $this->assertSame(500.0, $months['2026-12']['expected']);
        $this->assertSame(0.0, $months['2026-12']['rest']);
        $this->assertSame(750.0, $income['average']);
    }

    public function test_the_cautious_income_is_the_worst_run_that_really_happened(): void
    {
        $this->seasonalYear();

        $months = app(IncomeForecast::class)->forUser($this->user, 7)['months'];

        // najhorších sedem mesiacov za sebou = šesť po 500 € a jeden letný za 1 500 €
        $this->assertSame(4_500.0, array_sum(array_column($months, 'low')));
        $this->assertSame(5_500.0, array_sum(array_column($months, 'rest')));
        foreach ($months as $m) {
            $this->assertGreaterThanOrEqual(0, $m['low']);
        }
    }

    public function test_an_own_figure_beats_the_estimate_and_can_be_taken_back(): void
    {
        $this->seasonalYear();

        $this->actingAs($this->user)->post('/outlook/income', ['month' => '2027-01', 'amount' => 900])->assertRedirect();
        $january = app(IncomeForecast::class)->forUser($this->user->fresh(), 1)['months'][1];
        $this->assertSame(['own', 900.0, 900.0, 500.0], [$january['source'], $january['expected'], $january['low'], $january['reference']]);

        $this->actingAs($this->user)->post('/outlook/income', ['month' => '2027-01', 'amount' => null])->assertRedirect();
        $this->assertSame('last_year', app(IncomeForecast::class)->forUser($this->user->fresh(), 1)['months'][1]['source']);

        $this->actingAs($this->user)->post('/outlook/income', ['month' => '2026-11', 'amount' => 900])->assertSessionHasErrors('month');
    }

    public function test_the_rest_of_an_own_current_month_is_still_expected(): void
    {
        $this->seasonalYear();
        $this->user->update(['outlook' => ['income' => ['2026-12' => 800]]]);

        $december = app(IncomeForecast::class)->forUser($this->user, 0)['months'][0];
        $this->assertSame([300.0, 300.0, '2026-12-31'], [$december['rest'], $december['low'], $december['date']]);

        // a „koľko môžem minúť" počíta s tým istým mesiacom
        $plan = app(SpendingPlanService::class)->current($this->user);
        $this->assertSame(800.0, $plan['income']);
        $this->assertFalse($plan['incomeIsEstimate']);
    }

    public function test_without_history_the_income_from_settings_is_used(): void
    {
        $this->user->update(['monthly_income' => 700]);

        $months = app(IncomeForecast::class)->forUser($this->user, 1)['months'];
        $this->assertSame(['setting', 700.0, 700.0], [$months[1]['source'], $months[1]['expected'], $months[1]['low']]);
    }

    public function test_borrowed_money_is_not_income(): void
    {
        $this->seasonalYear();
        $loans = $this->category('Pôžičky', 'income', ['is_savings' => true]);
        $this->txn('2026-01-12', 5_000, $loans);

        $this->assertSame(500.0, app(IncomeForecast::class)->history($this->user)['2026-01']);
    }

    // ── Ciele ───────────────────────────────────────────────────────────

    protected function goal(float $target, ?string $deadline, float $saved = 0): Goal
    {
        return Goal::create(['user_id' => $this->user->id, 'name' => 'Notebook', 'target_amount' => $target, 'saved_amount' => $saved, 'color' => '#4c8dff', 'deadline' => $deadline]);
    }

    public function test_a_goal_asks_for_a_share_of_income_not_a_fixed_sum(): void
    {
        $this->seasonalYear();
        // do konca júna príde 5 × 500 + 1 500 = 4 000 €
        $this->goal(500, '2027-06-30', 100);

        $goal = app(GoalPlanService::class)->forUser($this->user)[0];

        $this->assertSame('ok', $goal['status']);
        $this->assertSame(4_000.0, $goal['income']);
        $this->assertSame(0.1, $goal['share']);
        $this->assertSame([50.0, 150.0], [$goal['least'], $goal['most']]);
        $this->assertTrue($goal['in_plan']);
    }

    public function test_income_after_the_deadline_does_not_help_the_goal(): void
    {
        $this->seasonalYear();
        $this->goal(100, '2027-02-09');

        $goal = app(GoalPlanService::class)->forUser($this->user)[0];
        $this->assertSame(500.0, $goal['income']);
        $this->assertSame(0.2, $goal['share']);
    }

    public function test_goals_without_a_plan_say_why(): void
    {
        $this->seasonalYear();
        $this->goal(100, null);
        $this->goal(100, '2027-06-30', 100);
        $this->goal(100, '2026-12-01');
        $this->goal(100, '2026-12-31');
        $this->goal(3_000, '2027-06-30');

        $goals = app(GoalPlanService::class)->forUser($this->user);
        $this->assertSame(['open', 'done', 'late', 'no_income', 'hard'], array_column($goals, 'status'));
        // cieľ, ktorý chce priveľa, nesmie zhltnúť plán mesiaca
        $this->assertSame(0.0, app(SpendingPlanService::class)->current($this->user)['goals']);
    }

    public function test_goals_are_set_aside_in_the_monthly_plan(): void
    {
        $this->seasonalYear();
        $this->goal(400, '2027-06-30');

        $plan = app(SpendingPlanService::class)->current($this->user);
        // 10 % z odhadu 500 €
        $this->assertSame([50.0, 50.0], [$plan['goals'], $plan['savings']]);

        // ručné sporenie už ciele obsahuje, nesčítava sa
        $this->user->update(['savings_goal' => 120]);
        $plan = app(SpendingPlanService::class)->current($this->user->fresh());
        $this->assertSame([50.0, 120.0], [$plan['goals'], $plan['savings']]);
    }

    public function test_incoming_money_is_split_between_goals(): void
    {
        $a = $this->goal(400, '2027-06-30', 10);
        $b = $this->goal(400, '2027-06-30');
        $foreign = Goal::create(['user_id' => User::factory()->create()->id, 'name' => 'Cudzí', 'target_amount' => 100, 'saved_amount' => 0, 'color' => '#4c8dff']);

        $this->actingAs($this->user)->post('/goals/deposit', ['items' => [['id' => $a->id, 'amount' => 50.5], ['id' => $b->id, 'amount' => 0]]])->assertRedirect();
        $this->assertSame(['60.50', '0.00'], [$a->fresh()->saved_amount, $b->fresh()->saved_amount]);

        $this->actingAs($this->user)->post('/goals/deposit', ['items' => [['id' => $foreign->id, 'amount' => 50]]])->assertSessionHasErrors('items.0.id');
        $this->assertSame('0.00', $foreign->fresh()->saved_amount);
    }

    // ── Výhľad ──────────────────────────────────────────────────────────

    public function test_the_balance_adds_up_from_income_spending_and_payments(): void
    {
        $this->seasonalYear();
        Subscription::create(['user_id' => $this->user->id, 'name' => 'Poistka', 'amount' => 240, 'cycle' => 'yearly', 'next_payment' => '2027-03-05', 'color' => '#e8544e']);
        Subscription::create(['user_id' => $this->user->id, 'name' => 'Netflix', 'amount' => 10, 'cycle' => 'monthly', 'next_payment' => '2026-12-31', 'color' => '#e8544e']);

        $outlook = app(OutlookService::class)->forUser($this->user);

        $this->assertSame(300.0, $outlook['habits']['everyday']);
        $this->assertSame('2027-06-20', $outlook['to']);
        $f = $outlook['flows'];
        $this->assertCount(182, $f['income']);
        $this->assertSame(4_000.0, array_sum($f['income']));
        // Netflix 31. 12., 31. 1., 28. 2., 31. 3., 30. 4., 31. 5. a raz poistka
        $this->assertSame(300.0, array_sum($f['fixed']));
        $this->assertSame(['2026-12-31', '2027-01-31', '2027-02-28', '2027-03-05'], array_slice(array_column($outlook['payments'], 'date'), 0, 4));
        // 11 dní decembra, päť celých mesiacov a 20 dní júna po 300 € na mesiac
        $this->assertEqualsWithDelta(300 * (11 / 31 + 5 + 20 / 30), array_sum($f['spend']), 0.05);
    }

    public function test_the_lowest_point_is_the_day_before_the_money_comes(): void
    {
        $this->seasonalYear();
        $this->account->update(['balance' => 250]);

        $lowest = app(OutlookService::class)->forUser($this->user)['lowest'];

        $this->assertSame('2027-01-09', $lowest['date']);
        $this->assertEqualsWithDelta(250 - 300 * (11 + 9) / 31, $lowest['balance'], 0.02);
    }

    public function test_a_one_off_does_not_haunt_every_month_ahead(): void
    {
        $this->seasonalYear();
        $this->user->update(['reserve_profile' => ['months' => 4]]);
        $dentist = $this->txn('2026-05-18', 2_400, $this->category('Zdravie'), ['note' => 'Strojček']);
        $habits = fn () => app(OutlookService::class)->habits($this->user->fresh());

        $this->assertSame(300.0, $habits()['everyday']);
        $this->assertSame(300.0, app(OutlookService::class)->afterSchool($this->user)['everyday']);
        $this->assertCount(1, $habits()['one_offs']);
        $this->assertFalse($habits()['one_offs'][0]['recurring']);

        // „opakuje sa" ho vráti do priemeru, aj v Rezerve
        $this->actingAs($this->user)->post('/outlook/one-off', ['id' => $dentist->id, 'recurring' => true])->assertRedirect();
        $this->assertSame(500.0, $habits()['everyday']);
        $this->assertTrue($habits()['one_offs'][0]['recurring']);
        $this->assertEquals(['months' => 4, 'recurring_transaction_ids' => [$dentist->id]], $this->user->fresh()->reserve_profile);

        $this->actingAs($this->user->fresh())->post('/outlook/one-off', ['id' => $dentist->id, 'recurring' => false]);
        $this->assertSame(300.0, $habits()['everyday']);
    }

    public function test_only_own_expenses_can_be_marked_as_repeating(): void
    {
        $this->seasonalYear();
        $foreign = $this->txn('2026-05-18', 2_400);

        $this->actingAs(User::factory()->create())->post('/outlook/one-off', ['id' => $foreign->id, 'recurring' => true])->assertSessionHasErrors('id');
    }

    public function test_a_payment_known_by_date_is_not_in_everyday_spending_too(): void
    {
        $this->seasonalYear();
        $netflix = Subscription::create(['user_id' => $this->user->id, 'name' => 'Netflix', 'amount' => 12, 'cycle' => 'monthly', 'next_payment' => '2027-01-03', 'color' => '#e8544e']);
        $this->txn('2026-10-03', 12, null, ['note' => 'Netflix']);                                              // zapísané rukou
        $this->txn('2026-11-03', 12, null, ['source' => 'subscription', 'source_id' => $netflix->id]);          // zaúčtovala appka
        $this->txn('2026-11-04', 200, null, ['source' => 'loan']);
        $this->txn('2026-11-05', 120, null, ['note' => 'Oprava bicykla']);                                       // jednorazovka ostáva
        $event = Event::create(['user_id' => $this->user->id, 'name' => 'Dublin', 'starts_on' => '2026-05-01', 'ends_on' => '2026-05-05', 'color' => '#111111']);
        $this->txn('2026-05-02', 600, null, ['event_id' => $event->id]);

        $habits = app(OutlookService::class)->habits($this->user);
        $this->assertSame(310.0, $habits['everyday']);
        $this->assertSame(50.0, $habits['events']);
    }

    public function test_investing_follows_the_income(): void
    {
        $this->seasonalYear();
        $etf = $this->category('ETF', 'expense', ['is_savings' => true]);
        $this->txn('2026-07-12', 900, $etf);

        $outlook = app(OutlookService::class)->forUser($this->user);
        // 900 z 9 000 €
        $this->assertSame(0.1, $outlook['habits']['invest_share']);
        $this->assertSame(300.0, $outlook['habits']['everyday']);
        $this->assertEqualsWithDelta(400, array_sum($outlook['flows']['invest']), 0.01);
    }

    public function test_a_loan_ends_when_it_is_paid_off(): void
    {
        $this->seasonalYear();
        Loan::create(['user_id' => $this->user->id, 'kind' => 'owe', 'name' => 'Lízing', 'balance' => 250, 'principal' => 5_000, 'payment' => 100, 'rate' => 0, 'next_payment' => '2027-01-15', 'color' => '#4c8dff']);

        $loans = array_filter(app(OutlookService::class)->forUser($this->user)['payments'], fn ($p) => $p['kind'] === 'loan');
        $this->assertSame([100.0, 100.0, 50.0], array_values(array_column($loans, 'amount')));
    }

    public function test_a_planned_event_takes_what_is_left_of_its_budget(): void
    {
        $this->seasonalYear();
        $event = Event::create(['user_id' => $this->user->id, 'name' => 'Lyžovačka', 'starts_on' => '2027-02-01', 'ends_on' => '2027-02-05', 'budget' => 400, 'color' => '#111111']);
        $this->txn('2026-12-05', 150, null, ['event_id' => $event->id]);

        $payments = collect(app(OutlookService::class)->forUser($this->user)['payments']);
        $this->assertSame(['date' => '2027-02-01', 'name' => 'Lyžovačka', 'amount' => 250.0, 'kind' => 'event', 'yearly' => false], $payments->firstWhere('kind', 'event'));
    }

    public function test_a_goal_that_will_not_fit_says_how_much_is_missing_and_when_it_will(): void
    {
        $this->seasonalYear();
        $this->account->update(['balance' => 500]);
        $this->goal(900, '2027-02-28', 100);
        $this->goal(200, '2027-06-30');

        $goals = app(OutlookService::class)->forUser($this->user)['goals'];

        // 28. 2. bude na účtoch 500 + 2 × 500 − míňanie, potrebných je 900 €
        $balance = 1_500 - 300 * (11 / 31 + 2);
        $this->assertEqualsWithDelta(max(0, 900 - $balance), $goals[0]['missing'], 0.05);
        $this->assertSame('2027-03-10', $goals[0]['ready_on']);
        $this->assertSame(0.0, $goals[1]['missing']);
    }

    // ── Po škole a stránka ──────────────────────────────────────────────

    // ── Mesačný plán na Prehľade ────────────────────────────────────────

    public function test_the_monthly_plan_expects_the_same_month_a_year_ago(): void
    {
        $this->seasonalYear();
        $plan = fn () => app(SpendingPlanService::class)->current($this->user->fresh());

        // december už prišiel, nič sa neodhaduje
        $this->assertSame(500.0, $plan()['income']);
        $this->assertFalse($plan()['incomeIsEstimate']);

        // jún pred výplatou: vlani 1 500 €, hoci posledné mesiace boli po 500 €
        $this->travelTo(CarbonImmutable::parse('2027-06-03 12:00'));
        $this->assertSame(1_500.0, $plan()['income']);
        $this->assertTrue($plan()['incomeIsEstimate']);

        // pevný príjem z Nastavení má prednosť
        $this->user->update(['monthly_income' => 800]);
        $this->assertSame(800.0, $plan()['income']);
    }

    public function test_a_small_amount_does_not_close_the_month(): void
    {
        $this->seasonalYear();
        $this->travelTo(CarbonImmutable::parse('2027-06-15 12:00'));
        $this->txn('2027-06-12', 20, $this->salary);
        $june = fn () => app(IncomeForecast::class)->forUser($this->user, 0)['months'][0];

        $this->assertSame(1_480.0, $june()['rest']);
        $this->txn('2027-06-14', 700, $this->salary);
        $this->assertSame(0.0, $june()['rest']);
        $this->assertSame(720.0, $june()['expected']);
    }

    public function test_a_month_without_income_still_has_a_plan(): void
    {
        $this->seasonalYear();
        $this->user->transactions()->where('type', 'income')->whereDate('date', '2026-02-10')->delete();
        $this->travelTo(CarbonImmutable::parse('2027-02-05 12:00'));

        $plan = app(SpendingPlanService::class)->current($this->user);
        $this->assertSame(0.0, $plan['income']);
        $this->assertTrue($plan['configured']);
    }

    public function test_money_put_aside_cannot_be_spent_again(): void
    {
        $this->seasonalYear();
        $goal = $this->goal(400, '2027-06-30');
        $plan = fn () => app(SpendingPlanService::class)->current($this->user->fresh());
        $share = $plan()['goals'];
        $this->assertGreaterThan(0, $share);

        // odložené presne podľa rady: na míňanie zostáva rovnako
        $this->actingAs($this->user)->post('/goals/deposit', ['items' => [['id' => $goal->id, 'amount' => $share]]]);
        $this->assertSame($share, $plan()['goals']);

        // aj keď sa cieľ naplní, peniaze z tohto mesiaca sú preč
        $this->actingAs($this->user)->post('/goals/deposit', ['items' => [['id' => $goal->id, 'amount' => 400 - $share]]]);
        $this->assertSame('done', app(GoalPlanService::class)->forUser($this->user->fresh())[0]['status']);
        $this->assertSame(400.0, $plan()['goals']);

        // ďalší mesiac začína odznova
        $this->travelTo(CarbonImmutable::parse('2027-01-02 12:00'));
        $this->assertSame(0.0, $plan()['goals']);
    }

    // ── Po škole a stránka ──────────────────────────────────────────────

    public function test_life_after_school_replaces_todays_housing(): void
    {
        $this->seasonalYear();
        $housing = $this->category('Bývanie');
        $this->txn('2026-06-02', 120, $this->category('Energie', 'expense', ['parent_id' => $housing->id]));
        $this->user->update(['retire_housing' => 550, 'retire_contribution' => ['later_income' => 1_400]]);

        $after = app(OutlookService::class)->afterSchool($this->user);
        $this->assertSame(['value' => 1_400.0, 'source' => 'retirement'], $after['income']);
        $this->assertSame(['value' => 550.0, 'source' => 'retirement'], $after['housing']);
        $this->assertSame(300.0, $after['everyday']);

        $this->actingAs($this->user)->post('/outlook/after', ['income' => 1_300, 'housing' => 450, 'extra' => 80])->assertRedirect();
        $after = app(OutlookService::class)->afterSchool($this->user->fresh());
        $this->assertSame(['value' => 1_300.0, 'source' => 'own'], $after['income']);
        $this->assertSame(80.0, $after['extra']);
        // plán v Dôchodku ostáva, aký bol
        $this->assertSame('550.00', $this->user->fresh()->retire_housing);
    }

    public function test_the_page_responds_with_and_without_data(): void
    {
        $this->actingAs($this->user)->get('/outlook')->assertOk()
            ->assertInertia(fn ($page) => $page->component('gros/Outlook')->where('outlook.has_data', false)->where('lastIncome', null));

        $this->seasonalYear();
        $this->goal(400, '2030-06-30');
        $this->actingAs($this->user)->get('/outlook')->assertOk()
            ->assertInertia(fn ($page) => $page->where('outlook.has_data', true)->where('lastIncome.amount', 500)->has('outlook.income.months', 7)->has('outlook.goals', 1));
    }

    public function test_own_months_survive_saving_the_other_part(): void
    {
        $this->actingAs($this->user)->post('/outlook/income', ['month' => '2027-01', 'amount' => 900]);
        $this->actingAs($this->user->fresh())->post('/outlook/after', ['income' => 1_300, 'housing' => 450, 'extra' => 0]);

        $this->assertEquals(['2027-01' => 900], $this->user->fresh()->outlook['income']);
        $this->assertEquals(1_300, $this->user->fresh()->outlook['after']['income']);
    }
}
