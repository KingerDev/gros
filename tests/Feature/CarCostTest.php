<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Category;
use App\Models\Loan;
use App\Models\Subscription;
use App\Models\Transaction;
use App\Models\User;
use App\Services\CarCostService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Skutočný mesačný náklad auta: úrok, strata hodnoty a prevádzka, nie splátka. */
class CarCostTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Account $account;

    /** @var array<string, Category> */
    protected array $categories = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-20 12:00'));
        $this->user = User::factory()->create();
        $this->account = Account::create(['user_id' => $this->user->id, 'name' => 'Bežný', 'type' => 'cash', 'balance' => 1_000, 'color' => '#4c8dff']);
        $group = $this->category('Vozidlo');
        foreach (['Lízing', 'Pohonné hmoty', 'Poistenie vozidla'] as $name) {
            $this->category($name, $group->id);
        }
    }

    protected function category(string $name, ?int $parent = null): Category
    {
        return $this->categories[$name] = Category::create(['user_id' => $this->user->id, 'name' => $name, 'type' => 'expense', 'color' => '#111111', 'parent_id' => $parent]);
    }

    protected function txn(string $date, float $amount, string $category, array $extra = []): void
    {
        Transaction::create($extra + [
            'user_id' => $this->user->id, 'account_id' => $this->account->id, 'category_id' => $this->categories[$category]->id,
            'type' => 'expense', 'amount' => $amount, 'date' => $date,
        ]);
    }

    protected function leasing(array $extra = []): Loan
    {
        return Loan::create($extra + [
            'user_id' => $this->user->id, 'category_id' => $this->categories['Lízing']->id, 'kind' => 'owe', 'name' => 'Octavia',
            'balance' => 9_000, 'principal' => 12_000, 'payment' => 250, 'rate' => 6, 'next_payment' => '2027-01-05',
            'started_at' => '2025-12-01', 'asset_value' => 12_000, 'asset_valued_at' => '2025-12-01', 'asset_depreciation' => 10, 'color' => '#4c8dff',
        ]);
    }

    public function test_the_real_cost_is_interest_depreciation_and_running_costs(): void
    {
        $this->leasing();
        foreach (range(0, 11) as $i) {
            $month = CarbonImmutable::parse('2025-12-01')->addMonths($i);
            $this->txn($month->day(5)->toDateString(), 250, 'Lízing', ['source' => 'loan']);
            $this->txn($month->day(9)->toDateString(), 80, 'Pohonné hmoty');
        }
        $this->txn('2025-12-01', 3_000, 'Lízing');       // akontácia je cena auta, nie prevádzka
        $this->txn('2026-12-03', 500, 'Pohonné hmoty');  // rozbehnutý mesiac sa neráta

        $car = app(CarCostService::class)->forUser($this->user);

        $this->assertSame(12, $car['months']);
        $this->assertSame(80.0, $car['running_total']);
        // 10 % z 12 000 € za rok
        $this->assertEqualsWithDelta(100, $car['depreciation'], 0.2);
        // 0,5 % mesačne zo zostatku, ktorý za rok klesol z ~11 400 na 9 000 €
        $this->assertEqualsWithDelta(51.4, $car['interest'], 0.5);
        $this->assertEqualsWithDelta($car['interest'] + $car['depreciation'] + 80, $car['real'], 0.02);
        $this->assertSame(330.0, $car['cash_out']);
        $this->assertCount(12, $car['by_month']);
        $this->assertEqualsWithDelta($car['loan']['value'] - 9_000, $car['loan']['equity'], 0.01);
    }

    public function test_a_yearly_insurance_counts_as_a_twelfth(): void
    {
        $this->leasing(['started_at' => '2026-08-15', 'asset_valued_at' => '2026-08-15']);
        $insurance = Subscription::create(['user_id' => $this->user->id, 'category_id' => $this->categories['Poistenie vozidla']->id, 'name' => 'PZP', 'amount' => 240, 'cycle' => 'yearly', 'next_payment' => '2027-09-01', 'color' => '#e8544e']);
        $this->txn('2026-09-01', 240, 'Poistenie vozidla', ['source' => 'subscription', 'source_id' => $insurance->id]);

        $car = app(CarCostService::class)->forUser($this->user);

        // mesiac kúpy je neúplný: september až november
        $this->assertSame(3, $car['months']);
        $this->assertSame(20.0, $car['running_total']);
    }

    public function test_an_insurance_paid_by_hand_is_not_counted_twice(): void
    {
        $this->leasing();
        Subscription::create(['user_id' => $this->user->id, 'category_id' => $this->categories['Poistenie vozidla']->id, 'name' => 'PZP', 'amount' => 240, 'cycle' => 'yearly', 'next_payment' => '2027-03-12', 'color' => '#e8544e']);
        $this->txn('2026-03-12', 228, 'Poistenie vozidla', ['note' => 'Poistka']);

        $this->assertSame(20.0, app(CarCostService::class)->forUser($this->user)['running_total']);
    }

    public function test_a_car_without_a_loan_shows_running_costs_only(): void
    {
        $this->txn('2026-10-01', 90, 'Pohonné hmoty');
        $this->txn('2026-11-09', 60, 'Pohonné hmoty');

        $car = app(CarCostService::class)->forUser($this->user);

        $this->assertSame([2, 75.0, 75.0, null], [$car['months'], $car['real'], $car['cash_out'], $car['loan']]);
    }

    public function test_a_loan_without_a_category_is_found_by_its_name(): void
    {
        $this->leasing(['category_id' => null, 'name' => 'Lízing Octavia']);
        $this->assertSame('Lízing Octavia', app(CarCostService::class)->forUser($this->user)['loan']['name']);
    }

    public function test_the_page_responds_without_a_car(): void
    {
        Loan::create(['user_id' => $this->user->id, 'kind' => 'owe', 'name' => 'Hypotéka', 'balance' => 50_000, 'principal' => 60_000, 'payment' => 300, 'rate' => 4, 'next_payment' => '2027-01-05', 'started_at' => '2024-01-01', 'color' => '#4c8dff']);

        $this->actingAs($this->user)->get('/car')->assertOk()
            ->assertInertia(fn ($page) => $page->component('gros/Car')->where('car.has_data', false));
    }
}
