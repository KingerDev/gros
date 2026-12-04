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

    protected $fillable = [
        'receipt_id', 'position', 'raw_name', 'name', 'category', 'kind',
        'quantity', 'unit', 'unit_price', 'discount', 'total',
    ];

    protected $casts = [
        'quantity' => 'decimal:3',
        'unit_price' => 'decimal:2',
        'discount' => 'decimal:2',
        'total' => 'decimal:2',
    ];

    public function receipt(): BelongsTo
    {
        return $this->belongsTo(Receipt::class);
    }
}
