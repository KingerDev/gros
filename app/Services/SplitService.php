<?php

namespace App\Services;

use App\Models\Account;
use App\Models\ReceiptItem;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Rozdelená platba: jedna objednávka (Alza), v ktorej je elektronika, drogéria
 * aj darček.
 *
 * Každá časť je obyčajný výdavok s vlastnou kategóriou a sumou, takže rozpočty
 * aj analýzy po kategóriách ju rátajú bez výnimiek. Časti spája split_id — id
 * prvej z nich, ktorá drží aj doklad. Účet, dátum, poznámku, udalosť
 * a vylúčenie majú časti spoločné; menia sa len naraz.
 */
class SplitService
{
    public function __construct(protected RefundService $refunds) {}

    /**
     * Všetky časti platby, prvá je tá, ktorá drží doklad. Pri nerozdelenej
     * transakcii len ona sama.
     *
     * @return Collection<int, Transaction>
     */
    public function parts(Transaction $transaction): Collection
    {
        if ($transaction->split_id === null) {
            return collect([$transaction]);
        }

        return Transaction::where('user_id', $transaction->user_id)
            ->where('split_id', $transaction->split_id)
            ->orderByRaw('id = split_id desc')
            ->orderBy('id')
            ->get()
            ->toBase();
    }

    public function head(Transaction $transaction): Transaction
    {
        return $transaction->split_id === null || $transaction->split_id === $transaction->id
            ? $transaction
            : ($this->parts($transaction)->first() ?? $transaction);
    }

