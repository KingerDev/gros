<?php

namespace Tests\Feature;

use App\Models\Budget;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class BudgetCategoriesTest extends TestCase
{
    use RefreshDatabase;

    public function test_budget_can_cover_several_categories(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $account = $user->accounts()->create(['name' => 'Účet', 'type' => 'bank', 'balance' => 0]);
        $bar = $user->categories()->create(['name' => 'Bar', 'type' => 'expense', 'color' => '#f00']);
        $kino = $user->categories()->create(['name' => 'Kino', 'type' => 'expense', 'color' => '#0f0']);
        $food = $user->categories()->create(['name' => 'Jedlo', 'type' => 'expense', 'color' => '#00f']);
        foreach ([[$bar, 30], [$kino, 20], [$food, 100]] as [$c, $amount]) {
            $user->transactions()->create(['account_id' => $account->id, 'type' => 'expense', 'amount' => $amount, 'category_id' => $c->id, 'date' => now()->toDateString()]);
        }

        $this->post('/budgets', ['category_ids' => [$bar->id, $kino->id], 'name' => 'Zábava', 'limit_amount' => 80, 'period' => 'month'])
            ->assertSessionHasNoErrors();

        $budget = Budget::sole();
        $this->assertSame($bar->id, $budget->category_id);
        $this->assertSame('Zábava', $budget->name);

        $this->get('/budgets')->assertInertia(fn (Assert $page) => $page
            ->where('budgets.0.spent', 50)
            ->where('budgets.0.category_ids', [$bar->id, $kino->id])
            ->where('budgets.0.name', 'Zábava')
        );
        $this->getJson("/budgets/{$budget->id}/transactions")->assertJsonCount(2, 'transactions');

        // jedna kategória → názov sa neukladá, berie sa z kategórie
        $this->put("/budgets/{$budget->id}", ['category_ids' => [$food->id], 'name' => 'X', 'limit_amount' => 80, 'period' => 'month'])
            ->assertSessionHasNoErrors();
        $this->assertNull($budget->fresh()->name);
        $this->assertSame([$food->id], $budget->fresh()->categoryIds());
    }

    public function test_foreign_or_income_categories_are_rejected(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create()->categories()->create(['name' => 'Cudzia', 'type' => 'expense', 'color' => '#f00']);
        $salary = $user->categories()->create(['name' => 'Výplata', 'type' => 'income', 'color' => '#0f0']);

        $this->actingAs($user)->post('/budgets', ['category_ids' => [$other->id], 'limit_amount' => 10, 'period' => 'month'])
            ->assertSessionHasErrors('category_ids.0');
        $this->post('/budgets', ['category_ids' => [$salary->id], 'limit_amount' => 10, 'period' => 'month'])
            ->assertSessionHasErrors('category_ids.0');
        $this->post('/budgets', ['category_ids' => [], 'limit_amount' => 10, 'period' => 'month'])
            ->assertSessionHasErrors('category_ids');
        $this->assertSame(0, Budget::count());
    }

    public function test_deleting_main_category_keeps_multi_category_budget(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $bar = $user->categories()->create(['name' => 'Bar', 'type' => 'expense', 'color' => '#f00']);
        $kino = $user->categories()->create(['name' => 'Kino', 'type' => 'expense', 'color' => '#0f0']);
        $this->post('/budgets', ['category_ids' => [$bar->id, $kino->id], 'limit_amount' => 80, 'period' => 'month']);

        $this->delete("/categories/{$bar->id}");

        $budget = Budget::sole();
        $this->assertSame($kino->id, $budget->category_id);
        $this->assertSame([$kino->id], $budget->categoryIds());
    }

    public function test_old_single_category_payload_still_works(): void
    {
        $user = User::factory()->create();
        $bar = $user->categories()->create(['name' => 'Bar', 'type' => 'expense', 'color' => '#f00']);

        $this->actingAs($user)->post('/budgets', ['category_id' => $bar->id, 'limit_amount' => 80, 'period' => 'month'])
            ->assertSessionHasNoErrors();
        $this->assertSame([$bar->id], Budget::sole()->categoryIds());
    }
}
