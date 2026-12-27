<?php

namespace App\Services\Receipts;

use App\Models\Category;
use App\Models\Receipt;
use App\Models\ReceiptItem;
use App\Models\User;
use App\Support\DefaultCategories;
use Illuminate\Support\Collection;

/**
 * Do ktorej kategórie výdavkov patria jednotlivé položky dokladu — návrh,
 * podľa ktorého sa rozdelí zmiešaný nákup.
 *
 * Poradie: kam položka už patrí → kam tú istú vec dal naposledy → kam dával
 * veci toho istého druhu → kam druh patrí v základnom členení kategórií.
 */
class SplitSuggester
{
    /** Koľko naposledy zaradených vecí toho istého druhu rozhoduje. */
    protected const RECENT = 5;

    /**
     * `spread` = doprava, zľavy a zálohy: samy kategóriu nemajú, pripočítajú sa
     * k najväčšej časti.
     *
     * @return list<array{id: int, name: string, quantity: float, total: float, category_id: int|null, spread: bool}>
     */
    public function items(Receipt $receipt): array
    {
        $categories = $receipt->user->categories()->where('type', 'expense')->orderBy('position')->get(['id', 'name']);
        $valid = $categories->pluck('id')->flip();
        $gift = $this->fromConfig('darceky', $categories);
        $past = $this->past($receipt->user, $receipt->id);

        $rows = $receipt->items()->with('transaction:id,category_id')->get()->map(function (ReceiptItem $i) use ($categories, $valid, $gift, $past) {
            $isGift = in_array($i->category, config('receipts.gift_items'), true);
            // darček je dôvod nákupu, nie druh tovaru: slúchadlá pre niekoho neznamenajú, že slúchadlá sú darček
            $known = $isGift ? $past : $past->where('category_id', '!=', $gift);

            $id = $i->transaction?->category_id
                ?? $known->firstWhere('raw_name', $i->raw_name)?->category_id
                ?? $known->where('item_category', $i->category)
                    ->where('item_category', '!=', ItemCategories::FALLBACK)
                    ->take(self::RECENT)->countBy('category_id')->sortDesc()->keys()->first()
                ?? $this->fromConfig($i->category, $categories);

            return [
                'id' => $i->id,
                'name' => $i->name,
                'quantity' => (float) $i->quantity,
                'total' => (float) $i->total,
                'category_id' => $id !== null && $valid->has((int) $id) ? (int) $id : null,
                'spread' => $i->kind !== ReceiptItem::KIND_ITEM || in_array($i->category, config('receipts.spread_items'), true),
            ];
        });

        // doklad len za dopravu či poštu: tam je to samotný nákup
        if ($rows->every(fn (array $r) => $r['spread'])) {
            $rows = $rows->map(fn (array $r) => ['spread' => false] + $r);
        }

        return $rows->values()->all();
    }

    /**
     * Položky, ktoré už do niektorej časti rozdelenej platby zaradil, od najnovšej.
     *
     * @return Collection<int, object>
     */
    protected function past(User $user, int $exceptReceipt): Collection
    {
        return ReceiptItem::query()
            ->join('receipts', 'receipts.id', '=', 'receipt_items.receipt_id')
            ->join('transactions', 'transactions.id', '=', 'receipt_items.transaction_id')
            ->where('receipts.user_id', $user->id)
            ->where('receipts.id', '!=', $exceptReceipt)
            ->whereNotNull('transactions.category_id')
            ->orderByDesc('transactions.date')
            ->orderByDesc('receipt_items.id')
            ->limit(500)
            ->toBase()
            ->get(['receipt_items.raw_name', 'receipt_items.category as item_category', 'transactions.category_id']);
    }

    /** @param  Collection<int, Category>  $categories */
    protected function fromConfig(string $itemCategory, Collection $categories): ?int
    {
        $map = config('receipts.transaction_categories');
        $names = $map[$itemCategory] ?? $map[$this->groupOf($itemCategory)] ?? [];

        foreach ((array) $names as $name) {
            // vlastné kategórie môžu byť pomenované po anglicky (jazyk pri registrácii)
            $hit = $categories->first(fn ($c) => mb_strtolower(DefaultCategories::displayName($c->name, 'sk')) === mb_strtolower($name));
            if ($hit) {
                return (int) $hit->id;
            }
        }

        return null;
    }

    protected function groupOf(string $itemCategory): string
    {
        foreach (config('receipts.groups') as $label => $options) {
            if (isset($options[$itemCategory])) {
                return $label;
            }
        }

        return '';
    }
}
