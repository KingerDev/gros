<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Loan extends Model
{
    protected $fillable = ['user_id', 'account_id', 'category_id', 'kind', 'name', 'balance', 'principal', 'payment', 'rate', 'next_payment', 'from_wage', 'started_at', 'asset_value', 'asset_valued_at', 'asset_depreciation', 'color'];

    protected $appends = ['asset_value_now'];

    protected $casts = [
        'balance' => 'decimal:2',
        'principal' => 'decimal:2',
        'payment' => 'decimal:2',
        'rate' => 'decimal:2',
        'next_payment' => 'date',
        'from_wage' => 'boolean',
        'started_at' => 'date',
        'asset_value' => 'decimal:2',
        'asset_valued_at' => 'date',
        'asset_depreciation' => 'decimal:2',
    ];

    /**
     * Hodnota financovaného majetku k danému dňu. Zadaná hodnota platí k dňu
     * ocenenia a odvtedy každý rok stráca zvolené percento (spätne o to isté
     * rastie). Pred začiatkom úveru majetok neexistoval.
     */
    public function assetValueAt(CarbonInterface $date): float
    {
        if ($this->kind !== 'owe' || $this->asset_value === null || (float) $this->asset_value <= 0) {
            return 0.0;
        }
        if ($this->started_at && $this->started_at->startOfDay()->gt($date)) {
            return 0.0;
        }

        $valuedAt = $this->asset_valued_at ?? $this->started_at ?? $this->created_at ?? CarbonImmutable::today();
        $years = CarbonImmutable::parse($valuedAt)->startOfDay()->diffInDays(CarbonImmutable::parse($date)->startOfDay(), false) / 365.25;
        $keep = 1 - min(99.0, max(0.0, (float) $this->asset_depreciation)) / 100;

        return round((float) $this->asset_value * $keep ** $years, 2);
    }

    public function getAssetValueNowAttribute(): ?float
    {
        return $this->asset_value === null ? null : $this->assetValueAt(CarbonImmutable::today());
    }

    /** Dnešná hodnota všetkého majetku financovaného úvermi používateľa. */
    public static function assetsOf(User $user): float
    {
        return (float) $user->loans()->where('kind', 'owe')->whereNotNull('asset_value')->get()
            ->sum(fn (self $l) => $l->assetValueAt(CarbonImmutable::today()));
    }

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
