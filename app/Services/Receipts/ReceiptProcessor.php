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
 * Názov a kategóriu položky, ktorú už používateľ má (rovnaký text na bločku),
 * berie z poslednej uloženej — tak sa pamätajú ručné opravy a ten istý výrobok
 * sa volá stále rovnako bez ohľadu na to, čo model vráti nabudúce.
 */
class ReceiptProcessor
{
    /** O toľko sa smie súčet položiek líšiť od sumy dokladu (zaokrúhľovanie). */
    protected const TOLERANCE = 0.011;

    public function __construct(protected ReceiptExtractor $extractor) {}

    /**
     * @throws DuplicateReceiptException keď je ten istý doklad už pri inej transakcii
     */
    public function process(Receipt $receipt, bool $keepReturned = true): Receipt
    {
        try {
            $pdf = Storage::disk(config('receipts.disk'))->get($receipt->file_path);
            if ($pdf === null) {
                throw new ReceiptExtractionException('Súbor bločku sa nenašiel, nahraj ho znova.');
            }

            $data = $this->extractor->extract($pdf);

            if (! ($data['is_receipt'] ?? false) || empty($data['items'])) {
                throw new ReceiptExtractionException('V súbore sa nenašli položky nákupu — je to bloček alebo faktúra?');
            }
        } catch (ReceiptExtractionException $e) {
            return $this->fail($receipt, $e->getMessage());
        }

        $uid = filled($data['uid'] ?? null) ? Str::limit(trim($data['uid']), 64, '') : null;

        if ($uid !== null) {
            $existing = Receipt::where('user_id', $receipt->user_id)->where('uid', $uid)->whereKeyNot($receipt->id)->first();
            if ($existing) {
                throw new DuplicateReceiptException($existing);
            }
        }

        $items = $this->normalize($data['items']);
        $items = $this->applyRemembered($receipt->user_id, $items);
        if ($keepReturned) {
            $items = $this->keepReturned($receipt, $items);
        }

        $total = round((float) $data['total'], 2);
        $sum = round(array_sum(array_column($items, 'total')), 2);

        DB::transaction(function () use ($receipt, $data, $uid, $items, $total, $sum) {
            $receipt->items()->delete();
            $receipt->items()->createMany($items);

            $receipt->update([
                'uid' => $uid,
                'merchant' => filled($data['merchant'] ?? null) ? Str::limit(trim($data['merchant']), 191, '') : null,
                'issued_at' => $this->parseDate($data['issued_at'] ?? null),
                'total' => $total,
                'status' => abs($sum - $total) <= self::TOLERANCE ? Receipt::STATUS_OK : Receipt::STATUS_MISMATCH,
                'error' => null,
            ]);
        });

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
    protected function normalize(array $items): array
    {
        $categories = config('receipts.categories');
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
                'category' => isset($categories[$item['category'] ?? '']) ? $item['category'] : 'ine',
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
    protected function applyRemembered(int $userId, array $items): array
    {
        $known = ReceiptItem::query()
            ->join('receipts', 'receipts.id', '=', 'receipt_items.receipt_id')
            ->where('receipts.user_id', $userId)
            ->whereIn('receipt_items.raw_name', array_unique(array_column($items, 'raw_name')))
            ->orderBy('receipt_items.id')
            ->get(['receipt_items.raw_name', 'receipt_items.name', 'receipt_items.category'])
            // neskorší záznam prepíše skorší — ostane posledný známy názov
            ->keyBy('raw_name');

        foreach ($items as &$item) {
            if ($hit = $known->get($item['raw_name'])) {
                $item['name'] = $hit->name;
                $item['category'] = $hit->category;
            }
        }

        return $items;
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
