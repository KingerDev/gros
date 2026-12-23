<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ročné zhrnutie jedného roka. Uzavreté (finalized_at) sa už neprepočítava.
 */
class WrappedYear extends Model
{
    protected $fillable = ['user_id', 'year', 'data', 'comment', 'analysis', 'analysis_status', 'analysis_error', 'analysis_started_at', 'finalized_at', 'seen_at'];

    protected $casts = [
        'year' => 'integer',
        'data' => 'array',
        'analysis' => 'array',
        'analysis_started_at' => 'datetime',
        'finalized_at' => 'datetime',
        'seen_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Analýza beží, ak nie je staršia ako 15 minút (inak proces spadol). */
    public function analysisRunning(): bool
    {
        return $this->analysis_status === 'pending'
            && $this->analysis_started_at?->gt(now()->subMinutes(15));
    }

    public function isFinal(): bool
    {
        return $this->finalized_at !== null;
    }
}
