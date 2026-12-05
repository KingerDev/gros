<?php

namespace App\Services\Receipts;

use App\Models\Receipt;
use App\Models\ReceiptItem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Prečíta nahratý bloček a uloží jeho položky.
 *
 * Ten istý výrobok (rovnaký text na bločku) sa má volať a zaraďovať stále
 * rovnako bez ohľadu na to, čo model vráti nabudúce:
 *  - ručná oprava (edited) platí vždy,
 *  - inak nový bloček preberá názov a kategóriu z poslednej uloženej položky,
 *  - „Prečítať znova" naopak verí čerstvému výstupu modelu a prenesie ho aj
 *    na ostatné neopravené položky s rovnakým textom (napr. po pridaní kategórií).
 */
class ReceiptProcessor
{
    /** O toľko sa smie súčet položiek líšiť od sumy dokladu (zaokrúhľovanie). */
    protected const TOLERANCE = 0.011;

    public function __construct(protected ReceiptExtractor $extractor, protected ItemCategories $categories) {}

    /**
     * @param  bool  $reread  opätovné čítanie toho istého súboru (nie nový ani nahradený doklad)
     *
     * @throws DuplicateReceiptException keď je ten istý doklad už pri inej transakcii
     */
    public function process(Receipt $receipt, bool $reread = false): Receipt
    {
        try {
            $file = Storage::disk(config('receipts.disk'))->get($receipt->file_path);
            if ($file === null) {
                throw new ReceiptExtractionException('Súbor bločku sa nenašiel, nahraj ho znova.');
            }

            $data = $this->extractor->extract($file, $receipt->mime(), $this->categories->assignable($receipt->user_id));

            if (! ($data['is_receipt'] ?? false) || empty($data['items'])) {
                throw new ReceiptExtractionException($receipt->isImage()
                    ? 'Z fotky sa nepodarilo prečítať položky. Odfoť doklad celý, ostro a pri dobrom svetle.'
                    : 'V súbore sa nenašli položky nákupu — je to bloček alebo faktúra?');
            }
        } catch (ReceiptExtractionException $e) {
            return $this->fail($receipt, $e->getMessage());
        }

        $uid = filled($data['uid'] ?? null) ? Str::limit(trim($data['uid']), 64, '') : null;

        if ($uid !== null) {
            $existing = Receipt::where('user_id', $receipt->user_id)->where('uid', $uid)->whereKeyNot($receipt->id)->first();
            // ten istý doklad nahratý kedysi v okne novej transakcie, ktorá sa neuložila — ustúpi
            if ($existing && $existing->transaction_id === null) {
                $existing->delete();
            } elseif ($existing) {
                throw new DuplicateReceiptException($existing);
            }
        }

        $items = $this->normalize($receipt->user_id, $data['items']);
        $items = $this->applyRemembered($receipt, $items, $reread);
        if ($reread) {
            $items = $this->keepReturned($receipt, $items);
        }

        $total = round((float) $data['total'], 2);
        $sum = round(array_sum(array_column($items, 'total')), 2);

        DB::transaction(function () use ($receipt, $data, $uid, $items, $total, $sum, $reread) {
            $receipt->items()->delete();
            $receipt->items()->createMany($items);

            if ($reread) {
                $this->spreadFresh($receipt, $items);
            }

            $receipt->update([
                'uid' => $uid,
                'merchant' => filled($data['merchant'] ?? null) ? Str::limit(trim($data['merchant']), 191, '') : null,
                'issued_at' => $this->parseDate($data['issued_at'] ?? null),
                'total' => $total,
                'status' => abs($sum - $total) <= self::TOLERANCE ? Receipt::STATUS_OK : Receipt::STATUS_MISMATCH,
                'error' => null,
            ]);
        });

        $this->categories->prune($receipt->user_id);

        return $receipt->load('items');
    }

    protected function fail(Receipt $receipt, string $message): Receipt
    {
        $receipt->update(['status' => Receipt::STATUS_FAILED, 'error' => Str::limit($message, 191, '')]);

        return $receipt;
    }

