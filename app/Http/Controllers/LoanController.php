<?php

namespace App\Http\Controllers;

use App\Models\Loan;
use App\Services\LoanPlanService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class LoanController extends Controller
{
    public function index(Request $request, LoanPlanService $plans): Response
    {
        $user = $request->user();
        $loans = $user->loans()->orderByDesc('balance')->get();

        $extra = (float) $request->integer('extra', 100);
        $extra = max(10, min(10_000, $extra));

        return Inertia::render('gros/Loans', [
            'loans' => $loans,
            'accounts' => $user->accounts()->orderBy('name')->get(['id', 'name']),
            'totals' => [
                'owed' => (float) $loans->where('kind', 'owe')->sum('balance'),
                'lent' => (float) $loans->where('kind', 'lent')->sum('balance'),
                'monthlyPayment' => (float) $loans->where('kind', 'owe')->where('balance', '>', 0)->sum('payment'),
            ],
            // splátkový plán + porovnanie „doplatiť skôr vs. investovať"
            'plan' => $plans->forUser($user, $extra),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);

        $count = $request->user()->loans()->count();
        $palette = config('gros.palette');
        $data['color'] = $data['kind'] === 'lent' ? '#2ba35a' : $palette[$count % count($palette)];

        $data['asset_valued_at'] = isset($data['asset_value']) ? now()->toDateString() : null;

        $request->user()->loans()->create($data);

        return back()->with('success', 'Úver pridaný.');
    }

    public function update(Request $request, Loan $loan): RedirectResponse
    {
        abort_unless($loan->user_id === $request->user()->id, 403);

        $data = $this->validated($request);
        // formulár posiela dnešnú hodnotu (pôvodnú po odpise, alebo prepísanú),
        // takže každé uloženie je ocenenie k dnešku
        $data['asset_value'] ??= null;
        $data['asset_valued_at'] = $data['asset_value'] === null ? null : now()->toDateString();

        $loan->update($data);

        return back()->with('success', 'Úver upravený.');
    }

    public function destroy(Request $request, Loan $loan): RedirectResponse
    {
        abort_unless($loan->user_id === $request->user()->id, 403);

        $loan->delete();

        return back()->with('success', 'Úver zmazaný.');
    }

    /** @return array<string, mixed> */
    protected function validated(Request $request): array
    {
        $userId = $request->user()->id;

        $data = $request->validate([
            'kind' => ['required', Rule::in(['owe', 'lent'])],
            'name' => ['required', 'string', 'max:120'],
            'balance' => ['required', 'numeric', 'min:0'],
            'principal' => ['required', 'numeric', 'min:0'],
            'payment' => ['required', 'numeric', 'min:0'],
            'rate' => ['required', 'numeric', 'min:0'],
            'next_payment' => ['required', 'date'],
            'from_wage' => ['sometimes', 'boolean'],
            'started_at' => ['nullable', 'date', 'before_or_equal:today'],
            'asset_value' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'asset_depreciation' => ['nullable', 'numeric', 'min:0', 'max:99'],
            'account_id' => ['nullable', Rule::exists('accounts', 'id')->where('user_id', $userId)],
            'category_id' => ['nullable', Rule::exists('categories', 'id')->where('user_id', $userId)],
        ]);

        // z výplaty sa strháva len to, čo dlžím ja
        if ($data['kind'] === 'lent') {
            $data['from_wage'] = false;
        }

        return $data;
    }
}
