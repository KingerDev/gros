<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\Receipt;
use App\Models\ReceiptItem;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Assistant\AssistantClient;
use App\Services\Assistant\AssistantData;
use App\Services\Assistant\AssistantException;
use App\Services\Assistant\DataQuery;
use App\Services\Assistant\RecordingGuide;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AssistantTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Account $account;

    protected Category $food;

    /** @var list<array{system: string, messages: array, tools: array}> čo dostal model v jednotlivých kolách */
    public static array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        self::$sent = [];
        $this->travelTo(CarbonImmutable::create(2026, 11, 20));

        $this->user = User::factory()->create();
        $this->account = Account::create(['user_id' => $this->user->id, 'name' => 'Revolut', 'type' => 'cash', 'balance' => 1000, 'color' => '#4c8dff']);
        $group = Category::create(['user_id' => $this->user->id, 'name' => 'Jedlo', 'type' => 'expense', 'color' => '#e8544e', 'icon' => 'cart', 'position' => 1]);
        $this->food = Category::create(['user_id' => $this->user->id, 'parent_id' => $group->id, 'name' => 'Potraviny', 'type' => 'expense', 'color' => '#e8544e', 'icon' => 'cart', 'position' => 1]);
    }

    /** @param  array<string, mixed>  $attrs */
    protected function txn(array $attrs = [], ?User $user = null): Transaction
    {
        return Transaction::create(array_merge([
            'user_id' => ($user ?? $this->user)->id,
            'account_id' => $this->account->id,
            'category_id' => $this->food->id,
            'type' => 'expense',
            'amount' => 10,
            'date' => '2026-11-10',
        ], $attrs));
    }

    /** @param  list<array<string, mixed>>  $items */
    protected function receipt(Transaction $txn, string $merchant, array $items): void
    {
        $receipt = Receipt::create(['user_id' => $txn->user_id, 'transaction_id' => $txn->id, 'file_path' => 'x.pdf', 'original_name' => 'x.pdf', 'status' => Receipt::STATUS_OK, 'merchant' => $merchant]);
        foreach ($items as $i => $item) {
            ReceiptItem::create(array_merge([
                'receipt_id' => $receipt->id, 'position' => $i, 'raw_name' => $item['name'], 'category' => 'kava_caj', 'kind' => 'item',
                'quantity' => 1, 'unit_price' => $item['total'], 'discount' => 0,
            ], $item));
        }
    }

    /**
     * Model, ktorý odpovedá podľa scenára: každé kolo jedna pripravená odpoveď.
     *
     * @param  list<array<string, mixed>|AssistantException>  $script
     */
    protected function fakeModel(array $script): void
    {
        $this->app->bind(AssistantClient::class, fn () => new class($script) implements AssistantClient
        {
            protected static int $round = 0;

            public function __construct(protected array $script)
            {
                self::$round = 0;
            }

            public function send(string $system, array $messages, array $tools): array
            {
                AssistantTest::$sent[] = compact('system', 'messages', 'tools');
                $next = $this->script[self::$round++] ?? end($this->script);
                if ($next instanceof AssistantException) {
                    throw $next;
                }

                return $next;
            }
        });
    }

    /** @param  array<string, mixed>  $input */
    protected function toolCall(string $name, array $input, string $id = 'toolu_1'): array
    {
        return ['stop_reason' => 'tool_use', 'content' => [
            ['type' => 'thinking', 'thinking' => '…', 'signature' => 'sig'],
            ['type' => 'tool_use', 'id' => $id, 'name' => $name, 'input' => $input],
        ]];
    }

    protected function answer(string $text): array
    {
        return ['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => $text]]];
    }

    /** Výsledok nástroja, ktorý dostal model v danom kole (0 = prvé kolo po volaní). */
    protected function toolResult(int $round = 1): array
    {
        $last = end(self::$sent[$round]['messages']);

        return $last['content'][0];
    }

    public function test_answers_from_tool_results_and_reports_steps(): void
    {
        $this->txn(['amount' => 12.5, 'note' => 'Billa']);
        $this->txn(['amount' => 7.5, 'note' => 'Lidl', 'date' => '2026-11-12']);
        $this->txn(['amount' => 99, 'date' => '2026-10-01']);

        $this->fakeModel([
            $this->toolCall('query', [
                'dataset' => 'transactions',
                'filters' => [['field' => 'month', 'op' => 'eq', 'value' => '2026-11'], ['field' => 'category', 'op' => 'contains', 'value' => 'potrav']],
                'aggregates' => [['fn' => 'sum', 'field' => 'amount'], ['fn' => 'count']],
            ]),
            $this->answer('Na potraviny si v novembri minul **20,00 €**.'),
        ]);

        $this->actingAs($this->user)->postJson('/assistant/ask', ['question' => 'Koľko som minul na potraviny v novembri?'])
            ->assertOk()
            ->assertJson(['answer' => 'Na potraviny si v novembri minul **20,00 €**.'])
            ->assertJsonPath('steps.0', 'Transakcie · month = "2026-11", category obsahuje "potrav"');

        // druhé kolo: model dostal späť celú svoju odpoveď aj s úvahou a výsledok s číslami zo servera
        $second = self::$sent[1]['messages'];
        $this->assertSame('thinking', $second[1]['content'][0]['type']);
        $result = $this->toolResult();
        $this->assertSame('toolu_1', $result['tool_use_id']);
        $this->assertFalse($result['is_error']);
        $rows = json_decode($result['content'], true);
        $this->assertSame(2, $rows['matched_rows']);
        $this->assertEqualsWithDelta(20.0, $rows['rows'][0]['sum_amount'], 0.001);
        $this->assertSame(2, $rows['rows'][0]['count']);
        $this->assertStringContainsString('2026-11-20', self::$sent[0]['system']);
    }

    public function test_sees_only_own_data(): void
    {
        $other = User::factory()->create();
        $otherAccount = Account::create(['user_id' => $other->id, 'name' => 'Cudzí', 'type' => 'cash', 'balance' => 5, 'color' => '#000000']);
        $this->txn(['amount' => 500, 'account_id' => $otherAccount->id, 'category_id' => null], $other);
        $this->txn(['amount' => 10]);

        $this->fakeModel([
            $this->toolCall('query', ['dataset' => 'transactions', 'aggregates' => [['fn' => 'sum', 'field' => 'amount']]]),
            $this->toolCall('overview', ['name' => 'summary'], 'toolu_2'),
            $this->answer('Hotovo.'),
        ]);

        $this->actingAs($this->user)->postJson('/assistant/ask', ['question' => 'Koľko mám?'])->assertOk();

        $this->assertEqualsWithDelta(10.0, json_decode($this->toolResult(1)['content'], true)['rows'][0]['sum_amount'], 0.001);
        $summary = json_decode($this->toolResult(2)['content'], true);
        $this->assertSame(['Revolut'], array_column($summary['accounts'], 'name'));
        $this->assertEqualsWithDelta(1000.0, $summary['cash'], 0.001);
    }

    public function test_bad_query_is_returned_to_the_model_as_an_error(): void
    {
        $this->txn();

        $this->fakeModel([
            $this->toolCall('query', ['dataset' => 'transactions', 'filters' => [['field' => 'obchod', 'op' => 'eq', 'value' => 'Billa']]]),
            $this->answer('Opravené.'),
        ]);

        $this->actingAs($this->user)->postJson('/assistant/ask', ['question' => 'Billa?'])->assertOk()->assertJson(['answer' => 'Opravené.']);

        $result = $this->toolResult();
        $this->assertTrue($result['is_error']);
        $this->assertStringContainsString('Neznáme pole „obchod"', $result['content']);
        $this->assertStringContainsString('note', $result['content']);
    }

    public function test_history_is_passed_and_endless_tool_use_stops(): void
    {
        $this->fakeModel([$this->toolCall('overview', ['name' => 'goals'])]);

        $this->actingAs($this->user)->postJson('/assistant/ask', [
            'question' => 'A minulý rok?',
            'history' => [
                ['role' => 'user', 'content' => 'Koľko som minul?'],
                ['role' => 'assistant', 'content' => 'Minul si 20 €.'],
            ],
        ])->assertStatus(422)->assertJsonValidationErrors('question');

        $this->assertCount(config('assistant.max_rounds'), self::$sent);
        $first = self::$sent[0]['messages'];
        $this->assertSame(['Koľko som minul?', 'Minul si 20 €.', 'A minulý rok?'], array_column($first, 'content'));
    }

    public function test_model_failure_and_validation(): void
    {
        $this->fakeModel([new AssistantException('Služba je práve vyťažená, skús to o chvíľu.')]);

        $this->postJson('/assistant/ask', ['question' => 'Koľko mám?'])->assertUnauthorized();

        $this->actingAs($this->user)->postJson('/assistant/ask', ['question' => 'Ahoj, koľko mám?'])
            ->assertStatus(422)->assertJsonValidationErrors(['question' => 'Služba je práve vyťažená, skús to o chvíľu.']);
        $this->actingAs($this->user)->postJson('/assistant/ask', ['question' => ''])->assertStatus(422);
        $this->actingAs($this->user)->postJson('/assistant/ask', ['question' => 'x?', 'history' => [['role' => 'system', 'content' => 'x']]])->assertStatus(422);
        $this->actingAs($this->user)->get('/assistant')->assertOk();
    }

    public function test_guide_explains_how_to_record_a_situation(): void
    {
        $this->fakeModel([
            $this->toolCall('guide', ['topics' => ['preplatene_niekym', 'neexistuje']]),
            $this->answer('Spáruj to ako **Vrátenie peňazí**.'),
        ]);

        $this->actingAs($this->user)->postJson('/assistant/ask', ['question' => 'Ocino mi prispel na zubára, ako to zapíšem?'])
            ->assertOk()
            ->assertJsonPath('steps.0', 'Návod na zapisovanie: preplatený výdavok');

        $guide = json_decode($this->toolResult()['content'], true);
        $this->assertSame(['preplatene_niekym'], array_keys($guide['topics']));
        $this->assertStringContainsString('Spárovať príjem', $guide['topics']['preplatene_niekym']);
        $this->assertNotEmpty($guide['basics']);

        // bez platnej témy radšej celý návod než nič
        $this->assertSame(array_keys(RecordingGuide::TOPICS), array_keys(RecordingGuide::read([])['topics']));
        $this->assertSame(array_keys(RecordingGuide::TOPICS), array_keys(RecordingGuide::LABELS));
    }

    /** Návod nesmie posielať na tlačidlo, ktoré sa medzitým premenovalo. */
    public function test_guide_names_only_what_the_app_really_shows(): void
    {
        $shown = file_get_contents(config_path('gros.php')).file_get_contents(resource_path('js/lib/nav.ts'));
        foreach (['js/pages/gros', 'js/components/gros'] as $dir) {
            foreach (glob(resource_path($dir).'/*.vue') as $file) {
                $shown .= file_get_contents($file);
            }
        }

        $guide = RecordingGuide::BASICS.implode("\n", RecordingGuide::TOPICS);
        preg_match_all('/„([^"]+)"/u', $guide, $quoted);
        $this->assertGreaterThan(10, count($quoted[1]));
        foreach (array_unique($quoted[1]) as $label) {
            $this->assertStringContainsString($label, $shown, "Návod spomína „{$label}\", v aplikácii to nie je.");
        }
    }

    public function test_categories_show_own_habits(): void
    {
        $this->txn(['note' => 'Lidl']);
        $this->txn(['note' => 'Billa']);
        $this->txn(['note' => 'Lidl']);
        $loans = Category::create(['user_id' => $this->user->id, 'name' => 'Pôžičky', 'type' => 'income', 'is_savings' => true, 'color' => '#000000', 'position' => 2]);
        $other = User::factory()->create();
        $this->txn(['note' => 'Cudzie', 'category_id' => $this->food->id], $other);

        $groups = collect(app(AssistantData::class)->overview($this->user, 'categories')['category_groups'])->keyBy('group');

        $this->assertSame(['name' => 'Potraviny', 'used' => 3, 'usual_notes' => ['Lidl', 'Billa']], $groups['Jedlo']['categories'][0]);
        $this->assertTrue($groups[$loans->name]['only_moves_money']);
        $this->assertSame(0, $groups[$loans->name]['used']);
    }

    public function test_datasets_expose_documented_fields(): void
    {
        $shop = $this->txn(['amount' => 9, 'note' => 'Kaufland']);
        $this->receipt($shop, 'Kaufland', [['name' => 'Káva Jacobs', 'total' => 6.0], ['name' => 'Rožok', 'total' => 3.0, 'category' => 'pecivo', 'quantity' => 10, 'unit_price' => 0.3]]);
        $this->txn(['type' => 'income', 'amount' => 4, 'refund_for_id' => $shop->id]);
        $shop->forceFill(['refunded_amount' => 4])->save();

        $data = app(AssistantData::class);
        foreach (array_keys(AssistantData::DATASETS) as $name) {
            $rows = $data->dataset($this->user, $name);
            if ($rows->isNotEmpty()) {
                $this->assertSame(array_keys(AssistantData::DATASETS[$name]['fields']), array_keys($rows->first()), $name);
            }
        }

        $txns = $data->dataset($this->user, 'transactions')->keyBy('type');
        $this->assertEqualsWithDelta(5.0, $txns['expense']['amount'], 0.001);
        $this->assertSame('Jedlo', $txns['expense']['category_group']);
        $this->assertSame('utorok', $txns['expense']['weekday']);
        $this->assertTrue($txns['expense']['has_receipt']);
        $this->assertFalse($txns['income']['counted']);
        $this->assertTrue($txns['income']['is_refund']);

        // pri položke vidno, kam zaradil celý nákup — podľa toho sa radí, kam ju dať nabudúce
        $this->assertSame(['Potraviny'], $data->dataset($this->user, 'receipt_items')->pluck('purchase_category')->unique()->values()->all());

        // „kava" bez diakritiky nájde Kávu; priemerná cena podľa obchodu
        $result = app(DataQuery::class)->run($data->dataset($this->user, 'receipt_items'), array_keys(AssistantData::DATASETS['receipt_items']['fields']), [
            'filters' => [['field' => 'name', 'op' => 'contains', 'value' => 'kava']],
            'group_by' => ['merchant'],
            'aggregates' => [['fn' => 'avg', 'field' => 'unit_price'], ['fn' => 'sum', 'field' => 'total']],
            'sort' => [['by' => 'avg_unit_price', 'dir' => 'asc']],
        ]);
        $this->assertSame([['merchant' => 'Kaufland', 'avg_unit_price' => 6.0, 'sum_total' => 6.0]], $result['rows']);

        // viac pomenovaní naraz: stačí, keď sedí jedno
        $names = app(DataQuery::class)->run($data->dataset($this->user, 'receipt_items'), array_keys(AssistantData::DATASETS['receipt_items']['fields']), [
            'filters' => [['field' => 'name', 'op' => 'contains', 'value' => ['jacobs', 'rozok']]],
        ]);
        $this->assertSame(2, $names['matched_rows']);

        Budget::create(['user_id' => $this->user->id, 'category_id' => $this->food->id, 'limit_amount' => 150, 'period' => 'month']);
        foreach (array_keys(AssistantData::OVERVIEWS) as $name) {
            $this->assertIsArray($data->overview($this->user, $name), $name);
        }
        // id kategórie modelu nič nepovie — v prehľade je jej názov
        $budget = $data->overview($this->user, 'budgets')['budgets'][0];
        $this->assertSame('Potraviny', $budget['category']);
        $this->assertArrayNotHasKey('category_id', $budget);
    }
}