    /**
     * Doplní k id transakcií ostatné časti tých istých platieb — hromadné akcie
     * sa týkajú celej objednávky.
     *
     * @param  array<int, int>  $ids
     * @return list<int>
     */
    public function whole(User $user, array $ids): array
    {
        $splits = $user->transactions()->whereIn('id', $ids)->whereNotNull('split_id')->pluck('split_id')->unique();
        $rest = $splits->isEmpty() ? collect() : $user->transactions()->whereIn('split_id', $splits)->pluck('id');

        return collect($ids)->merge($rest)->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /**
     * Zapíše rozdelenie platby: časti s id upraví, nové pridá, chýbajúce zmaže.
     * Zostatok účtu zmení len o rozdiel oproti tomu, čo bolo zapísané doteraz.
     *
     * @param  array<string, mixed>  $shared  spoločné polia (účet, dátum, poznámka, udalosť, vylúčenie)
     * @param  list<array{id?: int|null, category_id: int, amount: float|string, split_note?: string|null, item_ids?: list<int>|null}>  $parts
     */
    public function save(Transaction $transaction, array $shared, array $parts): void
    {
        DB::transaction(function () use ($transaction, $shared, $parts) {
            $existing = $this->parts($transaction)->keyBy('id');
            /** @var Transaction $head */
            $head = $existing->first();

            // čo v úprave neprišlo, majú nové časti rovnaké ako doterajšia platba
            $shared += $head->only(['account_id', 'date', 'note', 'event_id', 'excluded_from_analytics', 'exclusion_reason']);

            $parts = $this->keepHead($head, $existing, array_values($parts));
            $this->assertFits($existing, $parts);

            Account::whereKey($head->account_id)->increment('balance', (float) $existing->sum('amount'));

            $names = $this->itemNames($head, $parts);
            $saved = [];
            foreach ($parts as $i => $part) {
                $data = [
                    ...$shared,
                    'type' => 'expense',
                    'to_account_id' => null,
                    'category_id' => $part['category_id'],
                    'amount' => round((float) $part['amount'], 2),
                    'split_id' => $head->id,
                    'split_note' => filled($part['split_note'] ?? null) ? trim($part['split_note']) : ($names[$i] ?? null),
                ];
                $row = $existing->get($part['id'] ?? 0);
                $row ? $row->update($data) : $row = $head->user->transactions()->create($data);
                $saved[$i] = $row->id;
            }

            $existing->except($saved)->each->delete();
            $this->assignItems($head, $parts, $saved);

            Account::whereKey($shared['account_id'])
                ->decrement('balance', round(array_sum(array_map(fn ($p) => round((float) $p['amount'], 2), $parts)), 2));
        });
    }

    /** Zruší rozdelenie: z častí je znova jedna transakcia s celou sumou. Zostatok sa nemení. */
    public function merge(Transaction $transaction): Transaction
    {
        return DB::transaction(function () use ($transaction) {
            $parts = $this->parts($transaction);
            /** @var Transaction $head */
            $head = $parts->first();
            $rest = $parts->slice(1);

            Transaction::whereIn('refund_for_id', $rest->pluck('id'))->update(['refund_for_id' => $head->id]);
            ReceiptItem::whereIn('transaction_id', $parts->pluck('id'))->update(['transaction_id' => null]);
            $rest->each->delete();

            $head->update([
                'amount' => round((float) $parts->sum('amount'), 2),
                'split_id' => null,
                'split_note' => null,
            ]);
            $this->refunds->sync($head);

            return $head;
        });
    }

    /**
     * Zoznam transakcií, v ktorom je rozdelená platba jedným riadkom: celá suma,
     * kategória najväčšej časti a rozpis v `parts`. Riadky sú len na zobrazenie.
     *
     * @param  Collection<int, Transaction>  $rows
     * @return Collection<int, Transaction>
     */
    public function collapse(Collection $rows): Collection
    {
        $payments = $rows->toBase()->groupBy(fn (Transaction $t) => $t->paymentId());
        // riadok ostáva tam, kde je v zozname prvá časť
        $shown = $payments->map(fn (Collection $g, int $id) => ($g->firstWhere('id', $id) ?? $g->first())->id);

        return $rows->toBase()
            ->filter(fn (Transaction $t) => $shown[$t->paymentId()] === $t->id)
            ->map(fn (Transaction $t) => $t->split_id === null ? $t : $this->row($t, $payments[$t->paymentId()]))
            ->values();
    }

    /** @param  Collection<int, Transaction>  $parts */
    protected function row(Transaction $head, Collection $parts): Transaction
    {
        $parts = $parts->sortBy(fn (Transaction $t) => [$t->id !== $head->id, $t->id])->values();

        $row = clone $head;
        $row->amount = round((float) $parts->sum('amount'), 2);
        $row->setAttribute('refunded_amount', round((float) $parts->sum('refunded_amount'), 2));
        $row->setAttribute('category_id', $parts->sortByDesc('net_amount')->first()->category_id);
        $row->setAttribute('parts', $parts->map(fn (Transaction $t) => [
            'id' => $t->id,
            'category_id' => $t->category_id,
            'amount' => (float) $t->amount,
            'refunded_amount' => (float) $t->refunded_amount,
            'net_amount' => $t->net_amount,
            'split_note' => $t->split_note,
            'refunds' => $t->relationLoaded('refunds') ? $t->refunds : [],
        ])->all());

        if ($head->relationLoaded('refunds')) {
            $row->setRelation('refunds', $parts->flatMap(fn (Transaction $t) => $t->refunds)->sortBy('date')->values());
        }

        return $row;
    }

    /**
     * Prvá časť drží doklad a jej id je split_id, preto jej riadok musí zostať.
     * Keď ju používateľ zo zoznamu odobral, prevezme jej miesto iná časť.
     *
     * @param  Collection<int, Transaction>  $existing
     * @param  list<array<string, mixed>>  $parts
     * @return list<array<string, mixed>>
     */
    protected function keepHead(Transaction $head, Collection $existing, array $parts): array
    {
        $parts = array_map(fn (array $p) => ['id' => $existing->has($p['id'] ?? 0) ? (int) $p['id'] : null] + $p, $parts);
        if (in_array($head->id, array_column($parts, 'id'), true)) {
            return $parts;
        }

        $new = array_search(null, array_column($parts, 'id'), true);
        if ($new !== false) {
            $parts[$new]['id'] = $head->id;

            return $parts;
        }

        // ostali len zapísané časti: prvá z nich sa presunie na miesto odobranej aj so svojimi vráteniami
        if ((float) $head->refunded_amount > 0) {
            $this->failRefunded($head);
        }
        $moved = $existing->get($parts[0]['id']);
        Transaction::where('refund_for_id', $moved->id)->update(['refund_for_id' => $head->id]);
        ReceiptItem::where('transaction_id', $moved->id)->update(['transaction_id' => $head->id]);
        $this->refunds->sync($head);
        $this->refunds->sync($moved);
        $parts[0]['id'] = $head->id;

        return $parts;
    }

    /**
     * Časť, z ktorej sa už niečo vrátilo, sa nesmie zmazať ani zmenšiť pod vrátenú sumu.
     *
     * @param  Collection<int, Transaction>  $existing
     * @param  list<array<string, mixed>>  $parts
     */
    protected function assertFits(Collection $existing, array $parts): void
    {
        $amounts = array_column($parts, 'amount', 'id');

        foreach ($existing as $id => $row) {
            if ((float) $row->refunded_amount > round((float) ($amounts[$id] ?? 0), 2)) {
                $this->failRefunded($row);
            }
        }
    }

    protected function failRefunded(Transaction $part): never
    {
        throw ValidationException::withMessages([
            'parts' => 'Z časti '.number_format((float) $part->amount, 2, ',', ' ').' € je vrátených '
                .number_format((float) $part->refunded_amount, 2, ',', ' ').' €. Jej suma nemôže byť menšia, prípadne najprv rozpáruj vrátenie.',
        ]);
    }

    /**
     * Popis častí podľa položiek dokladu, aby ho netreba bolo písať.
     *
     * @param  list<array<string, mixed>>  $parts
     * @return array<int, string>
     */
    protected function itemNames(Transaction $head, array $parts): array
    {
        $ids = collect($parts)->pluck('item_ids')->flatten()->filter();
        if ($ids->isEmpty() || ! $head->receipt) {
            return [];
        }
        $names = $head->receipt->items()->whereIn('id', $ids)->pluck('name', 'id');

        return collect($parts)
            ->map(fn (array $p) => Str::limit(collect($p['item_ids'] ?? [])->map(fn ($id) => $names->get($id))->filter()->unique()->implode(', '), 180, '…'))
            ->filter()
            ->all();
    }

    /**
     * Zapamätá si, do ktorej časti položky dokladu patria — podľa toho sa
     * nabudúce navrhne rozdelenie. Ručne zadané sumy (bez item_ids) nič nemenia.
     *
     * @param  list<array<string, mixed>>  $parts
     * @param  array<int, int>  $saved  poradie časti → id transakcie
     */
    protected function assignItems(Transaction $head, array $parts, array $saved): void
    {
        if (! $head->receipt || collect($parts)->every(fn ($p) => empty($p['item_ids']))) {
            return;
        }

        $head->receipt->items()->update(['transaction_id' => null]);
        foreach ($parts as $i => $part) {
            $head->receipt->items()->whereIn('id', $part['item_ids'] ?? [])->update(['transaction_id' => $saved[$i]]);
        }
    }
}
