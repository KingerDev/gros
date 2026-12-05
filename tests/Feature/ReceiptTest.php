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
                $this->item('Tiger energy speed', 'Tiger Speed', 'nealko', 0.99, ['unit_price' => 1.55, 'discount' => 0.56]),
                $this->item('ZÁLOHA PLECH JZO', 'Záloha plechovka', 'ine', 0.15, ['kind' => 'deposit']),
                $this->item('Tiger Aura Pink', 'Tiger Aura Pink', 'nealko', 0.99, ['unit_price' => 1.55, 'discount' => 0.56]),
                $this->item('ZÁLOHA PLECH JZO', 'Záloha plechovka', 'ine', 0.15, ['kind' => 'deposit']),
                $this->item('COCA-COLA ZERO 2L', 'Coca-Cola Zero', 'nealko', 1.89),
                $this->item('ZÁLOHA PET JZO', 'Záloha PET', 'ine', 0.15, ['kind' => 'deposit']),
                $this->item('Doritos GoldenS90g', 'Doritos', 'slane', 1.99),
            ],
        ], $override);
    }

    /** @param  array<string, mixed>  $extra */
    protected function item(string $raw, string $name, string $category, float $total, array $extra = []): array
    {
        return array_merge([
            'raw_name' => $raw, 'name' => $name, 'category' => $category, 'kind' => 'item',
            'quantity' => 1, 'unit' => 'ks', 'unit_price' => $total, 'discount' => 0, 'total' => $total,
        ], $extra);
    }

    /** Nahradí čítanie dokladu pevnou odpoveďou — testy nevolajú API. */
    protected function fakeExtractor(array|ReceiptExtractionException $result): void
    {
        $this->app->bind(ReceiptExtractor::class, fn () => new class($result) implements ReceiptExtractor
        {
            public function __construct(protected array|ReceiptExtractionException $result) {}

            public function extract(string $pdf): array
            {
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
            'items' => [$this->item('COCA-COLA ZERO 2L', 'Coca-Cola Zero', 'nealko', 1.89)],
        ]));
        $second = $this->expense(['amount' => 1.89]);
        $this->upload($second);

        $item = $second->receipt->items->first();
        $this->assertSame('Kola bez cukru', $item->name);
        $this->assertSame('sladkosti', $item->category);

        // oprava jednej zmení všetky rovnaké, ale nie cudzie
        $this->actingAs($this->user)->patch("/receipt-items/{$item->id}", ['name' => 'Coca-Cola Zero', 'category' => 'nealko']);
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
            'items' => [$this->item('COCA-COLA ZERO 2L', 'Coca-Cola Zero', 'nealko', 1.89)],
        ]));
        $this->upload($this->expense(['amount' => 1.89, 'date' => '2026-10-05']));

        // vylúčená z analýzy sa neráta
        $this->fakeExtractor($this->billa([
            'uid' => 'O-44444444444444444444444444444444',
            'total' => 50,
            'items' => [$this->item('WHISKY', 'Whisky', 'alkohol', 50)],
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

        $nealko = collect($props['categories'])->firstWhere('key', 'nealko');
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
                $this->item('Forma na samrole', 'Forma na šamrole', 'domacnost', 11.38, ['quantity' => 2, 'unit_price' => 5.69]),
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
        $this->assertEqualsWithDelta(5.69, collect($props['categories'])->firstWhere('key', 'domacnost')['spent'], 0.001);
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
                $this->item('Dámske ponožky Daisy', 'Dámske ponožky Daisy', 'oblecenie', 15.90, ['unit' => 'pár', 'unit_price' => 12.93]),
                $this->item('Doprava Packeta Z-BOX', 'Doprava Packeta Z-BOX', 'doprava', 2.50, ['unit_price' => 2.03]),
                // správny riadok so zľavou ostáva nedotknutý
                $this->item('Tiger energy speed', 'Tiger Speed', 'nealko', 0.00, ['unit_price' => 1.55, 'discount' => 1.55]),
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
}
