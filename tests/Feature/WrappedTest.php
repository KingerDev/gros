<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WrappedYear;
use App\Services\Assistant\AssistantClient;
use App\Services\Assistant\AssistantException;
use App\Services\WrappedService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class WrappedTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Account $account;

    protected Category $food;

    protected Category $fun;

    protected Category $salary;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->travelTo(CarbonImmutable::create(2026, 12, 23));

        $this->user = User::factory()->create();
        $this->account = Account::create(['user_id' => $this->user->id, 'name' => 'Bežný', 'type' => 'cash', 'balance' => 1000, 'color' => '#4c8dff']);
        $this->food = Category::create(['user_id' => $this->user->id, 'name' => 'Jedlo', 'type' => 'expense', 'color' => '#e8544e', 'icon' => 'cart', 'position' => 1]);
        $this->fun = Category::create(['user_id' => $this->user->id, 'name' => 'Zábava', 'type' => 'expense', 'color' => '#7a4fd6', 'icon' => 'star', 'position' => 2]);
        $this->salary = Category::create(['user_id' => $this->user->id, 'name' => 'Mzda', 'type' => 'income', 'color' => '#2ba35a', 'icon' => 'cash', 'position' => 3]);
    }

    protected function txn(string $date, float $amount, ?Category $cat = null, string $type = 'expense', ?string $note = null): Transaction
    {
        return Transaction::create([
            'user_id' => $this->user->id, 'account_id' => $this->account->id,
            'category_id' => ($cat ?? $this->food)->id, 'type' => $type,
            'amount' => $amount, 'date' => $date, 'note' => $note,
        ]);
    }

    protected function fakeComment(string|AssistantException $answer): void
    {
        $this->app->bind(AssistantClient::class, fn () => new class($answer) implements AssistantClient
        {
            public function __construct(protected string|AssistantException $answer) {}

            public function send(string $system, array $messages, array $tools): array
            {
                if ($this->answer instanceof AssistantException) {
                    throw $this->answer;
                }

                return ['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => $this->answer]]];
            }
        });
    }

    public function test_totals_categories_and_comparison_with_same_days_last_year(): void
    {
        $this->txn('2025-03-01', 1000, $this->salary, 'income');
        $this->txn('2025-03-02', 300);
        $this->txn('2025-03-03', 50, $this->fun);
        // za porovnávaným dňom (23. 12.) — do rozbehnutého roka sa nemá rátať
        $this->txn('2025-12-28', 999, $this->fun);

        $this->txn('2026-02-01', 2000, $this->salary, 'income');
        $this->txn('2026-02-02', 200);
        $this->txn('2026-05-10', 400, $this->fun, note: 'Koncert');

        $d = app(WrappedService::class)->build($this->user, 2026);

        $this->assertTrue($d['partial']);
        $this->assertSame(2000.0, $d['totals']['income']);
        $this->assertSame(600.0, $d['totals']['expense']);
        $this->assertSame(70, $d['totals']['savingsRate']);
        $this->assertSame(350.0, $d['previous']['expense']);

        $this->assertSame('Zábava', $d['categories']['top'][0]['name']);
        $this->assertSame(50.0, $d['categories']['top'][0]['previous']);
        $this->assertSame('Zábava', $d['categories']['rise']['name']);
        $this->assertSame('Jedlo', $d['categories']['drop']['name']);

        $this->assertSame(400.0, $d['biggestExpense']['amount']);
        $this->assertSame('Koncert', $d['biggestExpense']['note']);
        $this->assertSame('Máj', $d['months']['max']['label']);
        $this->assertSame('nedeľa', $d['weekday']['top']['name']);
        $this->assertSame('sporitel', $d['persona']['key']);
    }

    public function test_no_spend_days_count_from_first_transaction(): void
    {
        $this->txn('2025-12-01', 10);
        $this->txn('2025-12-05', 10);
        $this->txn('2025-12-06', 10);
        // príjem na konci roka — zápis pokrýva celý december
        $this->txn('2025-12-31', 500, $this->salary, 'income');

        $d = app(WrappedService::class)->build($this->user, 2025);

        $this->assertFalse($d['partial']);
        $this->assertSame(31, $d['days']['tracked']);
        $this->assertSame(28, $d['days']['noSpend']);
        $this->assertSame(25, $d['days']['longestStreak']);
        $this->assertSame('2025-12-07', $d['days']['streakFrom']);
        $this->assertSame('2025-12-31', $d['days']['streakTo']);
        $this->assertNull($d['previous']);
    }

    public function test_months_and_days_ignore_unrecorded_end_of_year(): void
    {
        // zápis skončil 10. 3. — marec ani zvyšok roka nie sú „lacné" ani „bez míňania"
        $this->txn('2025-01-01', 500);
        $this->txn('2025-02-01', 300);
        $this->txn('2025-03-10', 20);

        $d = app(WrappedService::class)->build($this->user, 2025);

        $this->assertSame('Február', $d['months']['min']['name']);
        $this->assertSame(69, $d['days']['tracked']);
        $this->assertSame(66, $d['days']['noSpend']);
    }

    public function test_page_lists_years_and_stores_draft(): void
    {
        $this->txn('2025-06-01', 10);
        $this->txn('2026-06-01', 20);

        $this->actingAs($this->user)->get('/wrapped')
            ->assertInertia(fn (Assert $p) => $p
                ->component('gros/Wrapped')
                ->where('year', 2026)
                ->where('years', [2025, 2026])
                ->where('wrapped.final', false)
                ->where('wrapped.seen', false)
                ->where('wrapped.canFinalize', false)
                ->where('wrapped.data.totals.expense', 20)
                ->has('history', 2));

        $this->assertDatabaseHas('wrapped_years', ['user_id' => $this->user->id, 'year' => 2026, 'finalized_at' => null]);

        $this->actingAs($this->user)->post('/wrapped/2026/seen')->assertRedirect();
        $this->assertNotNull(WrappedYear::where('year', 2026)->value('seen_at'));
    }

    public function test_current_year_is_not_offered_before_december(): void
    {
        $this->travelTo(CarbonImmutable::create(2026, 11, 10));
        $this->txn('2025-06-01', 10);
        $this->txn('2026-06-01', 20);

        $this->assertSame([2025], app(WrappedService::class)->availableYears($this->user));
    }

    public function test_finalized_year_is_frozen_and_can_be_reopened(): void
    {
        $this->fakeComment('Skvelý rok.');
        $this->txn('2025-06-01', 100);

        $this->actingAs($this->user)->post('/wrapped/2025/finalize')->assertRedirect()->assertSessionHas('success');

        $row = WrappedYear::where('year', 2025)->first();
        $this->assertNotNull($row->finalized_at);
        $this->assertSame('Skvelý rok.', $row->comment);

        // neskoršia zmena sa do uzavretého roka nepremietne
        $this->txn('2025-07-01', 50);
        $this->actingAs($this->user)->get('/wrapped?year=2025')
            ->assertInertia(fn (Assert $p) => $p->where('wrapped.final', true)->where('wrapped.data.totals.expense', 100));

        $this->actingAs($this->user)->delete('/wrapped/2025/finalize')->assertRedirect();
        $this->actingAs($this->user)->get('/wrapped?year=2025')
            ->assertInertia(fn (Assert $p) => $p->where('wrapped.final', false)->where('wrapped.data.totals.expense', 150));
    }

    public function test_running_year_cannot_be_finalized(): void
    {
        $this->txn('2026-06-01', 100);

        $this->actingAs($this->user)->post('/wrapped/2026/finalize')->assertSessionHasErrors('year');
        $this->assertNull(WrappedYear::where('year', 2026)->value('finalized_at'));
    }

    public function test_finalize_survives_failed_comment(): void
    {
        $this->fakeComment(new AssistantException('nedostupné'));
        $this->txn('2025-06-01', 100);

        $this->actingAs($this->user)->post('/wrapped/2025/finalize')->assertRedirect();

        $row = WrappedYear::where('year', 2025)->first();
        $this->assertNotNull($row->finalized_at);
        $this->assertNull($row->comment);
    }

    public function test_comment_can_be_generated_for_preliminary_year(): void
    {
        $this->fakeComment('Zatiaľ predbežne dobré.');
        $this->txn('2026-06-01', 100);

        $this->actingAs($this->user)->post('/wrapped/2026/comment')->assertRedirect();

        $this->assertSame('Zatiaľ predbežne dobré.', WrappedYear::where('year', 2026)->value('comment'));
    }

    public function test_other_users_data_is_not_mixed_in(): void
    {
        $other = User::factory()->create();
        $acc = Account::create(['user_id' => $other->id, 'name' => 'X', 'type' => 'cash', 'balance' => 0, 'color' => '#000000']);
        Transaction::create(['user_id' => $other->id, 'account_id' => $acc->id, 'type' => 'expense', 'amount' => 5000, 'date' => '2026-06-01']);
        $this->txn('2026-06-01', 20);

        $d = app(WrappedService::class)->build($this->user, 2026);
        $this->assertSame(20.0, $d['totals']['expense']);
    }
}
