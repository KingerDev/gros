<?php

namespace Tests\Feature;

use App\Models\Budget;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_redirected_to_the_login_page()
    {
        $response = $this->get('/dashboard');
        $response->assertRedirect('/login');
    }

    public function test_authenticated_users_can_visit_the_dashboard()
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $response = $this->get('/dashboard');
        $response->assertStatus(200);
    }

    public function test_dashboard_leaves_detail_to_other_pages()
    {
        $this->actingAs(User::factory()->create());

        $this->get('/dashboard')->assertInertia(fn (Assert $page) => $page
            ->component('gros/Dashboard')
            ->has('plan')
            ->has('upcoming')
            ->missing('spendCats')
            ->missing('topExpenses')
            ->missing('history')
            ->missing('savingsRate')
        );
    }

    public function test_focus_panel_is_shared_on_every_page()
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        // bez rozpočtov, cieľov a plánu nie je čo ukázať
        $this->get('/transactions')->assertInertia(fn (Assert $page) => $page->where('focus', null));

        $food = $user->categories()->create(['name' => 'Jedlo', 'type' => 'expense', 'color' => '#f00']);
        Budget::create(['user_id' => $user->id, 'category_id' => $food->id, 'limit_amount' => 100, 'period' => 'month']);
        $user->transactions()->create(['account_id' => $user->accounts()->create(['name' => 'Účet', 'type' => 'bank', 'balance' => 0])->id,
            'type' => 'expense', 'amount' => 150, 'category_id' => $food->id, 'date' => now()->toDateString()]);
        $user->goals()->create(['name' => 'Dovolenka', 'target_amount' => 1_500, 'saved_amount' => 300, 'color' => '#4c8dff']);

        $this->get('/transactions')->assertInertia(fn (Assert $page) => $page
            ->has('focus.budgets', 1)
            ->where('focus.budgets.0.spent', 150)
            ->has('focus.goals', 1)
            ->where('focus.alerts', fn ($n) => $n >= 1)
        );
    }

    public function test_monthly_columns_match_the_figures_of_the_same_month()
    {
        $this->travelTo('2026-12-20');
        $user = User::factory()->create();
        $this->actingAs($user);
        $account = $user->accounts()->create(['name' => 'Účet', 'type' => 'bank', 'balance' => 0]);
        $food = $user->categories()->create(['name' => 'Jedlo', 'type' => 'expense', 'color' => '#f00']);
        $savings = $user->categories()->create(['name' => 'ETF', 'type' => 'expense', 'color' => '#0f0', 'is_savings' => true]);

        $add = fn (string $type, float $amount, string $date, ?int $category = null, float $refunded = 0) => $user->transactions()->create([
            'account_id' => $account->id, 'type' => $type, 'amount' => $amount, 'category_id' => $category, 'date' => $date,
        ])->forceFill(['refunded_amount' => $refunded])->save();
        $add('income', 2_000, '2026-11-05');
        $add('expense', 300, '2026-11-10', $food->id, 50);
        $add('expense', 500, '2026-11-12', $savings->id); // vklad do portfólia nie je výdavok
        $add('expense', 40, '2026-12-31', $food->id);

        $this->get('/dashboard?period=month&ref=2026-11')->assertInertia(fn (Assert $page) => $page
            ->where('stats.income', 2_000)
            ->where('stats.expense', 250)
            ->has('flow', 6)
            ->where('flow.0.ym', '2026-07')
            ->where('flow.4.ym', '2026-11')
            ->where('flow.4.income', 2_000)
            ->where('flow.4.expense', 250)
            ->where('flow.5.expense', 40)
        );
    }

    public function test_monthly_columns_follow_an_older_month()
    {
        $this->travelTo('2026-12-20');
        $this->actingAs(User::factory()->create());

        $this->get('/dashboard?period=month&ref=2025-03')->assertInertia(fn (Assert $page) => $page
            ->where('flow.0.ym', '2025-01')
            ->where('flow.2.ym', '2025-03')
            ->where('flow.5.ym', '2025-06')
        );
        // iný mesiac z toho istého okna stĺpce neposunie
        $this->get('/dashboard?period=month&ref=2025-06')->assertInertia(fn (Assert $page) => $page->where('flow.0.ym', '2025-01'));
        $this->get('/dashboard?period=month&ref=2027-01')->assertInertia(fn (Assert $page) => $page->where('flow.5.ym', '2027-01'));
        $this->get('/dashboard?period=year&ref=2026')->assertInertia(fn (Assert $page) => $page
            ->where('flow.5.ym', '2026-12')
        );
    }

    public function test_yearly_view_lives_in_analytics()
    {
        $this->actingAs(User::factory()->create());

        $this->get('/yoy')->assertRedirect('/analytics#po-rokoch');
        $this->get('/analytics')->assertInertia(fn (Assert $page) => $page
            ->has('years')
            ->missing('opportunityCost')
        );
        // „Oplatí sa?" je už len kalkulačka na jeden nákup
        $this->get('/purchase')->assertInertia(fn (Assert $page) => $page
            ->has('context')
            ->missing('opportunityCost')
        );
    }
}
