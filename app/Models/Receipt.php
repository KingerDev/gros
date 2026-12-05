<?php

namespace App\Models;

use App\Services\Receipts\ItemCategories;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

/**
 * Bloček alebo faktúra (PDF či fotka) priložená k výdavku a položky, ktoré sa z nej vyčítali.
 */
class Receipt extends Model
{
    public const STATUS_OK = 'ok';

    /** Súčet položiek nesedí so sumou dokladu — položky treba skontrolovať. */
    public const STATUS_MISMATCH = 'mismatch';

    public const STATUS_FAILED = 'failed';

    /** Len príloha bez čítania položiek — dobropis priložený k vráteniu peňazí. */
    public const STATUS_ATTACHED = 'attached';

    protected $fillable = [
        'user_id', 'transaction_id', 'uid', 'merchant', 'issued_at', 'total',
        'file_path', 'original_name', 'status', 'error',
    ];

    protected $casts = [
        'issued_at' => 'datetime',
        'total' => 'decimal:2',
    ];

    // cesta k súboru je interná — von ide len cez ReceiptController@file
    protected $hidden = ['file_path'];

    protected $appends = ['is_image'];

    protected static function booted(): void
    {
        // súbor nemá zmysel bez záznamu
        static::deleted(function (Receipt $receipt) {
            Storage::disk(config('receipts.disk'))->delete($receipt->file_path);
            app(ItemCategories::class)->prune($receipt->user_id);
        });
    }

    /** Fotky sa pri nahratí prevádzajú na JPEG, všetko ostatné je PDF. */
    public function isImage(): bool
    {
        return str_ends_with($this->file_path, '.jpg');
    }

    public function getIsImageAttribute(): bool
    {
        return $this->isImage();
    }

    public function mime(): string
    {
        return $this->isImage() ? 'image/jpeg' : 'application/pdf';
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(ReceiptItem::class)->orderBy('position')->orderBy('id');
    }
}
