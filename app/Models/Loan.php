<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Loan extends Model
{
    protected $fillable = ['user_id', 'account_id', 'category_id', 'kind', 'name', 'balance', 'principal', 'payment', 'rate', 'next_payment', 'started_at', 'color'];

    protected $casts = [
        'balance' => 'decimal:2',
        'principal' => 'decimal:2',
        'payment' => 'decimal:2',
        'rate' => 'decimal:2',
        'next_payment' => 'date',
        'started_at' => 'date',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }
}
