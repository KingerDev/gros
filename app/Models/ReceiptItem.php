<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReceiptItem extends Model
{
    public const KIND_ITEM = 'item';

    /** Záloha za obal — peniaze, ktoré sa vrátia; do rebríčka položiek nepatrí. */
    public const KIND_DEPOSIT = 'deposit';

    /** Zľava na celý nákup, ktorá sa nedala priradiť konkrétnej položke. */
    public const KIND_DISCOUNT = 'discount';

    public const KINDS = [self::KIND_ITEM, self::KIND_DEPOSIT, self::KIND_DISCOUNT];

    /**
     * SQL: čo položka stála po odrátaní vrátených kusov. Vrátenie sa značí
     * ručne (returned_quantity) — vrátenia transakcií o položkách nevedia.
     */
    public const KEPT_TOTAL = '(CASE WHEN receipt_items.quantity > 0 THEN receipt_items.total * (receipt_items.quantity - receipt_items.returned_quantity) / receipt_items.quantity ELSE receipt_items.total END)';

    /** SQL: koľko kusov ostalo po vrátení. */
    public const KEPT_QUANTITY = '(receipt_items.quantity - receipt_items.returned_quantity)';

    protected $fillable = [
        'receipt_id', 'transaction_id', 'position', 'raw_name', 'name', 'category', 'kind', 'edited',
        'quantity', 'returned_quantity', 'unit', 'unit_price', 'discount', 'total',
    ];

    protected $casts = [
        'edited' => 'boolean',
        'quantity' => 'decimal:3',
        'returned_quantity' => 'decimal:3',
        'unit_price' => 'decimal:2',
        'discount' => 'decimal:2',
        'total' => 'decimal:2',
    ];

    public function receipt(): BelongsTo
    {
        return $this->belongsTo(Receipt::class);
    }

    /** Časť rozdelenej platby, do ktorej položka patrí. */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }
}
