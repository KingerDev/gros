<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ročný cieľ (predsavzatie) z Wrapped — napr. „miera úspor aspoň 30 %".
 * Plnenie sa počíta z čísel roka, nič sa tu ručne nezapisuje.
 */
class WrappedResolution extends Model
{
    protected $fillable = ['user_id', 'year', 'type', 'target', 'category_id', 'reason'];

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'target' => 'float',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }
}
