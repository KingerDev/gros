<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AccountHistoryService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Zostatky účtov spätne: dnešný zostatok mínus to, čo sa odvtedy pohlo.
 */
class AccountHistoryTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Account $main;

    protected Account $savings;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->main = $this->user->accounts()->create(['name' => 'Bežný', 'type' => 'bank', 'balance' => 1_000]);
        $this->savings = $this->user->accounts()->create(['name' => 'Sporiaci', 'type' => 'savings', 'balance' => 500]);
    }

    protected function txn(string $type, float $amount, int $daysAgo, ?int $to = null): Transaction
    {
        return $this->user->transactions()->create([
            'account_id' => $this->main->id, 'to_account_id' => $to, 'type' => $type, 'amount' => $amount,
            'date' => CarbonImmutable::today()->subDays($daysAgo)->toDateString(),
        ]);
    }

    public function test_balances_are_walked_back_week_by_week(): void
    {
        $this->txn('expense', 50, 0);
        $this->txn('expense', 30, 6);
        $this->txn('income', 400, 7);

        $series = app(AccountHistoryService::class)->weekly($this->user, 3)[$this->main->id];

        // dnes 1000, pred týždňom +80 späť, pred dvoma týždňami bez príjmu
        $this->assertSame([680.0, 680.0, 1080.0, 1000.0], $series);
    }

    public function test_a_transfer_moves_both_accounts(): void
    {
        $this->txn('transfer', 200, 3, $this->savings->id);

        $history = app(AccountHistoryService::class)->weekly($this->user, 1);

        $this->assertSame([1200.0, 1000.0], $history[$this->main->id]);
        $this->assertSame([300.0, 500.0], $history[$this->savings->id]);
    }

    public function test_the_accounts_page_gets_only_own_accounts(): void
    {
        $other = User::factory()->create();
        $foreign = $other->accounts()->create(['name' => 'Cudzí', 'type' => 'bank', 'balance' => 9]);

        $this->actingAs($this->user)->get('/accounts')->assertInertia(fn (Assert $page) => $page
            ->has('history.'.$this->main->id, 13)
            ->has('history.'.$this->savings->id)
            ->missing('history.'.$foreign->id)
        );
    }

    /** ⌘K zapisuje na účet, z ktorého sa naposledy platilo. */
    public function test_quick_entry_defaults_to_the_last_used_account(): void
    {
        $this->actingAs($this->user);
        $this->get('/accounts')->assertInertia(fn (Assert $page) => $page
            ->has('quick.accounts', 2)
            ->where('quick.accountId', $this->main->id)
        );

        $this->user->transactions()->create([
            'account_id' => $this->savings->id, 'type' => 'expense', 'amount' => 5, 'date' => CarbonImmutable::today()->toDateString(),
        ]);
        $this->get('/accounts')->assertInertia(fn (Assert $page) => $page->where('quick.accountId', $this->savings->id));
    }

    public function test_quick_entry_without_accounts_has_nothing_to_offer(): void
    {
        $this->actingAs(User::factory()->create())->get('/accounts')->assertInertia(fn (Assert $page) => $page
            ->has('quick.accounts', 0)
            ->where('quick.accountId', null)
        );
    }
}
