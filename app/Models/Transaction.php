<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class Transaction extends Model
{
    /**
     * Čistá suma v SQL: výdavok znížený o to, čo sa z neho vrátilo.
     * Pri príjmoch a prevodoch je refunded_amount vždy 0, takže výraz
     * je bezpečné použiť aj tam.
     */
    public const NET_AMOUNT = '(transactions.amount - transactions.refunded_amount)';

    /**
     * Platba v SQL: časti rozdelenej platby majú spoločné split_id, ostatné
     * transakcie sú platbou samy. Patrí všade, kde sa počítajú alebo
     * porovnávajú nákupy, nie sumy po kategóriách.
     */
    public const PAYMENT = 'COALESCE(transactions.split_id, transactions.id)';

    protected $fillable = [
        'user_id', 'account_id', 'to_account_id', 'category_id', 'event_id', 'type', 'amount', 'date', 'note',
        'excluded_from_analytics', 'exclusion_reason', 'source', 'source_id', 'refund_for_id', 'split_id', 'split_note',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'refunded_amount' => 'decimal:2',
        'date' => 'date',
        'excluded_from_analytics' => 'boolean',
    ];

    protected $appends = ['net_amount'];

    protected static function booted(): void
    {
        // cez model, nie DB kaskádu — nech sa zmaže aj PDF bločku
        static::deleting(function (Transaction $transaction) {
            $transaction->receipt?->delete();
        });
    }

    /**
     * Len transakcie, ktoré vstupujú do analýz a rozpočtov.
     * Vylúčené (napr. preplatené firmou, omylom zdvojené) sa stále premietajú
     * do zostatkov účtov — len nekazia štatistiky. Vrátenia peňazí sa nerátajú
     * ako príjem: ich suma je už odpočítaná z pôvodného výdavku.
     */
    public function scopeAnalyzed(Builder $query): Builder
    {
        return $query->where('excluded_from_analytics', false)->whereNull('refund_for_id');
    }

    /**
     * Len bežné míňanie — bez výdavkov z udalostí (dovolenka, svadba…).
     * Patrí všade, kde sa z minulosti odhaduje, koľko človek zvyčajne míňa:
     * rozpočty kategórií, priemery, anomálie. Súčty „koľko som minul" ho
     * nepoužívajú — tam udalosti patria.
     */
    public function scopeRoutine(Builder $query): Builder
    {
        return $query->whereNull('transactions.event_id');
    }

    /** Všetko, čo potrebuje riadok zoznamu aj okná, ktoré sa z neho otvárajú (doklad, vrátenia). */
    public function scopeForList(Builder $query): Builder
    {
        return $query->with([
            'account:id,name,color', 'toAccount:id,name,color', 'receipt.items',
            'refunds:id,refund_for_id,amount,date,note,account_id',
            // dobropis priložený k vráteniu
            'refunds.receipt',
            // pri vrátení: ku ktorému nákupu patrí (nemusí byť v zozname)
            'refundFor:id,note,split_note,category_id,date,amount',
        ]);
    }

    /**
     * SQL súčet čistých súm, napr.:
     *   ->selectRaw('category_id, '.Transaction::netSum('amount'))
     */
    public static function netSum(string $alias = 'amount'): string
    {
        return 'SUM'.self::NET_AMOUNT.' as '.$alias;
    }

    /** SQL počet platieb — rozdelená platba je jeden nákup, nie toľko, koľko má častí. */
    public static function paymentCount(string $alias = 'cnt'): string
    {
        return 'COUNT(DISTINCT '.self::PAYMENT.') as '.$alias;
    }

    /** Čistá suma ako výraz — na orderBy/where. */
    public static function netExpression(): Expression
    {
        return DB::raw(self::NET_AMOUNT);
    }

    /**
     * Mesiac ako 'YYYY-MM' pre GROUP BY. Produkcia beží na MySQL, testy na
     * SQLite — každá má na to vlastnú funkciu.
     */
    public static function yearMonth(string $column = 'date'): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? "strftime('%Y-%m', {$column})"
            : "DATE_FORMAT({$column}, '%Y-%m')";
    }

    /** Suma po odrátaní vrátení — to, čo ma nákup reálne stál. */
    public function getNetAmountAttribute(): float
    {
        return round((float) $this->amount - (float) ($this->attributes['refunded_amount'] ?? 0), 2);
    }

    /** Id platby: spoločné pre všetky časti rozdelenej platby. */
    public function paymentId(): int
    {
        return (int) ($this->split_id ?? $this->id);
    }

    /** Poznámka aj s tým, čo bolo v tejto časti platby: „Alza · slúchadlá“. */
    public function label(): ?string
    {
        return implode(' · ', array_filter([trim((string) $this->note), trim((string) $this->split_note)], fn ($s) => $s !== '')) ?: null;
    }

    /**
     * Časti rozdelených platieb spojené späť do jedného riadku so spoločnou
     * sumou a kategóriou najväčšej časti. Pre otázky o celom nákupe: najväčší
     * výdavok, pravidelná platba. Kolekcia musí mať načítané split_id.
     *
     * @param  Collection<int, Transaction>  $rows
     * @return Collection<int, Transaction>
     */
    public static function payments(Collection $rows): Collection
    {
        return $rows->toBase()
            ->groupBy(fn (Transaction $t) => $t->paymentId())
            ->map(function (Collection $parts, int $id) {
                if ($parts->count() === 1) {
                    return $parts->first();
                }

                $row = clone $parts->sortByDesc('net_amount')->first();
                $row->id = $id;
                $row->amount = round((float) $parts->sum('amount'), 2);
                $row->setAttribute('refunded_amount', round((float) $parts->sum('refunded_amount'), 2));

                return $row;
            })
            ->values();
    }

    public function isRefund(): bool
    {
        return $this->refund_for_id !== null;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function toAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'to_account_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /** Pôvodný výdavok, ku ktorému je toto vrátenie spárované. */
    public function refundFor(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'refund_for_id');
    }

    /** Vrátenia spárované s týmto výdavkom. */
    public function refunds(): HasMany
    {
        return $this->hasMany(Transaction::class, 'refund_for_id')->orderBy('date')->orderBy('id');
    }

    /** Bloček priložený k výdavku (položky nákupu). */
    public function receipt(): HasOne
    {
        return $this->hasOne(Receipt::class);
    }
}