    /**
     * Výstup modelu do tvaru riadkov tabuľky — schéma ho síce zaručuje,
     * ale čísla a dĺžky reťazcov si radšej postrážime sami.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    protected function normalize(int $userId, array $items): array
    {
        $rows = [];

        foreach (array_values($items) as $i => $item) {
            $raw = Str::limit(Str::squish((string) ($item['raw_name'] ?? '')), 191, '');
            $name = Str::limit(Str::squish((string) ($item['name'] ?? '')), 191, '');
            if ($raw === '' && $name === '') {
                continue;
            }

            $quantity = round((float) ($item['quantity'] ?? 1), 3);
            $unitPrice = round((float) ($item['unit_price'] ?? 0), 2);
            $discount = round(abs((float) ($item['discount'] ?? 0)), 2);
            $total = round((float) ($item['total'] ?? 0), 2);

            // Jednotková cena musí sedieť so sumou riadku. Keď nesedí (typicky cena bez DPH
            // z faktúry), verí sa sume — tá je kontrolovaná oproti dokladu — a cena sa dopočíta.
            if ($quantity > 0 && abs($quantity * $unitPrice - $discount - $total) > 0.02) {
                $unitPrice = round(($total + $discount) / $quantity, 2);
            }

            $rows[] = [
                'position' => $i,
                'raw_name' => $raw !== '' ? $raw : $name,
                'name' => $name !== '' ? $name : $raw,
                // zľavy a zálohy kategóriu v rozhraní nemajú — nech kvôli nim nevznikajú nové
                'category' => ($item['kind'] ?? '') === ReceiptItem::KIND_ITEM || ! in_array($item['kind'] ?? '', ReceiptItem::KINDS, true)
                    ? $this->categories->resolve($userId, $item['category'] ?? null, $item['new_category'] ?? null)
                    : ItemCategories::FALLBACK,
                'kind' => in_array($item['kind'] ?? '', ReceiptItem::KINDS, true) ? $item['kind'] : ReceiptItem::KIND_ITEM,
                'quantity' => $quantity,
                'unit' => filled($item['unit'] ?? null) ? Str::limit(trim($item['unit']), 16, '') : null,
                'unit_price' => $unitPrice,
                'discount' => $discount,
                'total' => $total,
            ];
        }

        return $rows;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    protected function applyRemembered(Receipt $receipt, array $items, bool $reread): array
    {
        $assignable = $this->categories->assignable($receipt->user_id);

        $known = ReceiptItem::query()
            ->join('receipts', 'receipts.id', '=', 'receipt_items.receipt_id')
            ->where('receipts.user_id', $receipt->user_id)
            ->whereIn('receipt_items.raw_name', array_unique(array_column($items, 'raw_name')))
            // opravené idú na koniec, v rámci nich neskoršie — keyBy nechá posledný záznam
            ->orderBy('receipt_items.edited')
            ->orderBy('receipt_items.id')
            ->get(['receipt_items.raw_name', 'receipt_items.name', 'receipt_items.category', 'receipt_items.edited'])
            ->keyBy('raw_name');

        foreach ($items as &$item) {
            $item['edited'] = false;

            $hit = $known->get($item['raw_name']);
            if (! $hit) {
                continue;
            }

            if ($hit->edited) {
                $item['name'] = $hit->name;
                $item['category'] = $hit->category;
                $item['edited'] = true;
            } elseif (! $reread) {
                $item['name'] = $hit->name;
                // Stará široká kategória ani „Iné" nemajú prebiť podrobnejšiu, ktorú teraz
                // vybral model — „Iné" bez ručnej opravy znamená len „vtedy sa nič nehodilo".
                if (isset($assignable[$hit->category]) && $hit->category !== ItemCategories::FALLBACK) {
                    $item['category'] = $hit->category;
                }
            }
        }

        return $items;
    }

    /**
     * Po opätovnom čítaní: čerstvý názov a kategória sa prenesú na ostatné
     * neopravené položky s rovnakým textom, nech sa výrobok nevolá dvojako.
     *
     * @param  list<array<string, mixed>>  $items
     */
    protected function spreadFresh(Receipt $receipt, array $items): void
    {
        foreach (collect($items)->where('edited', false)->keyBy('raw_name') as $rawName => $item) {
            ReceiptItem::query()
                ->where('raw_name', $rawName)
                ->where('edited', false)
                ->where('receipt_id', '<>', $receipt->id)
                ->whereIn('receipt_id', Receipt::where('user_id', $receipt->user_id)->select('id'))
                ->update(['name' => $item['name'], 'category' => $item['category']]);
        }
    }

    /**
     * Opätovné čítanie toho istého súboru položky zmaže a založí nanovo —
     * ručne označené vrátenia sa prenesú na položky s rovnakým textom
     * (pri viacerých rovnakých riadkoch v poradí, ako idú za sebou).
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    protected function keepReturned(Receipt $receipt, array $items): array
    {
        $marked = $receipt->items()->get(['raw_name', 'returned_quantity'])
            ->groupBy('raw_name')
            ->map(fn ($rows) => $rows->pluck('returned_quantity')->map(fn ($v) => (float) $v)->all())
            ->all();

        foreach ($items as &$item) {
            $returned = isset($marked[$item['raw_name']]) ? (float) array_shift($marked[$item['raw_name']]) : 0.0;
            $item['returned_quantity'] = $item['kind'] === ReceiptItem::KIND_ITEM ? min($returned, max(0.0, (float) $item['quantity'])) : 0.0;
        }

        return $items;
    }

    protected function parseDate(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }
}
