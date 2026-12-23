<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ročné zhrnutie jedného roka. Uzavreté (finalized_at) sa už neprepočítava.
 */
class WrappedYear extends Model
{
    protected $fillable = ['user_id', 'year', 'data', 'comment', 'finalized_at', 'seen_at'];

    protected $casts = [
        'year' => 'integer',
        'data' => 'array',
        'finalized_at' => 'datetime',
        'seen_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isFinal(): bool
    {
        return $this->finalized_at !== null;
    }
}
