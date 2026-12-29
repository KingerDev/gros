<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Category;
use App\Models\Receipt;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Detail účtu: s riadkom sa dá urobiť to isté čo na stránke Transakcie.
 */
class AccountDetailTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Account $account;

    protected Account $savings;

    protected Category $category;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->user = User::factory()->create();
        $this->account = $this->user->accounts()->create(['name' => 'Bežný', 'type' => 'bank', 'balance' => 1_000]);
        $this->savings = $this->user->accounts()->create(['name' => 'Sporiaci', 'type' => 'savings', 'balance' => 500]);
        $this->category = $this->user->categories()->create(['name' => 'Nákupy', 'type' => 'expense', 'color' => '#e8544e', 'icon' => 'x', 'position' => 1]);
    }

    /** @param  array<string, mixed>  $attrs */
    protected function txn(array $attrs = []): Transaction
    {
        return $this->user->transactions()->create($attrs + [
            'account_id' => $this->account->id, 'category_id' => $this->category->id, 'type' => 'expense', 'amount' => 80, 'date' => '2026-12-10', 'note' => 'Alza',
        ]);
    }

    public function test_rows_carry_what_the_actions_need(): void
    {
        $purchase = $this->txn();
        $receipt = Receipt::create(['user_id' => $this->user->id, 'transaction_id' => $purchase->id, 'total' => 80, 'file_path' => 'receipts/x.pdf', 'status' => 'ok']);
        $receipt->items()->create(['position' => 0, 'raw_name' => 'KABEL', 'name' => 'Kábel', 'category' => 'ine', 'kind' => 'item', 'quantity' => 1, 'unit_price' => 80, 'total' => 80]);
        // vrátené na iný účet, než z ktorého sa platilo
        $this->actingAs($this->user)
            ->post("/transactions/{$purchase->id}/refunds", ['amount' => 30, 'account_id' => $this->savings->id, 'date' => '2026-12-12'])
            ->assertSessionHasNoErrors();

        $this->get("/accounts/{$this->account->id}")->assertInertia(fn (Assert $page) => $page
            ->component('gros/AccountDetail')
            ->has('transactions', 1)
            ->where('transactions.0.net_amount', 50)
            ->where('transactions.0.receipt.items.0.name', 'Kábel')
            ->missing('transactions.0.receipt.file_path')
            ->where('transactions.0.refunds.0.account_id', $this->savings->id)
            ->has('receiptlessCategoryIds')
            ->has('itemCategories')
            ->has('itemCategoryGroups')
        );

        // na druhom účte je samotné vrátenie s odkazom na nákup
        $this->get("/accounts/{$this->savings->id}")->assertInertia(fn (Assert $page) => $page
            ->has('transactions', 1)
            ->where('transactions.0.refund_for.id', $purchase->id)
        );
    }

    public function test_actions_return_to_the_account_with_a_new_balance(): void
    {
        $url = "/accounts/{$this->account->id}";
        $kept = $this->txn();
        $deleted = $this->txn(['amount' => 20]);

        $this->actingAs($this->user)->from($url)
            ->patch("/transactions/{$kept->id}/exclusion", ['excluded_from_analytics' => true, 'exclusion_reason' => 'Preplatené firmou'])
            ->assertRedirect($url);
        $this->from($url)->delete("/transactions/{$deleted->id}")->assertRedirect($url);

        $this->get($url)->assertInertia(fn (Assert $page) => $page
            ->has('transactions', 1)
            ->where('transactions.0.excluded_from_analytics', true)
            ->where('account.balance', fn ($balance) => (float) $balance === 1_020.0)
            // vylúčená z analýz, no z účtu odišla
            ->where('expense', 80)
        );
    }
}
