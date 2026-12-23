<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WrappedYear;
use App\Services\Assistant\AssistantException;
use App\Services\Assistant\ClaudeStructuredClient;
use App\Services\Assistant\StructuredClient;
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

    /** @param  array<string, mixed>|AssistantException  $answer */
    protected function fakeAnalysis(array|AssistantException $answer): object
    {
        $fake = new class($answer) implements StructuredClient
        {
            public array $calls = [];

            public function __construct(protected array|AssistantException $answer) {}

            public function json(string $model, string $effort, string $system, string $user, array $schema): array
            {
                $this->calls[] = compact('model', 'effort', 'user');
                if ($this->answer instanceof AssistantException) {
                    throw $this->answer;
                }

                return $this->answer;
            }
        };
        $this->app->instance(StructuredClient::class, $fake);

        return $fake;
    }

    /** @return array<string, mixed> */
    protected function analysis(array $goals = []): array
    {
        return [
            'headline' => 'Skvelý rok.',
            'summary' => "Prvý odsek.\n\nDruhý odsek.",
            'sections' => [['title' => 'Kam idú peniaze', 'body' => 'Najviac na jedlo.', 'tone' => 'warn', 'chart' => 'categories']],
            'recommendations' => [['title' => 'Menej reštaurácií', 'body' => 'Var doma.', 'impact' => 'asi 300 € ročne']],
            'goals' => $goals,
            'resolutionsReview' => '',
        ];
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
        $fake = $this->fakeAnalysis($this->analysis());
        $this->txn('2025-06-01', 100);

        $this->actingAs($this->user)->post('/wrapped/2025/finalize')->assertRedirect()->assertSessionHas('success');

        $row = WrappedYear::where('year', 2025)->first();
        $this->assertNotNull($row->finalized_at);
        // analýza beží po odpovedi a uloží sa k roku
        $this->assertSame('done', $row->analysis_status);
        $this->assertSame('Skvelý rok.', $row->analysis['headline']);
        $this->assertSame('claude-opus-5-6', $fake->calls[0]['model']);

        // neskoršia zmena sa do uzavretého roka nepremietne
        $this->txn('2025-07-01', 50);
        $this->actingAs($this->user)->get('/wrapped?year=2025')
            ->assertInertia(fn (Assert $p) => $p->where('wrapped.final', true)->where('wrapped.data.totals.expense', 100)
                ->where('wrapped.analysisStatus', 'done')->where('wrapped.analysis.sections.0.chart', 'categories'));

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

    public function test_finalize_survives_failed_analysis(): void
    {
        $this->fakeAnalysis(new AssistantException('Služba neodpovedá.'));
        $this->txn('2025-06-01', 100);

        $this->actingAs($this->user)->post('/wrapped/2025/finalize')->assertRedirect();

        $row = WrappedYear::where('year', 2025)->first();
        $this->assertNotNull($row->finalized_at);
        $this->assertSame('failed', $row->analysis_status);
        $this->actingAs($this->user)->get('/wrapped?year=2025')
            ->assertInertia(fn (Assert $p) => $p->where('wrapped.analysisStatus', 'failed')->where('wrapped.analysisError', 'Služba neodpovedá.'));
    }

    public function test_analysis_for_preliminary_year_keeps_only_valid_goals(): void
    {
        $foreign = Category::create(['user_id' => User::factory()->create()->id, 'name' => 'Cudzia', 'type' => 'expense', 'color' => '#000000', 'icon' => 'x', 'position' => 1]);
        $fake = $this->fakeAnalysis($this->analysis([
            ['type' => 'savings_rate_min', 'target' => 35, 'categoryId' => 0, 'reason' => 'Drž tempo.'],
            ['type' => 'category_max', 'target' => 1200, 'categoryId' => $this->food->id, 'reason' => 'Menej jedla vonku.'],
            ['type' => 'category_max', 'target' => 100, 'categoryId' => $foreign->id, 'reason' => 'x'],
            ['type' => 'nieco_ine', 'target' => 5, 'categoryId' => 0, 'reason' => 'x'],
        ]));
        $this->txn('2026-06-01', 100);

        $this->actingAs($this->user)->post('/wrapped/2026/analysis')->assertRedirect();

        $a = WrappedYear::where('year', 2026)->value('analysis');
        $this->assertCount(2, $a['goals']);
        $this->assertSame('Miera úspor aspoň 35 %', $a['goals'][0]['label']);
        $this->assertSame('Jedlo najviac 1 200 €', $a['goals'][1]['label']);
        // model dostal podklady za celý rok aj typy cieľov
        $this->assertStringContainsString('kategorieVydavkov', $fake->calls[0]['user']);
    }

    public function test_resolutions_are_stored_for_next_year_and_evaluated(): void
    {
        $this->txn('2026-01-05', 3000, $this->salary, 'income');
        $this->txn('2026-02-01', 200);
        $this->txn('2026-03-01', 500, $this->fun);

        // ciele z Wrapped 2025 platia na rok 2026
        $this->actingAs($this->user)->post('/wrapped/2025/resolutions', ['goals' => [
            ['type' => 'savings_rate_min', 'target' => 50],
            ['type' => 'category_max', 'target' => 100, 'categoryId' => $this->food->id, 'reason' => 'Var doma.'],
            ['type' => 'expense_max', 'target' => 1000],
        ]])->assertRedirect()->assertSessionHasNoErrors();

        $r = collect(app(WrappedService::class)->build($this->user, 2026)['resolutions'])->keyBy('type');
        $this->assertSame('done', $r['savings_rate_min']['status']);
        $this->assertSame('failed', $r['category_max']['status']);
        $this->assertSame(200.0, $r['category_max']['actual']);
        $this->assertSame('on_track', $r['expense_max']['status']);

        $this->actingAs($this->user)->get('/dashboard')
            ->assertInertia(fn (Assert $p) => $p->where('resolutions.year', 2026)->has('resolutions.items', 3));

        // nové uloženie nahradí doterajšie ciele toho roka
        $this->actingAs($this->user)->post('/wrapped/2025/resolutions', ['goals' => [['type' => 'invest_min', 'target' => 500]]]);
        $this->assertSame(['invest_min'], $this->user->wrappedResolutions()->where('year', 2026)->pluck('type')->all());
    }

    public function test_resolutions_reject_foreign_category_and_foreign_delete(): void
    {
        $other = User::factory()->create();
        $foreign = Category::create(['user_id' => $other->id, 'name' => 'Cudzia', 'type' => 'expense', 'color' => '#000000', 'icon' => 'x', 'position' => 1]);

        $this->actingAs($this->user)->post('/wrapped/2026/resolutions', ['goals' => [
            ['type' => 'category_max', 'target' => 100, 'categoryId' => $foreign->id],
        ]])->assertSessionHasErrors('goals.0.categoryId');

        $theirs = $other->wrappedResolutions()->create(['year' => 2027, 'type' => 'invest_min', 'target' => 100]);
        $this->actingAs($this->user)->delete('/wrapped/resolutions/'.$theirs->id)->assertNotFound();
        $this->assertDatabaseHas('wrapped_resolutions', ['id' => $theirs->id]);
    }

    public function test_structured_client_is_bound_to_claude(): void
    {
        $this->assertInstanceOf(ClaudeStructuredClient::class, app(StructuredClient::class));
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
