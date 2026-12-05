<?php

namespace App\Services\Receipts;

use App\Models\ReceiptItem;
use App\Models\User;
use App\Support\Period;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Čo kupujem: položky z bločkov zoskupené podľa názvu a kategórie.
 *
 * Obdobie sa berie z dátumu transakcie (rovnako ako všade inde), nie z času
 * na bločku. Transakcie vylúčené z analýzy sa nerátajú; zálohy za obaly sú
 * vedené zvlášť, lebo to nie sú minuté peniaze. Kusy označené ako vrátené
 * sa z útraty aj z množstva odrátajú.
 */
class ReceiptItemAnalytics
{
    /** @return array<string, mixed> */
    public function report(User $user, Period $period): array
    {
        $previous = $period->comparable();

        $items = $this->base($user, $period)
            ->where('receipt_items.kind', ReceiptItem::KIND_ITEM)
            // celé vrátená položka nie je nákup — v rebríčku nemá čo robiť
            ->whereColumn('receipt_items.returned_quantity', '<', 'receipt_items.quantity')
            ->groupBy('receipt_items.name', 'receipt_items.category')
            ->orderByDesc('spent')
            ->limit(200)
            ->get([
                'receipt_items.name',
                'receipt_items.category',
                DB::raw('SUM'.ReceiptItem::KEPT_TOTAL.' as spent'),
                DB::raw('COUNT(DISTINCT receipt_items.receipt_id) as purchases'),
                DB::raw('SUM'.ReceiptItem::KEPT_QUANTITY.' as quantity'),
                DB::raw('MAX(receipt_items.unit) as unit'),
            ])
            ->map(fn ($r) => [
                'name' => $r->name,
                'category' => $r->category,
                'spent' => round((float) $r->spent, 2),
                'purchases' => (int) $r->purchases,
                'quantity' => round((float) $r->quantity, 3),
                'unit' => $r->unit,
            ])
            ->values();

        $current = $this->byCategory($user, $period);
        $before = $previous ? $this->byCategory($user, $previous) : [];

        $categories = collect(array_unique([...array_keys($current), ...array_keys($before)]))
            ->map(fn (string $key) => [
                'key' => $key,
                'spent' => $current[$key] ?? 0.0,
                'previous' => $previous ? ($before[$key] ?? 0.0) : null,
            ])
            ->sortByDesc('spent')
            ->values();

        $totals = $this->base($user, $period)
            ->selectRaw('COUNT(DISTINCT receipt_items.receipt_id) as receipts')
            ->selectRaw('SUM(CASE WHEN receipt_items.kind = ? THEN receipt_items.total ELSE 0 END) as deposits', [ReceiptItem::KIND_DEPOSIT])
            ->selectRaw('SUM(CASE WHEN receipt_items.kind <> ? THEN '.ReceiptItem::KEPT_TOTAL.' ELSE 0 END) as spent', [ReceiptItem::KIND_DEPOSIT])
            ->first();

        return [
            'items' => $items,
            'categories' => $categories,
            'previousLabel' => $previous?->label,
            'totals' => [
                'receipts' => (int) ($totals->receipts ?? 0),
                'spent' => round((float) ($totals->spent ?? 0), 2),
                'deposits' => round((float) ($totals->deposits ?? 0), 2),
            ],
        ];
    }

    /** @return array<string, float> kategória → minuté */
    protected function byCategory(User $user, Period $period): array
    {
        return $this->base($user, $period)
            ->where('receipt_items.kind', ReceiptItem::KIND_ITEM)
            ->groupBy('receipt_items.category')
            ->get(['receipt_items.category', DB::raw('SUM'.ReceiptItem::KEPT_TOTAL.' as spent')])
            ->pluck('spent', 'category')
            ->map(fn ($v) => round((float) $v, 2))
            ->all();
    }

    protected function base(User $user, Period $period): Builder
    {
        $query = DB::table('receipt_items')
            ->join('receipts', 'receipts.id', '=', 'receipt_items.receipt_id')
            ->join('transactions', 'transactions.id', '=', 'receipts.transaction_id')
            ->where('receipts.user_id', $user->id)
            ->where('receipts.status', '<>', 'failed')
            ->where('transactions.excluded_from_analytics', false);

        return $period->apply($query, 'transactions.date');
    }
}
