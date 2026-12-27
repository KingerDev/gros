<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Receipt;
use App\Models\Transaction;
use App\Services\AnalyticsService;
use App\Services\CategorySuggester;
use App\Services\ExpenseClassifier;
use App\Services\Receipts\ItemCategories;
use App\Services\RefundService;
use App\Services\SplitService;
use App\Support\Period;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class TransactionController extends Controller
{
    public function __construct(protected SplitService $splits) {}

    public function index(Request $request, AnalyticsService $analytics, ExpenseClassifier $classifier, ItemCategories $itemCategories): Response
    {
        $user = $request->user();
        $period = Period::fromRequest($request);

        // Obdobie riešime na serveri (je zdieľané s prehľadom aj analýzami),
        // filter typu a CSV export si nad načítaným zoznamom robí frontend.
        $transactions = $period->apply(
            $user->transactions()
                ->with(['account:id,name,color', 'toAccount:id,name,color', 'refunds:id,refund_for_id,amount,date,note,account_id', 'receipt.items',
                    // dobropis priložený k vráteniu
                    'refunds.receipt',
                    // pri vrátení: ku ktorému nákupu patrí (môže byť mimo zobrazeného obdobia)
                    'refundFor:id,note,split_note,category_id,date,amount',
                ])
        )
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->get();

        return Inertia::render('gros/Transactions', [
            'period' => $period->toArray(),
            'dataRange' => $analytics->dataRange($user),
            // rozdelená platba je v zozname jeden riadok s časťami
            'transactions' => $this->splits->collapse($transactions),
            'accounts' => $user->accounts()->orderBy('name')->get(['id', 'name']),
            // presuny do portfólia sa v súčte výdavkov ukazujú zvlášť — nie sú minuté
            'savingsCategoryIds' => $classifier->savingsCategoryIds($user),
            'receiptlessCategoryIds' => $classifier->receiptlessCategoryIds($user),
            // kategórie položiek z bločkov (vlastný zoznam, nie kategórie transakcií)
            'itemCategories' => $itemCategories->labels($user->id),
            'itemCategoryGroups' => $itemCategories->groups($user->id),
        ]);
    }

    /** Kategória, ktorú si na rovnakú poznámku používal doteraz (JSON pre formulár). */
    public function suggestCategory(Request $request, CategorySuggester $suggester): JsonResponse
    {
        $data = $request->validate([
            'note' => ['required', 'string', 'max:191'],
            'type' => ['required', Rule::in(['income', 'expense'])],
        ]);

        return response()->json([
            'category_id' => $suggester->suggest($request->user(), $data['note'], $data['type']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $parts = $this->validatedParts($request);
        $data = $this->validated($request);
        $receipt = $this->draftReceipt($request, $data['type']);

        DB::transaction(function () use ($request, $data, $parts, $receipt) {
            $txn = $request->user()->transactions()->create($data);
            $this->applyBalance($txn);

            // doklad nahratý v okne novej transakcie čakal na jej uloženie
            $receipt?->update(['transaction_id' => $txn->id]);

            if ($parts) {
                $this->splits->save($txn, $this->shared($data), $parts);
            }
        });

        return back()->with('success', $data['type'] === 'transfer' ? 'Prevod pridaný.' : 'Transakcia pridaná.');
    }

    public function update(Request $request, Transaction $transaction, RefundService $refunds): RedirectResponse
    {
        abort_unless($transaction->user_id === $request->user()->id, 403);

        $transaction = $this->splits->head($transaction);
        $parts = $this->validatedParts($request, $transaction);
        $data = $this->validated($request, $transaction);

        if ($parts) {
            DB::transaction(function () use ($transaction, $data, $parts) {
                // z príjmu či prevodu najprv obyčajný výdavok — rozdelenie ráta zostatok už len z výdavku
                if ($transaction->type !== 'expense') {
                    $this->revertBalance($transaction);
                    $transaction->update($data);
                    $this->applyBalance($transaction);
                }

                $this->splits->save($transaction, $this->shared($data), $parts);
            });

            return back()->with('success', 'Transakcia upravená.');
        }

        DB::transaction(function () use ($transaction, $data, $refunds) {
            // časti sa zrušili — najprv z nich bude znova jedna transakcia
            if ($transaction->split_id !== null) {
                $transaction = $this->splits->merge($transaction);
            }

            $this->revertBalance($transaction);   // vráť späť starý efekt
            $transaction->update($data);
            $this->applyBalance($transaction);     // aplikuj nový efekt

            // Zmena sumy vrátenia mení aj to, koľko ostáva z pôvodného nákupu
            if ($transaction->refundFor) {
                $refunds->sync($transaction->refundFor);
            }
        });

        return back()->with('success', $transaction->isRefund() ? 'Vrátenie upravené.' : 'Transakcia upravená.');
    }

    /** Zapne/vypne vylúčenie z analýzy (rýchla akcia zo zoznamu). Zostatky účtov ostávajú nedotknuté. */
    public function exclusion(Request $request, Transaction $transaction): RedirectResponse
    {
        abort_unless($transaction->user_id === $request->user()->id, 403);

        $data = $request->validate([
            'excluded_from_analytics' => ['required', 'boolean'],
            'exclusion_reason' => ['required_if:excluded_from_analytics,true,1', 'nullable', 'string', 'max:191'],
        ]);

        $excluded = (bool) $data['excluded_from_analytics'];

        $this->splits->parts($transaction)->each->update([
            'excluded_from_analytics' => $excluded,
            'exclusion_reason' => $excluded ? $data['exclusion_reason'] : null,
        ]);

        return back()->with('success', $excluded ? 'Transakcia vylúčená z analýzy.' : 'Transakcia vrátená do analýzy.');
    }

    /**
     * Hromadne priradí výdavky k udalosti (event_id) alebo ich z nej vyberie
     * (event_id = null). Príjmy, prevody a vrátenia sa preskočia — udalosť
     * zoskupuje len výdavky.
     */
    public function bulkEvent(Request $request): RedirectResponse
    {
        $user = $request->user();

        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer'],
            'event_id' => ['nullable', Rule::exists('events', 'id')->where('user_id', $user->id)],
        ]);

        $rows = $user->transactions()
            ->whereIn('id', $this->splits->whole($user, $data['ids']))
            ->where('type', 'expense')
            ->whereNull('refund_for_id');
        $count = $rows->clone()->get(['id', 'split_id'])->unique(fn (Transaction $t) => $t->paymentId())->count();
        $rows->update(['event_id' => $data['event_id'] ?? null]);

        if (empty($data['event_id'])) {
            return back()->with('success', "Z udalosti vybraté: $count.");
        }

        $name = $user->events()->find($data['event_id'])->name;

        return back()->with('success', "Do udalosti „{$name}\" priradené: $count.");
    }

    /**
     * Nové vrátenie peňazí k výdavku: príjem na účet + zníženie výdavku v analýzach.
     */
    public function storeRefund(Request $request, Transaction $transaction, RefundService $refunds): RedirectResponse
    {
        abort_unless($transaction->user_id === $request->user()->id, 403);

        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],
            'account_id' => ['required', Rule::exists('accounts', 'id')->where('user_id', $request->user()->id)],
            'date' => ['required', 'date'],
            'note' => ['nullable', 'string', 'max:191'],
        ]);

        $refunds->create($transaction, $data);

        return back()->with('success', 'Vrátenie zaznamenané.');
    }

    /**
     * Spáruje/rozpáruje existujúci príjem s výdavkom.
     * refund_for_id = id výdavku, alebo null pre rozpárovanie.
     */
    public function refundLink(Request $request, Transaction $transaction, RefundService $refunds): RedirectResponse
    {
        abort_unless($transaction->user_id === $request->user()->id, 403);

        $data = $request->validate([
            'refund_for_id' => ['nullable', Rule::exists('transactions', 'id')->where('user_id', $request->user()->id)],
        ]);

        if (empty($data['refund_for_id'])) {
            $refunds->unlink($transaction);

            return back()->with('success', 'Vrátenie rozpárované.');
        }

        $original = $request->user()->transactions()->findOrFail($data['refund_for_id']);
        $refunds->link($transaction, $original);

        return back()->with('success', 'Príjem spárovaný ako vrátenie.');
    }

    public function destroy(Request $request, Transaction $transaction, RefundService $refunds): RedirectResponse
    {
        abort_unless($transaction->user_id === $request->user()->id, 403);

        DB::transaction(function () use ($transaction, $refunds) {
            $original = $transaction->refundFor;

            foreach ($this->splits->parts($transaction) as $part) {
                $this->revertBalance($part);
                $part->delete();
            }

            if ($original) {
                $refunds->sync($original);
            }
        });

        return back()->with('success', 'Transakcia zmazaná.');
    }

    /** Doklad nahratý vopred (ReceiptController@draft), ktorý sa má pripojiť k novej transakcii. */
    protected function draftReceipt(Request $request, string $type): ?Receipt
    {
        $id = $request->validate(['receipt_id' => ['nullable', 'integer']])['receipt_id'] ?? null;
        if (! $id) {
            return null;
        }

        $receipt = $request->user()->receipts()->whereNull('transaction_id')->find($id);

        if (! $receipt || $type !== 'expense') {
            throw ValidationException::withMessages([
                'receipt_id' => $receipt ? 'Doklad sa dá priložiť len k výdavku.' : 'Nahratý doklad sa nenašiel, nahraj ho znova.',
            ]);
        }

        return $receipt;
    }

    /**
     * Premietne transakciu do zostatkov účtov:
     *  príjem  → účet + suma
     *  výdavok → účet − suma
     *  prevod  → zdroj − suma, cieľ + suma
     */
    protected function applyBalance(Transaction $t): void
    {
        $amount = (float) $t->amount;
        if ($t->type === 'income') {
            Account::whereKey($t->account_id)->increment('balance', $amount);
        } elseif ($t->type === 'expense') {
            Account::whereKey($t->account_id)->decrement('balance', $amount);
        } elseif ($t->type === 'transfer' && $t->to_account_id) {
            Account::whereKey($t->account_id)->decrement('balance', $amount);
            Account::whereKey($t->to_account_id)->increment('balance', $amount);
        }
    }

    /** Vráti efekt transakcie späť (opak applyBalance). */
    protected function revertBalance(Transaction $t): void
    {
        $amount = (float) $t->amount;
        if ($t->type === 'income') {
            Account::whereKey($t->account_id)->decrement('balance', $amount);
        } elseif ($t->type === 'expense') {
            Account::whereKey($t->account_id)->increment('balance', $amount);
        } elseif ($t->type === 'transfer' && $t->to_account_id) {
            Account::whereKey($t->account_id)->increment('balance', $amount);
            Account::whereKey($t->to_account_id)->decrement('balance', $amount);
        }
    }

    /**
     * Časti rozdelenej platby, alebo null, keď platba rozdelená nie je.
     *
     * Bez poľa `parts` sa rozdelenie nemení: staršia mobilná appka o ňom nevie
     * a posiela len celú sumu s jednou kategóriou.
     *
     * @return list<array<string, mixed>>|null
     */
    protected function validatedParts(Request $request, ?Transaction $existing = null): ?array
    {
        if ($request->input('type') !== 'expense' || $existing?->isRefund()) {
            return null;
        }

        if (! $request->has('parts')) {
            return $existing?->split_id === null ? null : $this->unchangedParts($request, $existing);
        }

        if (count((array) $request->input('parts')) < 2) {
            return null;
        }

        if ($existing?->source !== null) {
            throw ValidationException::withMessages(['parts' => 'Platbu, ktorú zapísala appka sama, sa rozdeliť nedá.']);
        }

        $category = Rule::exists('categories', 'id')->where('user_id', $request->user()->id)->where('type', 'expense');
        $data = $request->validate([
            'parts' => ['array', 'max:20'],
            'parts.*.id' => ['nullable', 'integer'],
            'parts.*.category_id' => ['required', $category],
            'parts.*.amount' => ['required', 'numeric', 'min:0.01'],
            'parts.*.split_note' => ['nullable', 'string', 'max:191'],
            'parts.*.item_ids' => ['nullable', 'array'],
            'parts.*.item_ids.*' => ['integer'],
        ], [
            'parts.*.category_id.required' => 'Každá časť potrebuje kategóriu.',
            'parts.*.amount.*' => 'Každá časť potrebuje sumu väčšiu než nula.',
        ]);

        $parts = array_values($data['parts']);
        $sum = array_sum(array_map(fn (array $p) => round((float) $p['amount'], 2), $parts));
        if (abs($sum - round((float) $request->input('amount'), 2)) > 0.004) {
            throw ValidationException::withMessages(['parts' => 'Súčet častí je '.number_format($sum, 2, ',', ' ').' €, musí sedieť s celou sumou.']);
        }

        $request->merge(['category_id' => $parts[0]['category_id']]);

        return $parts;
    }

    /** @return list<array<string, mixed>> */
    protected function unchangedParts(Request $request, Transaction $existing): array
    {
        $parts = $this->splits->parts($existing);
        $main = $parts->sortByDesc('net_amount')->first();

        if (abs((float) $request->input('amount') - (float) $parts->sum('amount')) > 0.004 || (int) $request->input('category_id') !== $main->category_id) {
            throw ValidationException::withMessages(['amount' => 'Platba je rozdelená na časti, sumu a kategórie zmeň v ich rozpise na webe.']);
        }

        return $parts->map(fn (Transaction $t) => $t->only(['id', 'category_id', 'amount', 'split_note']))->values()->all();
    }

    /**
     * Polia, ktoré majú všetky časti rozdelenej platby rovnaké.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function shared(array $data): array
    {
        return Arr::only($data, ['account_id', 'date', 'note', 'event_id', 'excluded_from_analytics', 'exclusion_reason']);
    }

    /** @return array<string, mixed> */
    protected function validated(Request $request, ?Transaction $existing = null): array
    {
        $userId = $request->user()->id;

        // Spárované vrátenie ostáva príjmom bez kategórie — typ sa mu meniť nedá
        $isRefund = $existing?->isRefund() ?? false;
        $type = $isRefund ? 'income' : $request->input('type');

        $rules = [
            'amount' => ['required', 'numeric', 'min:0.01'],
            'account_id' => ['required', Rule::exists('accounts', 'id')->where('user_id', $userId)],
            'date' => ['required', 'date'],
            'note' => ['nullable', 'string', 'max:191'],
            'excluded_from_analytics' => ['boolean'],
            'exclusion_reason' => ['required_if:excluded_from_analytics,true,1', 'nullable', 'string', 'max:191'],
            'event_id' => ['nullable', Rule::exists('events', 'id')->where('user_id', $userId)],
        ];

        if (! $isRefund) {
            $rules['type'] = ['required', Rule::in(['income', 'expense', 'transfer'])];

            if ($type === 'transfer') {
                $rules['to_account_id'] = ['required', 'different:account_id', Rule::exists('accounts', 'id')->where('user_id', $userId)];
            } else {
                $rules['category_id'] = ['required', Rule::exists('categories', 'id')->where('user_id', $userId)];
            }
        }

        $data = $request->validate($rules);

        // Vylúčenie z analýzy: bez zaškrtnutia sa dôvod nedrží
        $data['excluded_from_analytics'] = (bool) ($data['excluded_from_analytics'] ?? false);
        $data['exclusion_reason'] = $data['excluded_from_analytics'] ? ($data['exclusion_reason'] ?? null) : null;

        // Udalosť zoskupuje len výdavky — vrátenie ide so svojím nákupom
        $data['event_id'] = $type === 'expense' && ! $isRefund ? ($data['event_id'] ?? null) : null;

        if ($isRefund) {
            // Nová suma vrátenia sa musí zmestiť do zvyšku pôvodného nákupu
            app(RefundService::class)->assertRefundFits($existing->refundFor, (float) $data['amount'], $existing->id);

            return $data + ['type' => 'income', 'category_id' => null, 'to_account_id' => null];
        }

        if ($type === 'transfer') {
            $data['category_id'] = null;
        } else {
            $data['to_account_id'] = null;

            // Typ kategórie musí sedieť s typom transakcie
            $category = $request->user()->categories()->find($data['category_id']);
            if ($category && $category->type !== $type) {
                abort(422, 'Kategória nezodpovedá typu transakcie.');
            }
        }

        // Výdavok, z ktorého sa už niečo vrátilo, sa nesmie zmenšiť pod vrátenú sumu
        $refunded = $existing ? (float) $this->splits->parts($existing)->sum('refunded_amount') : 0.0;
        if ($refunded > 0 && (round((float) $data['amount'], 2) < $refunded || $type !== 'expense')) {
            throw ValidationException::withMessages([
                'amount' => 'Z tohto výdavku je vrátených '.number_format($refunded, 2, ',', ' ').' € — najprv rozpáruj vrátenia.',
            ]);
        }

        return $data;
    }
}
