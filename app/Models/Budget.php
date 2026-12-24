<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Budget extends Model
{
    protected $fillable = ['user_id', 'category_id', 'name', 'limit_amount', 'period'];

    protected $casts = [
        'limit_amount' => 'decimal:2',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Hlavná kategória — farba a ikona rozpočtu. */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /** Všetky kategórie, ktoré rozpočet pokrýva. */
    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(Category::class, 'budget_category');
    }

    /** @return list<int> */
    public function categoryIds(): array
    {
        $ids = $this->relationLoaded('categories')
            ? $this->categories->pluck('id')->all()
            : $this->categories()->pluck('categories.id')->all();

        return $ids ?: array_values(array_filter([$this->category_id]));
    }
}
