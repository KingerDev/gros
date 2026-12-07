<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Category;
use App\Models\Receipt;
use App\Models\ReceiptItem;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Receipts\ReceiptExtractionException;
use App\Services\Receipts\ReceiptExtractor;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ReceiptTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Account $account;

    protected Category $category;

    /** Kategórie, ktoré processor naposledy ponúkol modelu. */
    public static array $offered = [];

    /** Súbor, ktorý processor naposledy poslal na čítanie. */
    public static array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        $this->user = User::factory()->create();
        $this->account = Account::create(['user_id' => $this->user->id, 'name' => 'Bežný', 'type' => 'cash', 'balance' => 1000, 'color' => '#4c8dff']);
        $this->category = Category::create(['user_id' => $this->user->id, 'name' => 'Potraviny', 'type' => 'expense', 'color' => '#e8544e', 'icon' => 'cart', 'position' => 1]);
    }

    /** @param  array<string, mixed>  $attrs */
    protected function expense(array $attrs = [], ?User $user = null): Transaction
    {
        return Transaction::create(array_merge([
            'user_id' => ($user ?? $this->user)->id,
            'account_id' => $this->account->id,
            'category_id' => $this->category->id,
            'type' => 'expense',
            'amount' => 6.31,
            'date' => CarbonImmutable::today()->toDateString(),
        ], $attrs));
    }

    /** Bloček z Billy: zľava je už rozpočítaná na dva Tigre, zálohy sú zvlášť. */
    protected function billa(array $override = []): array
    {
        return array_merge([
            'is_receipt' => true,
            'merchant' => 'Billa',
            'uid' => 'O-8D5A593FB7AD4E429A593FB7AD9E4254',
            'issued_at' => '2026-10-08 16:52:56',
            'total' => 6.31,
            'items' => [
                $this->item('Tiger energy speed', 'Tiger Speed', 'sladene_napoje', 0.99, ['unit_price' => 1.55, 'discount' => 0.56]),
                $this->item('ZÁLOHA PLECH JZO', 'Záloha plechovka', 'ine', 0.15, ['kind' => 'deposit']),
                $this->item('Tiger Aura Pink', 'Tiger Aura Pink', 'sladene_napoje', 0.99, ['unit_price' => 1.55, 'discount' => 0.56]),
                $this->item('ZÁLOHA PLECH JZO', 'Záloha plechovka', 'ine', 0.15, ['kind' => 'deposit']),
                $this->item('COCA-COLA ZERO 2L', 'Coca-Cola Zero', 'sladene_napoje', 1.89),
                $this->item('ZÁLOHA PET JZO', 'Záloha PET', 'ine', 0.15, ['kind' => 'deposit']),
                $this->item('Doritos GoldenS90g', 'Doritos', 'slane', 1.99),
            ],
        ], $override);
    }

    /** @param  array<string, mixed>  $extra */
    protected function item(string $raw, string $name, string $category, float $total, array $extra = []): array
    {
        return array_merge([
            'raw_name' => $raw, 'name' => $name, 'category' => $category, 'new_category' => null, 'kind' => 'item',
            'quantity' => 1, 'unit' => 'ks', 'unit_price' => $total, 'discount' => 0, 'total' => $total,
        ], $extra);
    }

    /** Nahradí čítanie dokladu pevnou odpoveďou — testy nevolajú API. */
    protected function fakeExtractor(array|ReceiptExtractionException $result): void
    {
        $this->app->bind(ReceiptExtractor::class, fn () => new class($result) implements ReceiptExtractor
        {
            public function __construct(protected array|ReceiptExtractionException $result) {}

            public function extract(string $file, string $mime, array $categories): array
            {
                ReceiptTest::$offered = $categories;
                ReceiptTest::$sent = ['mime' => $mime, 'file' => $file];

                if ($this->result instanceof ReceiptExtractionException) {
                    throw $this->result;
                }

                return $this->result;
            }
        });
    }

    protected function pdf(string $name = 'blocek.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n");
    }

    protected function upload(Transaction $txn, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->user)->post("/transactions/{$txn->id}/receipt", ['file' => $this->pdf()]);
    }

    public function test_upload_stores_file_and_items(): void
    {
        $this->fakeExtractor($this->billa());
        $txn = $this->expense();

        $this->upload($txn)->assertSessionHasNoErrors()->assertSessionHas('success');

        $receipt = $txn->receipt()->with('items')->first();
        $this->assertSame(Receipt::STATUS_OK, $receipt->status);
        $this->assertSame('Billa', $receipt->merchant);
        $this->assertSame('O-8D5A593FB7AD4E429A593FB7AD9E4254', $receipt->uid);
        $this->assertSame('6.31', $receipt->total);
        $this->assertSame('2026-10-08 16:52:56', $receipt->issued_at->format('Y-m-d H:i:s'));
        $this->assertCount(7, $receipt->items);
        $this->assertSame(3, $receipt->items->where('kind', ReceiptItem::KIND_DEPOSIT)->count());
        Storage::disk('local')->assertExists($receipt->file_path);
        $this->assertStringStartsWith("receipts/{$this->user->id}/", $receipt->file_path);
    }

    public function test_items_not_matching_total_are_flagged(): void
    {
        $this->fakeExtractor($this->billa(['total' => 7.00]));
        $txn = $this->expense();

        $this->upload($txn);

        $this->assertSame(Receipt::STATUS_MISMATCH, $txn->receipt->status);
        $this->assertCount(7, $txn->receipt->items);
    }

    public function test_failed_extraction_keeps_file_for_retry(): void
    {
        $this->fakeExtractor(new ReceiptExtractionException('Bloček sa nepodarilo prečítať, skús to znova.'));
        $txn = $this->expense();

        $this->upload($txn)->assertSessionHas('error', 'Bloček sa nepodarilo prečítať, skús to znova.');

        $receipt = $txn->receipt;
        $this->assertSame(Receipt::STATUS_FAILED, $receipt->status);
        $this->assertCount(0, $receipt->items);
        Storage::disk('local')->assertExists($receipt->file_path);

        // druhý pokus nad tým istým súborom už prejde
        $this->fakeExtractor($this->billa());
        $this->actingAs($this->user)->post("/receipts/{$receipt->id}/reprocess")->assertSessionHas('success');

        $this->assertSame(Receipt::STATUS_OK, $receipt->fresh()->status);
        $this->assertCount(7, $receipt->fresh()->items);
    }

    public function test_document_without_items_is_rejected(): void
    {
        $this->fakeExtractor($this->billa(['is_receipt' => false, 'items' => []]));
        $txn = $this->expense();

        $this->upload($txn)->assertSessionHas('error');

        $this->assertSame(Receipt::STATUS_FAILED, $txn->receipt->status);
    }

    public function test_same_receipt_cannot_be_attached_to_two_transactions(): void
    {
        $this->fakeExtractor($this->billa());
        $first = $this->expense();
        $second = $this->expense();

        $this->upload($first)->assertSessionHasNoErrors();
        $this->upload($second)->assertSessionHasErrors('file');

        $this->assertNull($second->fresh()->receipt);
        $this->assertSame(1, Receipt::count());
        // súbor neúspešného pokusu po sebe nič nenechá
        $this->assertCount(1, Storage::disk('local')->allFiles());
    }

    public function test_two_users_can_have_the_same_receipt(): void
    {
        $this->fakeExtractor($this->billa());
        $other = User::factory()->create();
        $otherAccount = Account::create(['user_id' => $other->id, 'name' => 'Bežný', 'type' => 'cash', 'balance' => 0, 'color' => '#4c8dff']);
        $otherCategory = Category::create(['user_id' => $other->id, 'name' => 'Potraviny', 'type' => 'expense', 'color' => '#e8544e', 'icon' => 'cart', 'position' => 1]);

        $this->upload($this->expense())->assertSessionHasNoErrors();
        $this->upload($this->expense(['account_id' => $otherAccount->id, 'category_id' => $otherCategory->id], $other), $other)->assertSessionHasNoErrors();

        $this->assertSame(2, Receipt::count());
    }

    public function test_replacing_receipt_swaps_file_and_items(): void
    {
        $txn = $this->expense();
        $this->fakeExtractor($this->billa());
        $this->upload($txn);
        $oldPath = $txn->receipt->file_path;

        $this->fakeExtractor($this->billa([
            'uid' => 'O-11111111111111111111111111111111',
            'total' => 1.99,
            'items' => [$this->item('Doritos GoldenS90g', 'Doritos', 'slane', 1.99)],
        ]));
        $this->upload($txn)->assertSessionHasNoErrors();

        $receipt = $txn->fresh()->receipt;
        $this->assertSame(1, Receipt::count());
        $this->assertCount(1, $receipt->items);
        $this->assertNotSame($oldPath, $receipt->file_path);
        Storage::disk('local')->assertMissing($oldPath);
        Storage::disk('local')->assertExists($receipt->file_path);
    }

    public function test_only_pdf_on_own_expense_is_accepted(): void
    {
        $this->fakeExtractor($this->billa());

        // nie PDF
        $this->actingAs($this->user)
            ->post("/transactions/{$this->expense()->id}/receipt", ['file' => UploadedFile::fake()->create('blocek.exe', 10, 'application/octet-stream')])
            ->assertSessionHasErrors('file');

        // príjem
        $incomeCategory = Category::create(['user_id' => $this->user->id, 'name' => 'Výplata', 'type' => 'income', 'color' => '#2ba35a', 'icon' => 'wallet', 'position' => 1]);
        $income = $this->expense(['type' => 'income', 'category_id' => $incomeCategory->id]);
        $this->upload($income)->assertSessionHasErrors('file');

        // cudzia transakcia
        $stranger = User::factory()->create();
        $this->upload($this->expense(), $stranger)->assertForbidden();

        $this->assertSame(0, Receipt::count());
        $this->assertCount(0, Storage::disk('local')->allFiles());
    }

    public function test_stranger_cannot_read_change_or_delete_receipt(): void
    {
        $this->fakeExtractor($this->billa());
        $txn = $this->expense();
        $this->upload($txn);
        $receipt = $txn->receipt;
        $item = $receipt->items->first();

        $stranger = User::factory()->create();
        $this->actingAs($stranger)->get("/receipts/{$receipt->id}/file")->assertForbidden();
        $this->actingAs($stranger)->post("/receipts/{$receipt->id}/reprocess")->assertForbidden();
        $this->actingAs($stranger)->delete("/receipts/{$receipt->id}")->assertForbidden();
        $this->actingAs($stranger)->patch("/receipt-items/{$item->id}", ['name' => 'X', 'category' => 'ine'])->assertForbidden();

        $this->actingAs($this->user)->get("/receipts/{$receipt->id}/file")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame('Tiger Speed', $item->fresh()->name);
    }

    public function test_guest_cannot_download_file(): void
    {
        $this->fakeExtractor($this->billa());
        $txn = $this->expense();
        $this->upload($txn);
        auth()->logout();

        $this->get("/receipts/{$txn->receipt->id}/file")->assertRedirect('/login');
    }

    public function test_item_correction_applies_to_same_items_and_is_remembered(): void
    {
        $this->fakeExtractor($this->billa());
        $first = $this->expense();
        $this->upload($first);

        $cola = $first->receipt->items->firstWhere('raw_name', 'COCA-COLA ZERO 2L');
        $this->actingAs($this->user)
            ->patch("/receipt-items/{$cola->id}", ['name' => 'Kola bez cukru', 'category' => 'sladkosti'])
            ->assertSessionHasNoErrors();

        // ďalší bloček s tou istou položkou — model vráti pôvodný názov, platí oprava
        $this->fakeExtractor($this->billa([
            'uid' => 'O-22222222222222222222222222222222',
            'total' => 1.89,
            'items' => [$this->item('COCA-COLA ZERO 2L', 'Coca-Cola Zero', 'sladene_napoje', 1.89)],
        ]));
        $second = $this->expense(['amount' => 1.89]);
        $this->upload($second);

        $item = $second->receipt->items->first();
        $this->assertSame('Kola bez cukru', $item->name);
        $this->assertSame('sladkosti', $item->category);

        // oprava jednej zmení všetky rovnaké, ale nie cudzie
        $this->actingAs($this->user)->patch("/receipt-items/{$item->id}", ['name' => 'Coca-Cola Zero', 'category' => 'sladene_napoje']);
        $this->assertSame('Coca-Cola Zero', $cola->fresh()->name);
        $this->assertSame('Doritos', $first->receipt->items->firstWhere('raw_name', 'Doritos GoldenS90g')->fresh()->name);
    }

    public function test_item_category_must_be_known(): void
    {
        $this->fakeExtractor($this->billa());
        $txn = $this->expense();
        $this->upload($txn);

        $this->actingAs($this->user)
            ->patch("/receipt-items/{$txn->receipt->items->first()->id}", ['name' => 'Tiger', 'category' => 'vymyslena'])
            ->assertSessionHasErrors('category');
    }

    public function test_deleting_receipt_or_transaction_removes_file(): void
    {
        $this->fakeExtractor($this->billa());

        $a = $this->expense();
        $this->upload($a);
        $pathA = $a->receipt->file_path;
        $this->actingAs($this->user)->delete("/receipts/{$a->receipt->id}")->assertSessionHas('success');
        Storage::disk('local')->assertMissing($pathA);
        $this->assertSame(0, ReceiptItem::count());

        $b = $this->expense();
        $this->upload($b);
        $pathB = $b->receipt->file_path;
        $this->actingAs($this->user)->delete("/transactions/{$b->id}");
        Storage::disk('local')->assertMissing($pathB);
        $this->assertSame(0, Receipt::count());
    }

    public function test_deleting_account_removes_receipt_files(): void
    {
        $this->fakeExtractor($this->billa());
        $txn = $this->expense();
        $this->upload($txn);
        $path = $txn->receipt->file_path;

        $this->actingAs($this->user)->delete("/accounts/{$this->account->id}");

        Storage::disk('local')->assertMissing($path);
        $this->assertSame(0, Receipt::count());
    }

    public function test_items_page_ranks_items_and_compares_categories(): void
    {
        $this->travelTo(CarbonImmutable::create(2026, 11, 20));

        $this->fakeExtractor($this->billa());
        $this->upload($this->expense(['date' => '2026-11-10']));

        // minulý mesiac: len jedna kola
        $this->fakeExtractor($this->billa([
            'uid' => 'O-33333333333333333333333333333333',
            'total' => 1.89,
            'items' => [$this->item('COCA-COLA ZERO 2L', 'Coca-Cola Zero', 'sladene_napoje', 1.89)],
        ]));
        $this->upload($this->expense(['amount' => 1.89, 'date' => '2026-10-05']));

        // vylúčená z analýzy sa neráta
        $this->fakeExtractor($this->billa([
            'uid' => 'O-44444444444444444444444444444444',
            'total' => 50,
            'items' => [$this->item('WHISKY', 'Whisky', 'liehoviny', 50)],
        ]));
        $this->upload($this->expense(['amount' => 50, 'date' => '2026-11-11', 'excluded_from_analytics' => true]));

        $props = $this->actingAs($this->user)
            ->get('/items?period=month&ref=2026-11')
            ->assertOk()
            ->viewData('page')['props'];

        $items = collect($props['items']);
        $this->assertSame(['Coca-Cola Zero', 'Doritos', 'Tiger Aura Pink', 'Tiger Speed'], $items->pluck('name')->sort()->values()->all());
        $this->assertSame('Doritos', $items->first()['name']);
        $this->assertEqualsWithDelta(1.99, $items->first()['spent'], 0.001);
        $this->assertNull($items->firstWhere('name', 'Whisky'));
        $this->assertNull($items->firstWhere('name', 'Záloha PET'));

        $nealko = collect($props['categories'])->firstWhere('key', 'sladene_napoje');
        $this->assertEqualsWithDelta(3.87, $nealko['spent'], 0.001);
        $this->assertEqualsWithDelta(1.89, $nealko['previous'], 0.001);

        $this->assertSame(1, $props['totals']['receipts']);
        $this->assertEqualsWithDelta(0.45, $props['totals']['deposits'], 0.001);
        $this->assertEqualsWithDelta(5.86, $props['totals']['spent'], 0.001);
    }

    public function test_returned_item_is_left_out_of_items_analysis(): void
    {
        $this->travelTo(CarbonImmutable::create(2026, 11, 20));

        // dve formy po 5,69 € na jednom riadku, jedna sa vrátila
        $this->fakeExtractor($this->billa([
            'merchant' => 'Alza',
            'uid' => null,
            'total' => 13.37,
            'items' => [
                $this->item('Forma na samrole', 'Forma na šamrole', 'kuchynske_potreby', 11.38, ['quantity' => 2, 'unit_price' => 5.69]),
                $this->item('Doritos GoldenS90g', 'Doritos', 'slane', 1.99),
            ],
        ]));
        $txn = $this->expense(['amount' => 13.37, 'date' => '2026-11-10']);
        $this->upload($txn);

        $forma = $txn->receipt->items->firstWhere('name', 'Forma na šamrole');
        $doritos = $txn->receipt->items->firstWhere('name', 'Doritos');

        $this->actingAs($this->user)
            ->patch("/receipt-items/{$forma->id}/returned", ['returned_quantity' => 1])
            ->assertSessionHasNoErrors();
        $this->actingAs($this->user)->patch("/receipt-items/{$doritos->id}/returned", ['returned_quantity' => 1]);

        $props = $this->actingAs($this->user)->get('/items?period=month&ref=2026-11')->viewData('page')['props'];

        $items = collect($props['items']);
        $this->assertCount(1, $items); // celé vrátené Doritos vypadli
        $this->assertEqualsWithDelta(5.69, $items->first()['spent'], 0.001);
        $this->assertEqualsWithDelta(1, $items->first()['quantity'], 0.001);
        $this->assertEqualsWithDelta(5.69, $props['totals']['spent'], 0.001);
        $this->assertEqualsWithDelta(5.69, collect($props['categories'])->firstWhere('key', 'kuchynske_potreby')['spent'], 0.001);
        $this->assertEqualsWithDelta(0, collect($props['categories'])->firstWhere('key', 'slane')['spent'] ?? 0, 0.001);

        // zrušenie vrátenia vráti položku do analýzy
        $this->actingAs($this->user)->patch("/receipt-items/{$doritos->id}/returned", ['returned_quantity' => 0]);
        $props = $this->actingAs($this->user)->get('/items?period=month&ref=2026-11')->viewData('page')['props'];
        $this->assertCount(2, $props['items']);
    }

    public function test_returned_quantity_is_validated_and_owned(): void
    {
        $this->fakeExtractor($this->billa());
        $txn = $this->expense();
        $this->upload($txn);

        $cola = $txn->receipt->items->firstWhere('raw_name', 'COCA-COLA ZERO 2L');
        $deposit = $txn->receipt->items->firstWhere('kind', ReceiptItem::KIND_DEPOSIT);

        $this->actingAs($this->user)->patch("/receipt-items/{$cola->id}/returned", ['returned_quantity' => 2])->assertSessionHasErrors('returned_quantity');
        $this->actingAs($this->user)->patch("/receipt-items/{$cola->id}/returned", ['returned_quantity' => -1])->assertSessionHasErrors('returned_quantity');
        $this->actingAs($this->user)->patch("/receipt-items/{$deposit->id}/returned", ['returned_quantity' => 1])->assertSessionHasErrors('returned_quantity');
        $this->actingAs(User::factory()->create())->patch("/receipt-items/{$cola->id}/returned", ['returned_quantity' => 1])->assertForbidden();

        $this->assertSame('0.000', $cola->fresh()->returned_quantity);
    }

    public function test_rereading_keeps_returned_marks_but_new_file_resets_them(): void
    {
        $this->fakeExtractor($this->billa());
        $txn = $this->expense();
        $this->upload($txn);

        $cola = $txn->receipt->items->firstWhere('raw_name', 'COCA-COLA ZERO 2L');
        $this->actingAs($this->user)->patch("/receipt-items/{$cola->id}/returned", ['returned_quantity' => 1]);

        $this->actingAs($this->user)->post("/receipts/{$txn->receipt->id}/reprocess");
        $reread = $txn->receipt->fresh()->items;
        $this->assertSame('1.000', $reread->firstWhere('raw_name', 'COCA-COLA ZERO 2L')->returned_quantity);
        $this->assertSame(1, $reread->where('returned_quantity', '>', 0)->count());

        $this->upload($txn);
        $this->assertSame(0, $txn->receipt->fresh()->items->where('returned_quantity', '>', 0)->count());
    }

    public function test_unit_price_without_vat_is_recomputed_from_line_total(): void
    {
        // faktúra z e-shopu: model vrátil jednotkovú cenu bez DPH, sumu riadku s DPH
        $this->fakeExtractor($this->billa([
            'merchant' => 'SOXLAND',
            'uid' => null,
            'total' => 18.40,
            'items' => [
                $this->item('Dámske ponožky Daisy', 'Dámske ponožky Daisy', 'spodna_bielizen', 15.90, ['unit' => 'pár', 'unit_price' => 12.93]),
                $this->item('Doprava Packeta Z-BOX', 'Doprava Packeta Z-BOX', 'doprava', 2.50, ['unit_price' => 2.03]),
                // správny riadok so zľavou ostáva nedotknutý
                $this->item('Tiger energy speed', 'Tiger Speed', 'sladene_napoje', 0.00, ['unit_price' => 1.55, 'discount' => 1.55]),
            ],
        ]));
        $txn = $this->expense(['amount' => 18.40]);
        $this->upload($txn);

        $items = $txn->receipt->items;
        $this->assertSame(Receipt::STATUS_OK, $txn->receipt->status);
        $this->assertSame('15.90', $items[0]->unit_price);
        $this->assertSame('2.50', $items[1]->unit_price);
        $this->assertSame('doprava', $items[1]->category);
        $this->assertSame('1.55', $items[2]->unit_price);
    }

    public function test_model_can_propose_a_new_category(): void
    {
        $this->fakeExtractor($this->billa([
            'uid' => null,
            'total' => 30,
            'items' => [
                $this->item('TETRA MIN 250ML', 'Tetra krmivo pre rybky', 'nova', 10, ['new_category' => '  akvaristika ']),
                $this->item('FILTER AKV 50L', 'Akváriový filter', 'nova', 15, ['new_category' => 'Akvaristika']),
                // návrh, ktorý už medzi zabudovanými je, novú kategóriu nezaloží
                $this->item('KNIHA DUNA', 'Duna', 'nova', 5, ['new_category' => 'knihy']),
            ],
        ]));
        $txn = $this->expense(['amount' => 30]);
        $this->upload($txn)->assertSessionHasNoErrors();

        $items = $txn->receipt->items;
        $this->assertSame('x_akvaristika', $items[0]->category);
        $this->assertSame('x_akvaristika', $items[1]->category);
        $this->assertSame('knihy', $items[2]->category);
        $this->assertDatabaseCount('receipt_item_categories', 1);
        $this->assertDatabaseHas('receipt_item_categories', ['user_id' => $this->user->id, 'key' => 'x_akvaristika', 'name' => 'Akvaristika']);

        // nová kategória je v ponuke rozhrania aj pre model pri ďalšom bločku
        $props = $this->actingAs($this->user)->get('/transactions')->viewData('page')['props'];
        $this->assertSame('Akvaristika', $props['itemCategories']['x_akvaristika']);
        $this->assertSame('x_akvaristika', $props['itemCategoryGroups'][0]['options'][0]['key']);

        $this->fakeExtractor($this->billa(['uid' => 'O-55555555555555555555555555555555']));
        $this->upload($this->expense());
        $this->assertArrayHasKey('x_akvaristika', self::$offered);
        $this->assertArrayNotHasKey('nealko', self::$offered); // staré široké kategórie sa už neponúkajú

        // cudzí používateľ ju nevidí
        $other = User::factory()->create();
        $this->assertArrayNotHasKey('x_akvaristika', $this->actingAs($other)->get('/transactions')->viewData('page')['props']['itemCategories']);
    }

    public function test_proposal_without_name_or_for_deposit_falls_back(): void
    {
        $this->fakeExtractor($this->billa([
            'uid' => null,
            'total' => 3,
            'items' => [
                $this->item('???', 'Neznáme', 'nova', 1, ['new_category' => null]),
                $this->item('ZÁLOHA', 'Záloha', 'nova', 1, ['kind' => 'deposit', 'new_category' => 'Zálohy']),
                $this->item('XYZ', 'Xyz', 'neexistuje', 1),
            ],
        ]));
        $txn = $this->expense(['amount' => 3]);
        $this->upload($txn);

        $this->assertSame(['ine', 'ine', 'ine'], $txn->receipt->items->pluck('category')->all());
        $this->assertDatabaseCount('receipt_item_categories', 0);
    }

    public function test_unused_proposed_category_disappears(): void
    {
        $this->fakeExtractor($this->billa([
            'uid' => null,
            'total' => 10,
            'items' => [$this->item('TETRA MIN 250ML', 'Tetra krmivo pre rybky', 'nova', 10, ['new_category' => 'Akvaristika'])],
        ]));
        $txn = $this->expense(['amount' => 10]);
        $this->upload($txn);
        $this->assertDatabaseCount('receipt_item_categories', 1);

        $item = $txn->receipt->items->first();
        $this->actingAs($this->user)
            ->patch("/receipt-items/{$item->id}", ['name' => $item->name, 'category' => 'krmivo'])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseCount('receipt_item_categories', 0);
    }

    public function test_reread_refreshes_untouched_items_but_keeps_corrections(): void
    {
        // pôvodné čítanie so starými širokými kategóriami
        $first = $this->expense();
        $second = $this->expense(['amount' => 1.89]);
        $this->fakeExtractor($this->billa());
        $this->upload($first);
        $this->fakeExtractor($this->billa([
            'uid' => 'O-66666666666666666666666666666666',
            'total' => 1.89,
            'items' => [$this->item('COCA-COLA ZERO 2L', 'Coca-Cola Zero', 'sladene_napoje', 1.89)],
        ]));
        $this->upload($second);
        ReceiptItem::query()->update(['category' => 'nealko']);

        // Doritos opravil používateľ ručne
        $doritos = $first->receipt->items->firstWhere('raw_name', 'Doritos GoldenS90g');
        $this->actingAs($this->user)->patch("/receipt-items/{$doritos->id}", ['name' => 'Moje čipsy', 'category' => 'nealko']);

        // nové čítanie vráti podrobnejšie kategórie
        $this->fakeExtractor($this->billa());
        $this->actingAs($this->user)->post("/receipts/{$first->receipt->id}/reprocess")->assertSessionHas('success');

        $items = $first->receipt->fresh()->items;
        $this->assertSame('sladene_napoje', $items->firstWhere('raw_name', 'COCA-COLA ZERO 2L')->category);
        $this->assertSame('Moje čipsy', $items->firstWhere('raw_name', 'Doritos GoldenS90g')->name);
        $this->assertSame('nealko', $items->firstWhere('raw_name', 'Doritos GoldenS90g')->category);
        // rovnaká kola na druhom bločku sa zaradila spolu s ňou
        $this->assertSame('sladene_napoje', $second->receipt->fresh()->items->first()->category);
    }

    public function test_old_broad_category_does_not_stick_to_new_receipts(): void
    {
        $this->fakeExtractor($this->billa());
        $this->upload($this->expense());
        ReceiptItem::query()->update(['category' => 'nealko']);

        $this->fakeExtractor($this->billa([
            'uid' => 'O-77777777777777777777777777777777',
            'total' => 1.89,
            'items' => [$this->item('COCA-COLA ZERO 2L', 'Cola', 'sladene_napoje', 1.89)],
        ]));
        $txn = $this->expense(['amount' => 1.89]);
        $this->upload($txn);

        $item = $txn->receipt->items->first();
        $this->assertSame('Coca-Cola Zero', $item->name); // názov sa drží
        $this->assertSame('sladene_napoje', $item->category); // kategória je už podrobnejšia
    }

    public function test_fallback_category_does_not_stick_to_later_reads(): void
    {
        // doklad prečítaný v čase, keď doprava ešte nemala kategóriu
        $hevi = fn (string $shipping) => $this->billa([
            'merchant' => 'Hevisleep',
            'uid' => null,
            'total' => 51.57,
            'items' => [
                $this->item('Hevi Hoodie', 'Hevi Hoodie', 'oblecenie_damske', 51.57),
                $this->item('Packeta doručenie do odberného miesta', 'Packeta doručenie do odberného miesta', $shipping, 0),
            ],
        ]);
        $txn = $this->expense(['amount' => 51.57]);
        $this->fakeExtractor($hevi('ine'));
        $this->upload($txn);
        $this->assertSame('ine', $txn->receipt->items[1]->category);

        // ten istý doklad nahratý znova — model už dopravu zaradí správne
        $this->fakeExtractor($hevi('doprava'));
        $this->upload($txn);
        $this->assertSame('doprava', $txn->receipt->fresh()->items[1]->category);

        // ručne zvolené „Iné" je rozhodnutie a platí ďalej
        $item = $txn->receipt->fresh()->items[1];
        $this->actingAs($this->user)->patch("/receipt-items/{$item->id}", ['name' => $item->name, 'category' => 'ine']);
        $this->upload($txn);
        $this->assertSame('ine', $txn->receipt->fresh()->items[1]->category);
    }

    public function test_photo_is_accepted_shrunk_and_sent_as_jpeg(): void
    {
        $this->fakeExtractor($this->billa());
        $txn = $this->expense();

        // fotka z mobilu: veľká, PNG
        $photo = UploadedFile::fake()->image('faktura.png', 4000, 3000);
        $this->actingAs($this->user)->post("/transactions/{$txn->id}/receipt", ['file' => $photo])->assertSessionHasNoErrors();

        $receipt = $txn->receipt;
        $this->assertSame(Receipt::STATUS_OK, $receipt->status);
        $this->assertTrue($receipt->is_image);
        $this->assertStringEndsWith('.jpg', $receipt->file_path);

        $this->assertSame('image/jpeg', self::$sent['mime']);
        [$width, $height, $type] = getimagesizefromstring(self::$sent['file']);
        $this->assertSame([2400, 1800, IMAGETYPE_JPEG], [$width, $height, $type]);
        $this->assertSame(self::$sent['file'], Storage::disk('local')->get($receipt->file_path));

        $this->actingAs($this->user)->get("/receipts/{$receipt->id}/file")->assertOk()->assertHeader('Content-Type', 'image/jpeg');

        // opätovné čítanie posiela ten istý uložený JPEG
        self::$sent = [];
        $this->actingAs($this->user)->post("/receipts/{$receipt->id}/reprocess");
        $this->assertSame('image/jpeg', self::$sent['mime']);
    }

    public function test_pdf_is_sent_as_pdf(): void
    {
        $this->fakeExtractor($this->billa());
        $txn = $this->expense();
        $this->upload($txn);

        $this->assertFalse($txn->receipt->is_image);
        $this->assertSame('application/pdf', self::$sent['mime']);
    }

    public function test_unreadable_photo_gets_a_photo_specific_hint(): void
    {
        $this->fakeExtractor($this->billa(['is_receipt' => false, 'items' => []]));
        $txn = $this->expense();

        $this->actingAs($this->user)
            ->post("/transactions/{$txn->id}/receipt", ['file' => UploadedFile::fake()->image('rozmazane.jpg', 800, 600)])
            ->assertSessionHas('error', 'Z fotky sa nepodarilo prečítať položky. Odfoť doklad celý, ostro a pri dobrom svetle.');
    }

    public function test_broken_image_is_rejected_without_leftovers(): void
    {
        $this->fakeExtractor($this->billa());
        $txn = $this->expense();

        $this->actingAs($this->user)
            ->post("/transactions/{$txn->id}/receipt", ['file' => UploadedFile::fake()->createWithContent('fotka.jpg', "\xFF\xD8\xFF\xE0 toto nie je obrazok")])
            ->assertSessionHasErrors('file');

        $this->assertSame(0, Receipt::count());
        $this->assertCount(0, Storage::disk('local')->allFiles());
    }

    public function test_reread_without_stored_file_keeps_receipt_intact(): void
    {
        $this->fakeExtractor($this->billa());
        $txn = $this->expense();
        $this->upload($txn);
        $receipt = $txn->receipt;

        // súbor zmizol z úložiska (deploy bez trvalého volume)
        Storage::disk('local')->delete($receipt->file_path);

        $this->actingAs($this->user)->post("/receipts/{$receipt->id}/reprocess")->assertSessionHas('error');

        $this->assertSame(Receipt::STATUS_OK, $receipt->fresh()->status);
        $this->assertCount(7, $receipt->fresh()->items);
        $this->actingAs($this->user)->get("/receipts/{$receipt->id}/file")->assertNotFound();
    }

    /** Uloženie novej transakcie tak, ako ho posiela okno „Nová transakcia". */
    protected function storeTransaction(array $attrs = [])
    {
        return $this->actingAs($this->user)->post('/transactions', array_merge([
            'type' => 'expense',
            'amount' => 6.31,
            'account_id' => $this->account->id,
            'category_id' => $this->category->id,
            'date' => '2026-10-08',
            'note' => 'Billa',
        ], $attrs));
    }

    public function test_receipt_uploaded_before_transaction_prefills_and_attaches(): void
    {
        $this->fakeExtractor($this->billa());

        $draft = $this->actingAs($this->user)
            ->postJson('/receipts', ['file' => $this->pdf()])
            ->assertOk()
            ->assertJson(['merchant' => 'Billa', 'total' => 6.31, 'date' => '2026-10-08', 'items_count' => 7, 'status' => 'ok'])
            ->assertJsonCount(7, 'items')
            ->assertJsonPath('items.0.name', 'Tiger Speed')
            ->assertJsonPath('items.0.category', 'Sladené nápoje a limonády')
            ->assertJsonPath('items.1.kind', 'deposit')
            ->json();

        $receipt = Receipt::find($draft['id']);
        $this->assertNull($receipt->transaction_id);

        // kým transakcia nie je uložená, doklad sa v prehľade položiek neráta
        $props = $this->actingAs($this->user)->get('/items?period=all')->viewData('page')['props'];
        $this->assertSame(0, $props['totals']['receipts']);

        $this->storeTransaction(['receipt_id' => $draft['id']])->assertSessionHasNoErrors();

        $txn = Transaction::latest('id')->first();
        $this->assertSame($txn->id, $receipt->fresh()->transaction_id);
        $this->assertCount(7, $txn->receipt->items);
        $this->assertSame(1, Receipt::count());

        // ten istý doklad sa k druhej transakcii pripojiť nedá
        $this->storeTransaction(['receipt_id' => $draft['id']])->assertSessionHasErrors('receipt_id');
    }

    public function test_draft_receipt_cannot_be_attached_by_stranger_or_to_income(): void
    {
        $this->fakeExtractor($this->billa());
        $id = $this->actingAs($this->user)->postJson('/receipts', ['file' => $this->pdf()])->json('id');

        // cudzí používateľ
        $other = User::factory()->create();
        $otherAccount = Account::create(['user_id' => $other->id, 'name' => 'Bežný', 'type' => 'cash', 'balance' => 0, 'color' => '#4c8dff']);
        $otherCategory = Category::create(['user_id' => $other->id, 'name' => 'Potraviny', 'type' => 'expense', 'color' => '#e8544e', 'icon' => 'cart', 'position' => 1]);
        $this->actingAs($other)->post('/transactions', [
            'type' => 'expense', 'amount' => 6.31, 'account_id' => $otherAccount->id, 'category_id' => $otherCategory->id, 'date' => '2026-10-08', 'receipt_id' => $id,
        ])->assertSessionHasErrors('receipt_id');

        // príjem
        $income = Category::create(['user_id' => $this->user->id, 'name' => 'Výplata', 'type' => 'income', 'color' => '#2ba35a', 'icon' => 'wallet', 'position' => 1]);
        $this->storeTransaction(['type' => 'income', 'category_id' => $income->id, 'receipt_id' => $id])->assertSessionHasErrors('receipt_id');

        $this->assertNull(Receipt::find($id)->transaction_id);
        $this->assertSame(0, Transaction::count());
    }

    public function test_unreadable_draft_leaves_nothing_behind(): void
    {
        $this->fakeExtractor(new ReceiptExtractionException('Bloček sa nepodarilo prečítať, skús to znova.'));

        $this->actingAs($this->user)
            ->postJson('/receipts', ['file' => $this->pdf()])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['file' => 'Bloček sa nepodarilo prečítať, skús to znova.']);

        $this->assertSame(0, Receipt::count());
        $this->assertCount(0, Storage::disk('local')->allFiles());
    }

    public function test_abandoned_drafts_are_replaced_and_cleaned_up(): void
    {
        $this->fakeExtractor($this->billa());

        // okno zavreté bez uloženia, potom ten istý bloček znova
        $first = $this->actingAs($this->user)->postJson('/receipts', ['file' => $this->pdf()])->json('id');
        $second = $this->actingAs($this->user)->postJson('/receipts', ['file' => $this->pdf()])->assertOk()->json('id');

        $this->assertNull(Receipt::find($first));
        $this->assertSame(1, Receipt::count());
        $this->assertCount(1, Storage::disk('local')->allFiles());

        // doklad, ktorý je už pri transakcii, sa ako nový nahrať nedá
        $this->storeTransaction(['receipt_id' => $second]);
        $this->actingAs($this->user)->postJson('/receipts', ['file' => $this->pdf()])->assertStatus(422)->assertJsonValidationErrors('file');

        // starý rozpracovaný doklad zmizne pri ďalšom nahratí
        $this->fakeExtractor($this->billa(['uid' => 'O-88888888888888888888888888888888']));
        $stale = $this->actingAs($this->user)->postJson('/receipts', ['file' => $this->pdf()])->json('id');
        Receipt::whereKey($stale)->update(['created_at' => now()->subDays(2)]);

        $this->fakeExtractor($this->billa(['uid' => 'O-99999999999999999999999999999999']));
        $this->actingAs($this->user)->postJson('/receipts', ['file' => $this->pdf()])->assertOk();

        $this->assertNull(Receipt::find($stale));
        $this->assertSame(2, Receipt::count()); // pripojený + práve nahratý
        $this->assertCount(2, Storage::disk('local')->allFiles());

        // rozpracovaný doklad vie zahodiť len vlastník
        $draft = Receipt::whereNull('transaction_id')->first();
        $this->actingAs(User::factory()->create())->deleteJson("/receipts/{$draft->id}/draft")->assertForbidden();
        $this->actingAs($this->user)->deleteJson("/receipts/{$draft->id}/draft")->assertOk();
        $this->assertNull($draft->fresh());
    }

    public function test_discarding_draft_never_deletes_attached_receipt(): void
    {
        $this->fakeExtractor($this->billa());
        $id = $this->actingAs($this->user)->postJson('/receipts', ['file' => $this->pdf()])->json('id');
        $this->storeTransaction(['receipt_id' => $id])->assertSessionHasNoErrors();

        // okno novej transakcie sa po uložení zatvára a pošle „zahoď rozpracovaný doklad"
        $this->actingAs($this->user)->deleteJson("/receipts/{$id}/draft")->assertOk();

        $receipt = Receipt::find($id);
        $this->assertNotNull($receipt);
        $this->assertNotNull($receipt->transaction_id);
        $this->assertCount(7, $receipt->items);
        Storage::disk('local')->assertExists($receipt->file_path);
    }

    /** Nahrá doklad s danými položkami k novému výdavku z daného dňa. */
    protected function receiptOn(string $date, string $merchant, array $items, array $txn = []): Transaction
    {
        static $n = 0;
        $n++;
        $total = round(array_sum(array_column($items, 'total')), 2);
        $this->fakeExtractor($this->billa(['merchant' => $merchant, 'uid' => 'O-'.str_pad((string) $n, 32, 'A', STR_PAD_LEFT), 'total' => $total, 'items' => $items]));
        $expense = $this->expense(array_merge(['amount' => $total, 'date' => $date], $txn));
        $this->upload($expense)->assertSessionHasNoErrors();

        return $expense;
    }

    /** @return array<string, mixed> */
    protected function itemsPage(string $query = 'period=month&ref=2026-11'): array
    {
        return $this->actingAs($this->user)->get("/items?{$query}")->assertOk()->viewData('page')['props'];
    }

    public function test_items_page_groups_discounts_merchants_and_coverage(): void
    {
        $this->travelTo(CarbonImmutable::create(2026, 11, 20));

        $this->receiptOn('2026-11-05', 'Billa', [
            $this->item('TIGER', 'Tiger', 'energeticke_napoje', 0.99, ['unit_price' => 1.55, 'discount' => 0.56]),
            $this->item('COLA', 'Cola', 'sladene_napoje', 1.89),
            $this->item('ROZOK', 'Rožok', 'pecivo', 0.60, ['quantity' => 4, 'unit_price' => 0.15]),
            $this->item('ZALOHA', 'Záloha', 'ine', 0.15, ['kind' => 'deposit']),
        ]);
        $this->receiptOn('2026-11-12', 'Lidl', [
            $this->item('TIGER', 'Tiger', 'energeticke_napoje', 1.49),
            $this->item('ZLAVA NAKUP', 'Zľava na nákup', 'ine', -0.50, ['kind' => 'discount']),
        ]);
        // minulý mesiac
        $this->receiptOn('2026-10-10', 'Billa', [$this->item('COLA', 'Cola', 'sladene_napoje', 1.79)]);
        // výdavok bez dokladu a presun do úspor (ten sa do pokrytia neráta)
        $this->expense(['amount' => 20, 'date' => '2026-11-15']);
        $savings = Category::create(['user_id' => $this->user->id, 'name' => 'Investície', 'type' => 'expense', 'color' => '#2ba35a', 'icon' => 'chart', 'position' => 2, 'is_savings' => true]);
        $this->expense(['amount' => 500, 'date' => '2026-11-16', 'category_id' => $savings->id]);

        $props = $this->itemsPage();

        // skupiny: Nápoje (0,99 + 1,89 + 1,49) a Potraviny (0,60)
        $groups = collect($props['groups']);
        $this->assertSame(['Nápoje', 'Potraviny'], $groups->pluck('label')->all());
        $drinks = $groups->firstWhere('label', 'Nápoje');
        $this->assertEqualsWithDelta(4.37, $drinks['spent'], 0.001);
        $this->assertEqualsWithDelta(1.79, $drinks['previous'], 0.001);
        $this->assertSame(['energeticke_napoje', 'sladene_napoje'], collect($drinks['categories'])->pluck('key')->all());
        $this->assertSame('Energetické a izotonické nápoje', $drinks['categories'][0]['label']);
        $this->assertNotEmpty($drinks['color']);

        // zľavy: 0,56 pri položke + 0,50 na celý nákup; v akcii bol Tiger za 0,99 z 4,97 € tovaru
        $this->assertEqualsWithDelta(1.06, $props['totals']['discounts'], 0.001);
        $this->assertEqualsWithDelta(19.9, $props['totals']['promoSharePct'], 0.05);
        $this->assertEqualsWithDelta(4.47, $props['totals']['spent'], 0.001);
        $this->assertEqualsWithDelta(0.15, $props['totals']['deposits'], 0.001);

        // obchody
        $this->assertSame(['Billa', 'Lidl'], collect($props['merchants'])->pluck('merchant')->all());
        $this->assertEqualsWithDelta(3.48, $props['merchants'][0]['spent'], 0.001);
        $this->assertSame(1, $props['merchants'][0]['receipts']);

        // pokrytie: 3 nákupy v novembri, 2 s dokladom
        $this->assertSame(['transactions' => 3, 'withReceipt' => 2], collect($props['coverage'])->only(['transactions', 'withReceipt'])->all());
        $this->assertEqualsWithDelta(24.62, $props['coverage']['amount'], 0.001);
        $this->assertEqualsWithDelta(4.62, $props['coverage']['amountWithReceipt'], 0.001);

        // mesiace: 12 stĺpcov končiacich novembrom, november zvýraznený
        $this->assertCount(12, $props['monthly']);
        $this->assertSame('2026-11', $props['monthly'][11]['month']);
        $this->assertTrue($props['monthly'][11]['current']);
        $this->assertFalse($props['monthly'][10]['current']);
        $this->assertEqualsWithDelta(1.79, $props['monthly'][10]['spent'], 0.001);
        $this->assertEqualsWithDelta(4.47, $props['monthly'][11]['spent'], 0.001);

        // položky nesú priemernú cenu a zľavu
        $tiger = collect($props['items'])->firstWhere('name', 'Tiger');
        $this->assertEqualsWithDelta(1.24, $tiger['averagePrice'], 0.001);
        $this->assertEqualsWithDelta(0.56, $tiger['discount'], 0.001);
        $this->assertSame(2, $tiger['purchases']);
    }

    public function test_price_changes_new_and_stopped_items(): void
    {
        $this->travelTo(CarbonImmutable::create(2026, 11, 20));

        // mlieko zdraželo z 1,00 na 1,20; rožok zlacnel; chlieb kúpený raz sa neporovnáva
        $this->receiptOn('2026-06-01', 'Billa', [
            $this->item('MLIEKO', 'Mlieko', 'mlieko', 1.00),
            $this->item('ROZOK', 'Rožok', 'pecivo', 0.20),
        ]);
        $this->receiptOn('2026-11-10', 'Billa', [
            $this->item('MLIEKO', 'Mlieko', 'mlieko', 1.20),
            $this->item('ROZOK', 'Rožok', 'pecivo', 0.18),
            $this->item('CHLIEB', 'Chlieb', 'pecivo', 2.00),
        ]);
        // káva: tri nákupy po týždni, posledný v lete — prestal som ju kupovať
        foreach (['2026-06-01', '2026-06-08', '2026-06-15'] as $date) {
            $this->receiptOn($date, 'Lidl', [$this->item('KAVA', 'Káva', 'kava', 5.00)]);
        }

        $props = $this->itemsPage();

        $prices = collect($props['prices']['items'])->keyBy('name');
        $this->assertSame(['Mlieko', 'Rožok'], $prices->keys()->sort()->values()->all());
        $this->assertEqualsWithDelta(20.0, $prices['Mlieko']['changePct'], 0.001);
        $this->assertEqualsWithDelta(-10.0, $prices['Rožok']['changePct'], 0.001);
        $this->assertSame('2026-06-01', $prices['Mlieko']['firstDate']);
        // košík váži kúpeným množstvom a ráta aj kávu (3 ks), ktorej cena sa nezmenila:
        // (2×1,20 + 2×0,18 + 3×5) / (2×1,00 + 2×0,20 + 3×5) − 1 = 2,1 %
        $this->assertEqualsWithDelta(2.1, $props['prices']['basketChangePct'], 0.001);
        $this->assertSame(3, $props['prices']['compared']);

        // nové v novembri: len chlieb
        $this->assertSame(['Chlieb'], collect($props['fresh'])->pluck('name')->all());

        // prestal kupovať: káva
        $this->assertSame(['Káva'], collect($props['stopped'])->pluck('name')->all());
        $this->assertSame(3, $props['stopped'][0]['purchases']);
        $this->assertEqualsWithDelta(7.0, $props['stopped'][0]['intervalDays'], 0.001);
    }

    public function test_price_change_is_measured_within_the_same_store(): void
    {
        $this->travelTo(CarbonImmutable::create(2026, 11, 20));

        // Mlieko: v Bille zdraželo z 1,00 na 1,10, v Lidli stojí stále 0,80.
        // Posledný nákup je v lacnejšom Lidli — zlacnenie to nie je.
        $this->receiptOn('2026-06-01', 'Billa', [$this->item('MLIEKO', 'Mlieko', 'mlieko', 1.00)]);
        $this->receiptOn('2026-06-10', 'Lidl', [$this->item('MLIEKO', 'Mlieko', 'mlieko', 0.80)]);
        $this->receiptOn('2026-10-01', 'Billa', [$this->item('MLIEKO', 'Mlieko', 'mlieko', 1.10)]);
        $this->receiptOn('2026-11-10', 'Lidl', [$this->item('MLIEKO', 'Mlieko', 'mlieko', 0.80)]);
        // Chlieb: raz v Bille, raz v Lidli — v žiadnom obchode sa nedá porovnať
        $this->receiptOn('2026-06-02', 'Billa', [$this->item('CHLIEB', 'Chlieb', 'pecivo', 2.00)]);
        $this->receiptOn('2026-11-11', 'Lidl', [$this->item('CHLIEB', 'Chlieb', 'pecivo', 1.50)]);

        $props = $this->itemsPage();

        $prices = collect($props['prices']['items'])->keyBy('name');
        $this->assertSame(['Mlieko'], $prices->keys()->all());
        // (1,10 + 0,80) / (1,00 + 0,80) − 1 = 5,6 % — obe predajne majú rovnakú váhu (po 2 ks)
        $this->assertEqualsWithDelta(5.6, $prices['Mlieko']['changePct'], 0.001);
        $this->assertSame(1, $prices['Mlieko']['otherMerchants']);
        $this->assertSame(1, $props['prices']['compared']);
        $this->assertEqualsWithDelta(5.6, $props['prices']['basketChangePct'], 0.001);

        $detail = $this->actingAs($this->user)->getJson('/items/detail?name=Mlieko')->json();
        $this->assertEqualsWithDelta(5.6, $detail['priceChangePct'], 0.001);
        $byStore = collect($detail['merchants'])->keyBy('merchant');
        $this->assertEqualsWithDelta(10.0, $byStore['Billa']['changePct'], 0.001);
        $this->assertEqualsWithDelta(0.0, $byStore['Lidl']['changePct'], 0.001);
        $this->assertSame('Lidl', $detail['prices'][1]['merchant']);

        // chlieb sa porovnať nedá
        $bread = $this->actingAs($this->user)->getJson('/items/detail?name=Chlieb')->json();
        $this->assertNull($bread['priceChangePct']);
        $this->assertNull($bread['merchants'][0]['changePct']);
    }

    public function test_first_period_with_receipts_marks_nothing_as_new(): void
    {
        $this->travelTo(CarbonImmutable::create(2026, 11, 20));
        $this->receiptOn('2026-11-10', 'Billa', [$this->item('CHLIEB', 'Chlieb', 'pecivo', 2.00)]);

        $props = $this->itemsPage();

        $this->assertSame([], $props['fresh']);
        $this->assertNull($props['prices']['basketChangePct']);
    }

    public function test_item_detail_shows_history_prices_and_yearly_estimate(): void
    {
        $this->travelTo(CarbonImmutable::create(2026, 11, 20));

        $this->receiptOn('2026-10-01', 'Billa', [$this->item('TIGER', 'Tiger', 'energeticke_napoje', 1.55)]);
        $this->receiptOn('2026-10-11', 'Lidl', [$this->item('TIGER 0,5', 'Tiger', 'energeticke_napoje', 2.58, ['quantity' => 2, 'unit_price' => 1.29])]);
        $returned = $this->receiptOn('2026-10-21', 'Billa', [$this->item('TIGER', 'Tiger', 'energeticke_napoje', 0.99, ['unit_price' => 1.55, 'discount' => 0.56])]);
        $this->receiptOn('2026-10-31', 'Billa', [$this->item('TIGER', 'Tiger', 'energeticke_napoje', 1.65)]);

        $detail = $this->actingAs($this->user)->getJson('/items/detail?name=Tiger')->assertOk()->json();

        $this->assertSame('Energetické a izotonické nápoje', $detail['categoryLabel']);
        $this->assertSame(4, $detail['purchases']);
        $this->assertEqualsWithDelta(5, $detail['quantity'], 0.001);
        $this->assertEqualsWithDelta(6.77, $detail['spent'], 0.001);
        $this->assertEqualsWithDelta(10.0, $detail['intervalDays'], 0.001);
        // 6,77 € za 30 dní rozpätia + 10 dní na posledný nákup → ×365/40
        $this->assertEqualsWithDelta(61.78, $detail['yearly'], 0.01);
        $this->assertSame(['2026-10-31', '2026-10-21', '2026-10-11', '2026-10-01'], array_column($detail['history'], 'date'));
        $this->assertSame([1.55, 1.29, 1.55, 1.65], array_map('floatval', array_column($detail['prices'], 'value')));
        $this->assertEqualsWithDelta(0.99, $detail['prices'][2]['paid'], 0.001);
        // každý nákup odkazuje na svoj doklad, ktorý sa dá otvoriť
        $this->assertSame($returned->receipt->id, $detail['history'][1]['receipt_id']);
        $this->assertFalse($detail['history'][1]['is_image']);
        $this->actingAs($this->user)->get("/receipts/{$detail['history'][1]['receipt_id']}/file")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        // obchody od najlacnejšieho
        $this->assertSame(['Lidl', 'Billa'], array_column($detail['merchants'], 'merchant'));
        $this->assertEqualsWithDelta(1.29, $detail['merchants'][0]['averagePrice'], 0.001);
        $this->assertEqualsWithDelta(0.99, $detail['merchants'][1]['lowestPrice'], 0.001);
        $this->assertCount(12, $detail['monthly']);

        // vrátený kus sa z čísel odráta, v histórii ostane
        $item = $returned->receipt->items->first();
        $this->actingAs($this->user)->patch("/receipt-items/{$item->id}/returned", ['returned_quantity' => 1]);
        $detail = $this->actingAs($this->user)->getJson('/items/detail?name=Tiger')->json();
        $this->assertSame(3, $detail['purchases']);
        $this->assertCount(4, $detail['history']);
        $this->assertEqualsWithDelta(5.78, $detail['spent'], 0.001);

        // cudzí používateľ ani neexistujúca položka nič nevidia
        $this->actingAs(User::factory()->create())->getJson('/items/detail?name=Tiger')->assertNotFound();
        $this->actingAs($this->user)->getJson('/items/detail?name=Neexistuje')->assertNotFound();
        $this->actingAs($this->user)->getJson('/items/detail')->assertStatus(422);
    }

    public function test_credit_note_is_attached_to_refund_without_reading(): void
    {
        // čítanie dokladu sa pri dobropise volať nesmie
        $this->fakeExtractor(new ReceiptExtractionException('Dobropis sa nemá čítať.'));

        $purchase = $this->expense(['amount' => 11.38]);
        $this->actingAs($this->user)->post("/transactions/{$purchase->id}/refunds", [
            'amount' => 5.69, 'account_id' => $this->account->id, 'date' => CarbonImmutable::today()->toDateString(),
        ]);
        $refund = $purchase->refunds()->first();

        $this->actingAs($this->user)
            ->post("/transactions/{$refund->id}/receipt", ['file' => $this->pdf('dobropis.pdf')])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Dobropis priložený.');

        $note = $refund->receipt;
        $this->assertSame(Receipt::STATUS_ATTACHED, $note->status);
        $this->assertSame('dobropis.pdf', $note->original_name);
        $this->assertCount(0, $note->items);
        $this->actingAs($this->user)->get("/receipts/{$note->id}/file")->assertOk()->assertHeader('Content-Type', 'application/pdf');

        // zoznam transakcií ho posiela pri vrátení aj pri nákupe (v okne vrátení)
        $rows = collect($this->actingAs($this->user)->get('/transactions?period=all')->viewData('page')['props']['transactions']);
        $this->assertSame($note->id, $rows->firstWhere('id', $refund->id)['receipt']['id']);
        $this->assertSame($note->id, $rows->firstWhere('id', $purchase->id)['refunds'][0]['receipt']['id']);

        // nahradenie fotkou: starý súbor zmizne, záznam ostáva jeden
        $oldPath = $note->file_path;
        $this->actingAs($this->user)->post("/transactions/{$refund->id}/receipt", ['file' => UploadedFile::fake()->image('dobropis.jpg', 800, 600)]);
        $this->assertSame(1, Receipt::count());
        $this->assertTrue($note->fresh()->is_image);
        Storage::disk('local')->assertMissing($oldPath);

        // čítať sa nedá, odstrániť áno; cudzí používateľ nič
        $this->actingAs($this->user)->post("/receipts/{$note->id}/reprocess")->assertStatus(422);
        $this->actingAs(User::factory()->create())->post("/transactions/{$refund->id}/receipt", ['file' => $this->pdf()])->assertForbidden();
        $this->actingAs($this->user)->delete("/receipts/{$note->id}")->assertSessionHas('success', 'Dobropis odstránený.');
        $this->assertSame(0, Receipt::count());
        $this->assertCount(0, Storage::disk('local')->allFiles());
    }

    public function test_several_returned_items_are_marked_in_one_request(): void
    {
        $this->fakeExtractor($this->billa());
        $txn = $this->expense();
        $this->upload($txn);
        $receipt = $txn->receipt;
        $cola = $receipt->items->firstWhere('raw_name', 'COCA-COLA ZERO 2L');
        $doritos = $receipt->items->firstWhere('raw_name', 'Doritos GoldenS90g');
        $deposit = $receipt->items->firstWhere('kind', ReceiptItem::KIND_DEPOSIT);

        $this->actingAs($this->user)->patch("/receipts/{$receipt->id}/returned", ['items' => [
            ['id' => $cola->id, 'returned_quantity' => 1],
            ['id' => $doritos->id, 'returned_quantity' => 1],
        ]])->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertSame('1.000', $cola->fresh()->returned_quantity);
        $this->assertSame('1.000', $doritos->fresh()->returned_quantity);

        // chyba v jednej položke nezmení nič: viac než kúpené, záloha, položka z iného dokladu
        foreach ([[$cola->id, 2], [$deposit->id, 1], [999999, 1]] as [$id, $quantity]) {
            $this->actingAs($this->user)->patch("/receipts/{$receipt->id}/returned", ['items' => [
                ['id' => $doritos->id, 'returned_quantity' => 0],
                ['id' => $id, 'returned_quantity' => $quantity],
            ]])->assertSessionHasErrors();
            $this->assertSame('1.000', $doritos->fresh()->returned_quantity);
        }

        $this->actingAs(User::factory()->create())
            ->patch("/receipts/{$receipt->id}/returned", ['items' => [['id' => $cola->id, 'returned_quantity' => 0]]])
            ->assertForbidden();
    }

    public function test_categories_without_receipts_stay_out_of_coverage(): void
    {
        $this->travelTo(CarbonImmutable::create(2026, 11, 20));

        // skupina bez dokladov a jej podkategória, ktorá príznak dedí
        $car = Category::create(['user_id' => $this->user->id, 'name' => 'Auto', 'type' => 'expense', 'color' => '#845ef7', 'icon' => 'car', 'position' => 3]);
        $leasing = Category::create(['user_id' => $this->user->id, 'parent_id' => $car->id, 'name' => 'Lízing', 'type' => 'expense', 'color' => '#845ef7', 'icon' => 'car', 'position' => 1]);

        $this->actingAs($this->user)
            ->put("/categories/{$car->id}", ['name' => 'Auto', 'color' => '#845ef7', 'icon' => 'car', 'no_receipt' => true])
            ->assertSessionHasNoErrors();
        $this->assertTrue($car->fresh()->no_receipt);

        $this->expense(['amount' => 20, 'date' => '2026-11-15']);
        $this->expense(['amount' => 400, 'date' => '2026-11-01', 'category_id' => $leasing->id]);
        $this->expense(['amount' => 30, 'date' => '2026-11-02', 'category_id' => null]);

        // lízing sa neráta, výdavok bez kategórie áno
        $coverage = $this->itemsPage()['coverage'];
        $this->assertSame(2, $coverage['transactions']);
        $this->assertSame(0, $coverage['withReceipt']);
        $this->assertEqualsWithDelta(50.0, $coverage['amount'], 0.001);

        // keď k takej platbe doklad výnimočne je, ráta sa
        $this->receiptOn('2026-11-03', 'Servis', [$this->item('OLEJ', 'Olej', 'ine', 45.0)], ['category_id' => $leasing->id]);
        $coverage = $this->itemsPage()['coverage'];
        $this->assertSame(3, $coverage['transactions']);
        $this->assertSame(1, $coverage['withReceipt']);

        // zoznam transakcií dostane kategórie, pri ktorých bloček nepýta
        $ids = $this->actingAs($this->user)->get('/transactions')->assertOk()->viewData('page')['props']['receiptlessCategoryIds'];
        $this->assertEqualsCanonicalizing([$car->id, $leasing->id], $ids);
    }
}
