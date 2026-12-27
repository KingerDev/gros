<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\Event;
use App\Models\Receipt;
use App\Models\ReceiptItem;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AnalyticsService;
use App\Services\AttentionService;
use App\Services\CategorySuggester;
use App\Services\FinanceService;
use App\Services\Receipts\ReceiptItemAnalytics;
use App\Services\Receipts\SplitSuggester;
use App\Services\SpendingPlanService;
use App\Services\WeeklySummaryService;
use App\Services\WrappedService;
use App\Support\Period;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class SplitTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Account $account;

    protected Category $shopping;

    protected Category $electronics;

    protected Category $drugstore;

    protected Category $gifts;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-16 12:00:00');
        Storage::fake('local');

        $this->user = User::factory()->create();
        $this->account = Account::create(['user_id' => $this->user->id, 'name' => 'Bežný', 'type' => 'cash', 'balance' => 1000, 'color' => '#4c8dff']);
        $this->shopping = $this->category('Nákupy');
        $this->electronics = $this->category('Elektronika, príslušenstvo', $this->shopping);
        $this->drugstore = $this->category('Drogéria', $this->shopping);
        $this->gifts = $this->category('Darčeky, radosť', $this->shopping);
    }

    protected function category(string $name, ?Category $parent = null, string $type = 'expense'): Category
    {
        return Category::create(['user_id' => $this->user->id, 'parent_id' => $parent?->id, 'name' => $name, 'type' => $type, 'color' => '#e8544e', 'icon' => 'x', 'position' => 1]);
    }

    /** @param  array<string, mixed>  $attrs */
    protected function expense(array $attrs = []): Transaction
    {
        return Transaction::create(array_merge([
            'user_id' => $this->user->id, 'account_id' => $this->account->id, 'category_id' => $this->shopping->id,
            'type' => 'expense', 'amount' => 165, 'date' => '2026-12-10', 'note' => 'Alza',
        ], $attrs));
    }

    /**
     * Objednávka z Alzy: elektronika 120, drogéria 15, darček 30.
     *
     * @return list<array<string, mixed>>
     */
    protected function alza(): array
    {
        return [
            ['category_id' => $this->electronics->id, 'amount' => 120, 'split_note' => 'slúchadlá'],
            ['category_id' => $this->drugstore->id, 'amount' => 15],
            ['category_id' => $this->gifts->id, 'amount' => 30, 'split_note' => 'pre mamu'],
        ];
    }

    /** @param  array<string, mixed>  $override */
    protected function payload(array $override = []): array
    {
        return array_merge([
            'type' => 'expense', 'account_id' => $this->account->id, 'amount' => 165, 'date' => '2026-12-10', 'note' => 'Alza', 'parts' => $this->alza(),
        ], $override);
    }

    /** Zapíše rozdelenú objednávku a vráti jej prvú časť. */
    protected function order(array $override = []): Transaction
    {
        $this->actingAs($this->user)->post('/transactions', $this->payload($override))->assertSessionHasNoErrors();

        return Transaction::whereColumn('id', 'split_id')->latest('id')->firstOrFail();
    }

    protected function balance(): float
    {
        return (float) $this->account->fresh()->balance;
    }

    protected function december(): Period
    {
        return new Period('month', CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-12-31'), 'December 2026', '2026-12');
    }

    /** @return array<int, array{id: int, category_id: int, amount: float}> */
    protected function partsOf(Transaction $head): array
    {
        return Transaction::where('split_id', $head->id)->orderBy('id')->get()
            ->map(fn ($t) => ['id' => $t->id, 'category_id' => $t->category_id, 'amount' => (float) $t->amount])->all();
    }

    /** @param  list<array{0: string, 1: string, 2: float, 3?: string}>  $items  názov, kategória, suma, druh */
    protected function receipt(?Transaction $t, array $items): Receipt
    {
        $receipt = Receipt::create([
            'user_id' => $this->user->id, 'transaction_id' => $t?->id, 'merchant' => 'Alza', 'issued_at' => '2026-12-10 10:00:00',
            'total' => array_sum(array_column($items, 2)), 'file_path' => 'receipts/'.uniqid().'.pdf', 'status' => 'ok',
        ]);
        foreach ($items as $i => [$name, $category, $total]) {
            $receipt->items()->create([
                'position' => $i, 'raw_name' => mb_strtoupper($name), 'name' => $name, 'category' => $category, 'kind' => $items[$i][3] ?? 'item',
                'quantity' => 1, 'unit_price' => $total, 'total' => $total,
            ]);
        }

        return $receipt->load('items');
    }

    public function test_new_order_is_split_into_categories_and_leaves_the_account_once(): void
    {
        $head = $this->order();

        $this->assertSame(835.0, $this->balance());
        $parts = Transaction::where('split_id', $head->id)->orderBy('id')->get();
        $this->assertSame([120.0, 15.0, 30.0], $parts->map(fn ($t) => (float) $t->amount)->all());
        $this->assertSame(['Alza'], $parts->pluck('note')->unique()->all());
        $this->assertSame('Alza · slúchadlá', $head->label());

        $byCategory = app(AnalyticsService::class)->byCategory($this->user, $this->december(), 'expense');
        $this->assertSame([$this->shopping->id], $byCategory->pluck('category_id')->all());
        $this->assertSame(165.0, $byCategory[0]['amount']);
        $this->assertSame([120.0, 30.0, 15.0], array_column($byCategory[0]['children'], 'amount'));
    }

    public function test_budget_of_a_subcategory_sees_only_its_part(): void
    {
        $budget = Budget::create(['user_id' => $this->user->id, 'category_id' => $this->drugstore->id, 'limit_amount' => 50, 'period' => 'month']);
        $budget->categories()->sync([$this->drugstore->id]);
        $this->order();

        $this->assertSame(15.0, app(FinanceService::class)->budgetProgress($this->user)[0]['spent']);
    }

    public function test_lists_show_the_order_as_one_row_with_parts(): void
    {
        $older = $this->order();
        $newer = $this->expense(['amount' => 5, 'note' => 'Káva']);

        $this->actingAs($this->user)->get('/transactions?period=month&ref=2026-12')->assertInertia(fn (AssertableInertia $p) => $p
            ->has('transactions', 2)
            ->where('transactions.0.id', $newer->id)
            ->missing('transactions.0.parts')
            ->where('transactions.1.id', $older->id)
            ->where('transactions.1.amount', '165.00')
            ->where('transactions.1.net_amount', 165)
            // kategória najväčšej časti
            ->where('transactions.1.category_id', $this->electronics->id)
            ->has('transactions.1.parts', 3)
            ->where('transactions.1.parts.2.split_note', 'pre mamu'));

        $this->actingAs($this->user)->get("/accounts/{$this->account->id}")->assertInertia(fn (AssertableInertia $p) => $p
            ->has('transactions', 2)
            ->where('expense', 170));
    }

    public function test_existing_expense_can_be_split_edited_and_joined_back(): void
    {
        $t = $this->expense();
        $this->account->update(['balance' => 835]);

        $this->actingAs($this->user)->put("/transactions/{$t->id}", $this->payload())->assertSessionHasNoErrors();
        $this->assertSame(835.0, $this->balance());
        $parts = $this->partsOf($t);
        $this->assertSame($t->id, $parts[0]['id']);
        $this->assertCount(3, $parts);

        // druhá časť preč, tretia väčšia; dátum a účet sa menia pri všetkých
        $savings = Account::create(['user_id' => $this->user->id, 'name' => 'Druhý', 'type' => 'cash', 'balance' => 500, 'color' => '#4c8dff']);
        $this->actingAs($this->user)->put("/transactions/{$t->id}", $this->payload([
            'account_id' => $savings->id, 'date' => '2026-12-11', 'amount' => 170,
            'parts' => [['id' => $parts[0]['id'], 'category_id' => $this->electronics->id, 'amount' => 120], ['id' => $parts[2]['id'], 'category_id' => $this->gifts->id, 'amount' => 50]],
        ]))->assertSessionHasNoErrors();
        $this->assertSame([[$parts[0]['id'], 120.0], [$parts[2]['id'], 50.0]], array_map(fn ($p) => [$p['id'], $p['amount']], $this->partsOf($t)));
        $this->assertSame(1000.0, $this->balance());
        $this->assertSame(330.0, (float) $savings->fresh()->balance);
        $this->assertSame(['2026-12-11'], Transaction::where('split_id', $t->id)->get()->map(fn ($x) => $x->date->toDateString())->unique()->all());

        // prázdne časti = znova jedna transakcia
        $this->actingAs($this->user)->put("/transactions/{$t->id}", $this->payload(['account_id' => $savings->id, 'amount' => 170, 'category_id' => $this->shopping->id, 'parts' => []]))
            ->assertSessionHasNoErrors();
        $this->assertSame(1, Transaction::count());
        $this->assertNull($t->fresh()->split_id);
        $this->assertSame(170.0, (float) $t->fresh()->amount);
        $this->assertSame(330.0, (float) $savings->fresh()->balance);
    }

    public function test_income_turned_into_a_split_expense_keeps_the_balance_right(): void
    {
        $t = $this->expense(['type' => 'income', 'category_id' => $this->category('Výplata', null, 'income')->id, 'amount' => 100]);
        $this->account->update(['balance' => 1100]);

        $this->actingAs($this->user)->put("/transactions/{$t->id}", $this->payload())->assertSessionHasNoErrors();

        $this->assertSame(835.0, $this->balance());
        $this->assertCount(3, $this->partsOf($t));

        // a späť na príjem: z častí je znova jedna transakcia
        $this->put("/transactions/{$t->id}", ['type' => 'income', 'account_id' => $this->account->id, 'category_id' => Category::where('type', 'income')->value('id'), 'amount' => 100, 'date' => '2026-12-10'])
            ->assertSessionHasNoErrors();
        $this->assertSame(1100.0, $this->balance());
        $this->assertSame(1, Transaction::count());
    }

    public function test_first_part_can_be_removed_without_losing_the_receipt(): void
    {
        $head = $this->order();
        $receipt = $this->receipt($head, [['Slúchadlá', 'tv_audio', 120], ['Šampón', 'vlasy', 45]]);
        $parts = $this->partsOf($head);

        $this->actingAs($this->user)->put("/transactions/{$head->id}", $this->payload([
            'parts' => [['id' => $parts[1]['id'], 'category_id' => $this->drugstore->id, 'amount' => 100], ['id' => $parts[2]['id'], 'category_id' => $this->gifts->id, 'amount' => 65]],
        ]))->assertSessionHasNoErrors();

        $this->assertSame([[$this->drugstore->id, 100.0], [$this->gifts->id, 65.0]], array_map(fn ($p) => [$p['category_id'], $p['amount']], $this->partsOf($head)));
        $this->assertSame($head->id, $receipt->fresh()->transaction_id);
        $this->assertSame(835.0, $this->balance());
    }

    public function test_parts_must_add_up_and_belong_to_the_user(): void
    {
        $foreign = Category::create(['user_id' => User::factory()->create()->id, 'name' => 'Cudzia', 'type' => 'expense', 'color' => '#e8544e', 'icon' => 'x', 'position' => 1]);
        $income = $this->category('Výplata', null, 'income');
        $this->actingAs($this->user);

        $this->post('/transactions', $this->payload(['amount' => 170]))->assertSessionHasErrors('parts');
        foreach ([$foreign, $income] as $category) {
            $this->post('/transactions', $this->payload(['parts' => [['category_id' => $category->id, 'amount' => 100], ['category_id' => $this->gifts->id, 'amount' => 65]]]))
                ->assertSessionHasErrors('parts.0.category_id');
        }
        $this->post('/transactions', $this->payload(['parts' => [['category_id' => $this->gifts->id, 'amount' => 165], ['category_id' => $this->gifts->id, 'amount' => 0]]]))
            ->assertSessionHasErrors('parts.1.amount');

        $this->assertSame(0, Transaction::count());
        $this->assertSame(1000.0, $this->balance());

        $auto = $this->expense(['source' => 'subscription', 'source_id' => 1]);
        $this->put("/transactions/{$auto->id}", $this->payload())->assertSessionHasErrors('parts');

        // id cudzej transakcie sa ako časť nepoužije
        $other = $this->expense(['amount' => 9, 'note' => 'Iné']);
        $t = $this->expense();
        $this->put("/transactions/{$t->id}", $this->payload(['parts' => [['id' => $t->id, 'category_id' => $this->gifts->id, 'amount' => 100], ['id' => $other->id, 'category_id' => $this->gifts->id, 'amount' => 65]]]))
            ->assertSessionHasNoErrors();
        $this->assertSame(9.0, (float) $other->fresh()->amount);
        $this->assertNull($other->fresh()->split_id);
    }

    public function test_client_without_parts_cannot_break_the_split(): void
    {
        $head = $this->order();
        $plain = ['type' => 'expense', 'account_id' => $this->account->id, 'amount' => 165, 'category_id' => $this->electronics->id, 'date' => '2026-12-12', 'note' => 'Alza.sk'];

        $this->actingAs($this->user)->put("/transactions/{$head->id}", $plain)->assertSessionHasNoErrors();
        $this->assertCount(3, $this->partsOf($head));
        $this->assertSame(['Alza.sk'], Transaction::pluck('note')->unique()->all());
        $this->assertSame('pre mamu', Transaction::where('category_id', $this->gifts->id)->value('split_note'));

        $this->put("/transactions/{$head->id}", ['amount' => 100] + $plain)->assertSessionHasErrors('amount');
        $this->assertSame(835.0, $this->balance());
    }

    public function test_new_parts_keep_the_shop_when_the_request_leaves_it_out(): void
    {
        $t = $this->expense();

        $payload = $this->payload();
        unset($payload['note']);
        $this->actingAs($this->user)->put("/transactions/{$t->id}", $payload)->assertSessionHasNoErrors();

        $this->assertSame(['Alza', 'Alza', 'Alza'], Transaction::pluck('note')->all());
    }

    public function test_refund_lowers_only_the_part_it_came_from(): void
    {
        $head = $this->order();
        $gift = Transaction::where('category_id', $this->gifts->id)->first();

        $this->actingAs($this->user)->post("/transactions/{$gift->id}/refunds", ['amount' => 30, 'account_id' => $this->account->id, 'date' => '2026-12-14'])->assertSessionHasNoErrors();

        $amounts = collect(app(AnalyticsService::class)->byCategory($this->user, $this->december(), 'expense')[0]['children'])->pluck('amount', 'category_id');
        $this->assertSame(0.0, (float) $amounts[$this->gifts->id]);
        $this->assertSame(120.0, $amounts[$this->electronics->id]);

        // časť s vrátením sa nedá zmenšiť ani odobrať
        $parts = $this->partsOf($head);
        $this->put("/transactions/{$head->id}", $this->payload(['parts' => [['id' => $parts[0]['id'], 'category_id' => $this->electronics->id, 'amount' => 150], ['id' => $parts[1]['id'], 'category_id' => $this->drugstore->id, 'amount' => 15]]]))
            ->assertSessionHasErrors('parts');
        $this->assertCount(3, $this->partsOf($head));
        $this->assertSame(865.0, $this->balance());

        // po zrušení rozdelenia patrí vrátenie celej platbe
        $this->put("/transactions/{$head->id}", $this->payload(['category_id' => $this->shopping->id, 'parts' => []]))->assertSessionHasNoErrors();
        $this->assertSame(30.0, (float) $head->fresh()->refunded_amount);
        $this->assertSame($head->id, Transaction::where('type', 'income')->value('refund_for_id'));
        $this->assertSame(865.0, $this->balance());
    }

    public function test_whole_order_is_deleted_excluded_and_assigned_at_once(): void
    {
        $head = $this->order();
        $event = Event::create(['user_id' => $this->user->id, 'name' => 'Vianoce', 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-26', 'color' => '#4c8dff']);
        $this->actingAs($this->user);

        $this->patch('/transactions/event', ['ids' => [$head->id], 'event_id' => $event->id])->assertSessionHas('success', 'Do udalosti „Vianoce" priradené: 1.');
        $this->assertSame(3, Transaction::where('event_id', $event->id)->count());
        $this->get("/events/{$event->id}")->assertInertia(fn (AssertableInertia $p) => $p
            ->where('total', 165)->where('count', 1)->has('transactions', 1)->has('transactions.0.parts', 3)->has('byCategory.0.children', 3));
        $this->getJson("/events/{$event->id}/candidates")->assertJsonCount(1, 'transactions')->assertJsonPath('transactions.0.amount', 165);
        $this->put("/events/{$event->id}/transactions", ['remove' => [$head->id]])->assertSessionHasNoErrors();
        $this->assertSame(0, Transaction::whereNotNull('event_id')->count());

        $this->patch("/transactions/{$head->id}/exclusion", ['excluded_from_analytics' => true, 'exclusion_reason' => 'Firma'])->assertSessionHasNoErrors();
        $this->assertSame(3, Transaction::where('excluded_from_analytics', true)->count());

        $receipt = $this->receipt($head, [['Slúchadlá', 'tv_audio', 165]]);
        $this->delete("/transactions/{$head->id}")->assertSessionHasNoErrors();
        $this->assertSame(0, Transaction::count());
        $this->assertModelMissing($receipt);
        $this->assertSame(1000.0, $this->balance());
    }

    public function test_calculations_about_purchases_see_one_purchase(): void
    {
        $this->order();
        $this->expense(['amount' => 130, 'note' => 'Ikea', 'date' => '2026-12-15']);
        $analytics = app(AnalyticsService::class);

        $merchants = $analytics->topMerchants($this->user, $this->december())->keyBy('merchant');
        $this->assertSame(['merchant' => 'Alza', 'amount' => 165.0, 'count' => 1], $merchants['Alza']);
        $this->assertSame(2, (int) $analytics->summary($this->user, $this->december())['count']);
        $this->assertSame(165.0, $analytics->biggestPayment($this->user->transactions()->analyzed()->where('type', 'expense'))->net_amount);

        $wrapped = app(WrappedService::class)->build($this->user, 2026);
        $this->assertSame(165.0, $wrapped['biggestExpense']['amount']);
        $this->assertSame(2, (int) $wrapped['totals']['count']);

        $this->assertNull(app(CategorySuggester::class)->suggest($this->user, 'Alza', 'expense'));
    }

    public function test_weekly_summary_names_the_whole_order(): void
    {
        $this->order(['date' => '2026-12-15']);
        $this->expense(['amount' => 130, 'note' => 'Ikea', 'date' => '2026-12-15']);

        $top = app(WeeklySummaryService::class)->forUser($this->user)['top'];
        $this->assertSame(['name' => 'Alza', 'amount' => 165.0], $top);
    }

    public function test_regular_payment_stays_regular_when_one_month_is_split(): void
    {
        foreach (['2026-09-05', '2026-10-05', '2026-11-05'] as $date) {
            $this->expense(['amount' => 30, 'note' => 'Orange', 'date' => $date]);
        }
        $this->order(['note' => 'Orange', 'amount' => 30, 'date' => '2026-12-05', 'parts' => [
            ['category_id' => $this->electronics->id, 'amount' => 18], ['category_id' => $this->drugstore->id, 'amount' => 12],
        ]]);

        $december = collect(app(AnalyticsService::class)->fixedVsVariable($this->user)['series'])->firstWhere('ym', '2026-12');
        $this->assertSame([30.0, 0.0], [$december['fixed'], $december['variable']]);

        $regular = collect(app(AttentionService::class)->forUser($this->user))->firstWhere('kind', 'regular');
        $this->assertSame(['Orange', 30.0, 4], [$regular['name'], $regular['amount'], $regular['count']]);

        // predplatné zapísané ručne a rozdelené sa nemá odrátať druhýkrát
        $this->user->subscriptions()->create(['name' => 'Orange', 'amount' => 30, 'cycle' => 'monthly', 'next_payment' => '2027-01-05', 'color' => '#4c8dff']);
        $rows = $this->user->transactions()->whereDate('date', '>=', '2026-12-01')->get();
        $paid = app(SpendingPlanService::class)->subscriptionsPaidByHand($this->user, $rows, CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-12-31'));
        $this->assertEqualsCanonicalizing($rows->pluck('id')->all(), $paid);
    }

    public function test_receipt_covers_the_whole_order(): void
    {
        $head = $this->order();
        $this->receipt($head, [['Slúchadlá', 'tv_audio', 165]]);
        $this->expense(['amount' => 35, 'note' => 'Bez dokladu']);

        $coverage = app(ReceiptItemAnalytics::class)->report($this->user, $this->december())['coverage'];
        $this->assertSame(['transactions' => 2, 'withReceipt' => 1, 'amount' => 200.0, 'amountWithReceipt' => 165.0], $coverage);
    }

    public function test_items_get_suggested_categories(): void
    {
        $receipt = $this->receipt($this->expense(), [
            ['Slúchadlá', 'tv_audio', 120], ['Šampón', 'vlasy', 10], ['Záhada', 'ine', 5], ['Doručenie', 'doprava', 2.9], ['Zľava', 'ine', -3, 'discount'],
        ]);

        $items = $this->actingAs($this->user)->getJson("/receipts/{$receipt->id}/split")->assertOk()->json('items');

        $this->assertSame([$this->electronics->id, $this->drugstore->id, null], array_column(array_slice($items, 0, 3), 'category_id'));
        $this->assertSame([false, false, false, true, true], array_column($items, 'spread'));

        $this->actingAs(User::factory()->create())->getJson("/receipts/{$receipt->id}/split")->assertForbidden();
    }

    public function test_split_by_items_names_the_parts_and_is_remembered(): void
    {
        $receipt = $this->receipt(null, [['Slúchadlá', 'tv_audio', 120], ['Vitamín C', 'vitaminy', 15], ['Lego', 'hracky', 30]]);
        [$phones, $vitamin, $lego] = $receipt->items->pluck('id')->all();
        $health = $this->category('Zdravotná starostlivosť, lekár');

        $head = $this->order(['receipt_id' => $receipt->id, 'parts' => [
            ['category_id' => $this->electronics->id, 'amount' => 120, 'item_ids' => [$phones]],
            ['category_id' => $this->drugstore->id, 'amount' => 15, 'item_ids' => [$vitamin]],
            ['category_id' => $this->gifts->id, 'amount' => 30, 'item_ids' => [$lego]],
        ]]);

        $this->assertSame($head->id, $receipt->fresh()->transaction_id);
        $this->assertSame(['Slúchadlá', 'Vitamín C', 'Lego'], Transaction::orderBy('id')->pluck('split_note')->all());
        $this->assertSame($head->id, ReceiptItem::find($phones)->transaction_id);

        // tá istá vec aj iná z toho istého druhu ide tam, kam ju dal naposledy; darček sa neučí
        $next = $this->receipt($this->expense(['date' => '2026-12-15']), [['Vitamín C', 'vitaminy', 9], ['Horčík', 'vitaminy', 12], ['Lego', 'hracky', 50]]);
        $suggested = array_column(app(SplitSuggester::class)->items($next), 'category_id');
        $this->assertSame([$this->drugstore->id, $this->drugstore->id], array_slice($suggested, 0, 2));
        $this->assertSame($this->shopping->id, $suggested[2]);
        $this->assertNotSame($health->id, $suggested[0]);
    }
}
