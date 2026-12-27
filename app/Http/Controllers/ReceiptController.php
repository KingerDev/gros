<?php

namespace App\Http\Controllers;

use App\Models\Receipt;
use App\Models\ReceiptItem;
use App\Models\Transaction;
use App\Services\AnalyticsService;
use App\Services\Receipts\DuplicateReceiptException;
use App\Services\Receipts\ItemCategories;
use App\Services\Receipts\ReceiptExtractionException;
use App\Services\Receipts\ReceiptImage;
use App\Services\Receipts\ReceiptItemAnalytics;
use App\Services\Receipts\ReceiptProcessor;
use App\Services\Receipts\SplitSuggester;
use App\Services\SplitService;
use App\Support\Period;
use Aws\Exception\AwsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReceiptController extends Controller
{
    /** Položky z bločkov: čo kupujem najviac a ako sa to mení. */
    public function index(Request $request, ReceiptItemAnalytics $items, AnalyticsService $analytics, ItemCategories $categories): Response
    {
        $user = $request->user();
        $period = Period::fromRequest($request);

        return Inertia::render('gros/Items', [
            'period' => $period->toArray(),
            'dataRange' => $analytics->dataRange($user),
            'itemCategories' => $categories->labels($user->id),
            ...$items->report($user, $period),
        ]);
    }

    /** Detail jednej položky za celú históriu: nákupy, cena v čase, obchody (JSON pre okno na stránke Položky). */
    public function itemDetail(Request $request, ReceiptItemAnalytics $items, ItemCategories $categories): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:191']]);

        $detail = $items->detail($request->user(), $data['name']);
        abort_if($detail === null, 404);

        return response()->json($detail + [
            'categoryLabel' => $categories->labels($request->user()->id)[$detail['category']] ?? $detail['category'],
        ]);
    }

    /**
     * Doklad nahratý v okne novej transakcie, ešte pred jej uložením: prečíta sa
     * a vráti sumu, dátum a obchod na predvyplnenie formulára. K transakcii sa
     * pripojí pri jej uložení (TransactionController@store, pole receipt_id).
     */
    public function draft(Request $request, ReceiptProcessor $processor, ReceiptImage $images, ItemCategories $categories): JsonResponse
    {
        $user = $request->user();

        // rozpracované doklady, ku ktorým sa transakcia nikdy neuložila (zavreté okno, pád spojenia)
        $user->receipts()->whereNull('transaction_id')->where('created_at', '<', now()->subDay())->get()->each->delete();

        [$path, $name] = $this->saveUpload($request, $user->id, $images);

        $receipt = Receipt::create([
            'user_id' => $user->id,
            'transaction_id' => null,
            'file_path' => $path,
            'original_name' => $name,
            'status' => Receipt::STATUS_FAILED,
        ]);

        try {
            $processor->process($receipt);
        } catch (DuplicateReceiptException $e) {
            $receipt->delete();

            throw ValidationException::withMessages(['file' => $this->duplicateMessage($e)]);
        }

        if ($receipt->status === Receipt::STATUS_FAILED) {
            $error = $receipt->error ?? 'Doklad sa nepodarilo prečítať.';
            $receipt->delete();

            throw ValidationException::withMessages(['file' => $error]);
        }

        return response()->json([
            'id' => $receipt->id,
            'status' => $receipt->status,
            'merchant' => $receipt->merchant,
            'total' => $receipt->total === null ? null : (float) $receipt->total,
            'date' => $receipt->issued_at?->toDateString(),
            'items_count' => $receipt->items->count(),
            // na kontrolu ešte pred uložením transakcie; upraviť sa dajú až potom
            'items' => $this->draftItems($receipt, $categories->labels($user->id)),
        ]);
    }

    /**
     * @param  array<string, string>  $labels
     * @return list<array<string, mixed>>
     */
    protected function draftItems(Receipt $receipt, array $labels): array
    {
        return $receipt->items->map(fn (ReceiptItem $i) => [
            'name' => $i->name,
            'kind' => $i->kind,
            'category' => $labels[$i->category] ?? $i->category,
            'quantity' => (float) $i->quantity,
            'total' => (float) $i->total,
        ])->values()->all();
    }

    /**
     * Zahodí doklad nahratý v okne novej transakcie, keď sa okno zavrie bez uloženia.
     * Doklad, ktorý sa medzitým k transakcii pripojil, nechá na pokoji — okno sa po
     * úspešnom uložení zatvára tou istou cestou a nemá ako vedieť, že už nie je rozpracovaný.
     */
    public function discardDraft(Request $request, Receipt $receipt): JsonResponse
    {
        abort_unless($receipt->user_id === $request->user()->id, 403);

        if ($receipt->transaction_id === null) {
            $receipt->delete();
        }

        return response()->json(['ok' => true]);
    }

    /** Nahrá doklad (PDF alebo fotku) k výdavku a hneď z neho vyčíta položky. Existujúci nahradí. */
    public function store(Request $request, Transaction $transaction, ReceiptProcessor $processor, ReceiptImage $images, SplitService $splits): RedirectResponse
    {
        abort_unless($transaction->user_id === $request->user()->id, 403);

        // doklad je pri rozdelenej platbe jeden, drží ho prvá časť
        $transaction = $splits->head($transaction);

        if ($transaction->isRefund()) {
            return $this->attachCreditNote($request, $transaction, $images);
        }

        if ($transaction->type !== 'expense') {
            throw ValidationException::withMessages(['file' => 'Bloček sa dá priložiť len k výdavku.']);
        }

        [$path, $name] = $this->saveUpload($request, $transaction->user_id, $images);
        $disk = Storage::disk(config('receipts.disk'));

        // Nahradenie: záznam ostáva, mení sa len súbor — starý sa zahodí až po úspechu
        $receipt = $transaction->receipt;
        $oldPath = $receipt?->file_path;
        $oldName = $receipt?->original_name;

        if ($receipt) {
            $receipt->update(['file_path' => $path, 'original_name' => $name]);
        } else {
            $receipt = Receipt::create([
                'user_id' => $transaction->user_id,
                'transaction_id' => $transaction->id,
                'file_path' => $path,
                'original_name' => $name,
                'status' => Receipt::STATUS_FAILED,
            ]);
        }

        try {
            // iný súbor = iný doklad, staré označenia vrátených kusov k nemu nepatria
            $processor->process($receipt);
        } catch (DuplicateReceiptException $e) {
            // nový súbor patrí inej transakcii — vráť všetko do pôvodného stavu
            if ($oldPath) {
                $receipt->update(['file_path' => $oldPath, 'original_name' => $oldName]);
                $disk->delete($path);
            } else {
                $receipt->delete();
            }

            throw ValidationException::withMessages(['file' => $this->duplicateMessage($e)]);
        }

        if ($oldPath) {
            $disk->delete($oldPath);

            if ($receipt->status === Receipt::STATUS_FAILED) {
                // položky starého súboru k novému nepatria
                $receipt->items()->delete();
                $receipt->update(['uid' => null, 'merchant' => null, 'issued_at' => null, 'total' => null]);
            }
        }

        return back()->with(...$this->flash($receipt));
    }

    /**
     * Dobropis k vráteniu peňazí: uloží sa len ako príloha na otvorenie. Položky
     * sa z neho nečítajú — čo sa vrátilo, sa značí na doklade pôvodného nákupu.
     */
    protected function attachCreditNote(Request $request, Transaction $refund, ReceiptImage $images): RedirectResponse
    {
        [$path, $name] = $this->saveUpload($request, $refund->user_id, $images);

        $receipt = $refund->receipt;
        $oldPath = $receipt?->file_path;

        if ($receipt) {
            $receipt->update(['file_path' => $path, 'original_name' => $name]);
            Storage::disk(config('receipts.disk'))->delete($oldPath);
        } else {
            Receipt::create([
                'user_id' => $refund->user_id,
                'transaction_id' => $refund->id,
                'file_path' => $path,
                'original_name' => $name,
                'status' => Receipt::STATUS_ATTACHED,
            ]);
        }

        return back()->with('success', 'Dobropis priložený.');
    }

    /** Znova prečíta už nahratý súbor (po chybe alebo keď položky nesedia). */
    public function reprocess(Request $request, Receipt $receipt, ReceiptProcessor $processor): RedirectResponse
    {
        abort_unless($receipt->user_id === $request->user()->id, 403);
        // dobropis je len príloha, nič sa z neho nečíta
        abort_if($receipt->status === Receipt::STATUS_ATTACHED, 422);

        // Súbor zmizol (napr. úložisko bez trvalého volume po deployi): už prečítané
        // položky tým netrpia, takže bloček ostáva, ako je — len sa nedá čítať znova.
        if (! Storage::disk(config('receipts.disk'))->exists($receipt->file_path)) {
            return back()->with('error', 'Súbor dokladu už na serveri nie je — položky ostali, ale na opätovné čítanie ho nahraj znova.');
        }

        set_time_limit(120);

        try {
            $processor->process($receipt, reread: true);
        } catch (DuplicateReceiptException $e) {
            throw ValidationException::withMessages(['file' => $this->duplicateMessage($e)]);
        }

        return back()->with(...$this->flash($receipt));
    }

    /** Položky dokladu s navrhnutou kategóriou výdavku — podklad pre rozdelenie platby (JSON). */
    public function split(Request $request, Receipt $receipt, SplitSuggester $suggester): JsonResponse
    {
        abort_unless($receipt->user_id === $request->user()->id, 403);

        return response()->json(['items' => $suggester->items($receipt)]);
    }

    /** Nahratý doklad (PDF alebo fotka) — len vlastníkovi. */
    public function file(Request $request, Receipt $receipt): StreamedResponse
    {
        abort_unless($receipt->user_id === $request->user()->id, 403);

        $disk = Storage::disk(config('receipts.disk'));
        abort_unless($disk->exists($receipt->file_path), 404);

        return $disk->response(
            $receipt->file_path,
            'blocek-'.$receipt->id.($receipt->isImage() ? '.jpg' : '.pdf'),
            ['Content-Type' => $receipt->mime(), 'X-Content-Type-Options' => 'nosniff'],
        );
    }

    public function destroy(Request $request, Receipt $receipt): RedirectResponse
    {
        abort_unless($receipt->user_id === $request->user()->id, 403);

        $attached = $receipt->status === Receipt::STATUS_ATTACHED;
        $receipt->delete();

        return back()->with('success', $attached ? 'Dobropis odstránený.' : 'Bloček odstránený.');
    }

    /**
     * Oprava názvu alebo kategórie položky. Platí pre všetky položky s rovnakým
     * textom na bločku — minulé aj budúce (ReceiptProcessor si ju pamätá).
     */
    public function updateItem(Request $request, ReceiptItem $item, ItemCategories $categories): RedirectResponse
    {
        abort_unless($item->receipt->user_id === $request->user()->id, 403);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:191'],
            'category' => ['required', Rule::in(array_map('strval', array_keys($categories->labels($request->user()->id))))],
        ]);

        ReceiptItem::query()
            ->where('raw_name', $item->raw_name)
            ->whereIn('receipt_id', $request->user()->receipts()->select('id'))
            ->update(['name' => Str::squish($data['name']), 'category' => $data['category'], 'edited' => true]);

        $categories->prune($request->user()->id);

        return back()->with('success', 'Položka upravená.');
    }

    /**
     * Označí, koľko kusov položky sa vrátilo do obchodu (0 = nič). Tá časť sa
     * prestane rátať v prehľade Položky; zostatky ani vrátenia transakcií sa nemenia.
     */
    public function returnItem(Request $request, ReceiptItem $item): RedirectResponse
    {
        abort_unless($item->receipt->user_id === $request->user()->id, 403);

        if ($item->kind !== ReceiptItem::KIND_ITEM) {
            throw ValidationException::withMessages(['returned_quantity' => 'Vrátiť sa dá len tovar, nie záloha ani zľava.']);
        }

        $data = $request->validate([
            'returned_quantity' => ['required', 'numeric', 'min:0', 'max:'.(float) $item->quantity],
        ], [
            'returned_quantity.max' => 'Vrátiť sa nedá viac, než sa kúpilo.',
        ]);

        $item->update(['returned_quantity' => $data['returned_quantity']]);

        return back()->with('success', (float) $data['returned_quantity'] > 0 ? 'Položka označená ako vrátená.' : 'Vrátenie položky zrušené.');
    }

    /**
     * Overí nahratý súbor a uloží ho na disk dokladov (fotku zmenšenú ako JPEG).
     *
     * @return array{0: string, 1: string} cesta na disku a pôvodný názov súboru
     */
    protected function saveUpload(Request $request, int $userId, ReceiptImage $images): array
    {
        $request->validate([
            // fotky z mobilu bývajú veľké — pred uložením sa zmenšia (ReceiptImage)
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:20480'],
        ], [
            'file.mimes' => 'Nahraj doklad ako PDF alebo fotku (JPG, PNG, WebP).',
            'file.max' => 'Súbor môže mať najviac 20 MB.',
            'file.uploaded' => 'Súbor sa nepodarilo nahrať — je príliš veľký.',
        ]);

        // čítanie dokladu je jedno volanie modelu — trvá sekundy, nie milisekundy
        set_time_limit(120);

        $file = $request->file('file');
        $disk = Storage::disk(config('receipts.disk'));
        $folder = 'receipts/'.$userId;

        if ($file->getMimeType() === 'application/pdf') {
            $path = $file->storeAs($folder, Str::uuid().'.pdf', ['disk' => config('receipts.disk')]);
        } else {
            try {
                $jpeg = $images->toJpeg($file->getRealPath());
            } catch (ReceiptExtractionException $e) {
                throw ValidationException::withMessages(['file' => $e->getMessage()]);
            }
            $path = $folder.'/'.Str::uuid().'.jpg';
            $path = $disk->put($path, $jpeg) ? $path : false;
        }

        // disk má vypnuté výnimky — nedostupné úložisko (napr. zlé S3 kľúče) sa prejaví len ako false
        if (! $path) {
            throw ValidationException::withMessages(['file' => 'Súbor sa nepodarilo uložiť'.$this->storageFailure().'.']);
        }

        return [$path, Str::limit($file->getClientOriginalName(), 191, '')];
    }

    /**
     * Prečo úložisko odmietlo zápis. Disk má výnimky vypnuté, takže sa zápis skúsi
     * ešte raz na jeho kópii s výnimkami: celá chyba ide do logu, do hlášky len
     * krátky kód (pri S3 napr. InvalidAccessKeyId, NoSuchBucket) — bez neho sa
     * zlé nastavenie úložiska nedá rozoznať od výpadku.
     */
    protected function storageFailure(): string
    {
        $name = config('receipts.disk');

        try {
            $probe = Storage::build([...config("filesystems.disks.{$name}"), 'throw' => true]);
            $probe->put('receipts/.probe', 'x');
            $probe->delete('receipts/.probe');

            return ', skús to znova';
        } catch (\Throwable $e) {
            report($e);

            for ($cause = $e; $cause; $cause = $cause->getPrevious()) {
                if ($cause instanceof AwsException) {
                    return ' (úložisko: '.($cause->getAwsErrorCode() ?: 'HTTP '.$cause->getStatusCode() ?: class_basename($cause)).')';
                }
            }

            return ' (úložisko: '.class_basename($e).')';
        }
    }

    /**
     * Označí vrátené kusy pri viacerých položkách dokladu naraz — keď appka podľa
     * vrátenej sumy navrhne, čo sa vrátilo, potvrdí sa to jedným krokom.
     */
    public function returnItems(Request $request, Receipt $receipt): RedirectResponse
    {
        abort_unless($receipt->user_id === $request->user()->id, 403);

        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.id' => ['required', 'integer'],
            'items.*.returned_quantity' => ['required', 'numeric', 'min:0'],
        ]);

        $items = $receipt->items()->where('kind', ReceiptItem::KIND_ITEM)->get()->keyBy('id');

        foreach ($data['items'] as $i => $row) {
            $item = $items->get($row['id']);
            if (! $item || (float) $row['returned_quantity'] > (float) $item->quantity) {
                throw ValidationException::withMessages(["items.$i.returned_quantity" => 'Vrátiť sa nedá viac, než sa kúpilo.']);
            }
        }

        DB::transaction(function () use ($data, $items) {
            foreach ($data['items'] as $row) {
                $items->get($row['id'])->update(['returned_quantity' => $row['returned_quantity']]);
            }
        });

        return back()->with('success', 'Vrátené položky označené.');
    }

    protected function duplicateMessage(DuplicateReceiptException $e): string
    {
        $date = $e->existing->transaction?->date?->format('d.m.Y');

        return 'Tento bloček je už priložený k inej transakcii'.($date ? " ($date)" : '').'.';
    }

    /** @return array{0: string, 1: string} */
    protected function flash(Receipt $receipt): array
    {
        return match ($receipt->status) {
            Receipt::STATUS_OK => ['success', 'Bloček prečítaný.'],
            Receipt::STATUS_MISMATCH => ['success', 'Bloček prečítaný, ale súčet položiek nesedí so sumou dokladu — skontroluj ho.'],
            default => ['error', $receipt->error ?? 'Bloček sa nepodarilo prečítať.'],
        };
    }
}
