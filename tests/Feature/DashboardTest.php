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
