<?php

namespace App\Http\Controllers;

use App\Models\Budget;
use App\Services\FinanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class BudgetController extends Controller
{
    public function index(Request $request, FinanceService $finance): Response
    {
        $rows = $finance->budgetProgress($request->user());

        return Inertia::render('gros/Budgets', [
            'budgets' => $rows,
            'totals' => [
                'limit' => (float) $rows->sum('limit_amount'),
                'spent' => (float) $rows->sum('spent'),
                'overCount' => $rows->filter(fn ($b) => $b['spent'] > $b['limit_amount'])->count(),
            ],
        ]);
    }

    /** Transakcie, z ktorých sa skladá vyčerpaná suma rozpočtu. */
    public function transactions(Request $request, Budget $budget, FinanceService $finance): JsonResponse
    {
        abort_unless($budget->user_id === $request->user()->id, 403);

        return response()->json([
            'transactions' => $finance->budgetTransactions($request->user(), $budget),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        [$data, $ids] = $this->validated($request);
        $request->user()->budgets()->create($data)->categories()->sync($ids);

        return back()->with('success', 'Rozpočet pridaný.');
    }

    public function update(Request $request, Budget $budget): RedirectResponse
    {
        abort_unless($budget->user_id === $request->user()->id, 403);

        [$data, $ids] = $this->validated($request);
        $budget->update($data);
        $budget->categories()->sync($ids);

        return back()->with('success', 'Rozpočet upravený.');
    }

    public function destroy(Request $request, Budget $budget): RedirectResponse
    {
        abort_unless($budget->user_id === $request->user()->id, 403);

        $budget->delete();

        return back()->with('success', 'Rozpočet zmazaný.');
    }

    /**
     * Údaje rozpočtu a zoznam jeho kategórií. Prvá vybraná je hlavná (farba, ikona).
     * Staré volanie s jedným category_id ostáva funkčné.
     *
     * @return array{0: array<string, mixed>, 1: list<int>}
     */
    protected function validated(Request $request): array
    {
        if (! $request->has('category_ids') && $request->filled('category_id')) {
            $request->merge(['category_ids' => [$request->input('category_id')]]);
        }

        $data = $request->validate([
            'category_ids' => ['required', 'array', 'min:1', 'max:30'],
            'category_ids.*' => ['integer', 'distinct', Rule::exists('categories', 'id')->where('user_id', $request->user()->id)->where('type', 'expense')],
            'name' => ['nullable', 'string', 'max:60'],
            'limit_amount' => ['required', 'numeric', 'min:0'],
            'period' => ['required', Rule::in(['week', 'month', 'year'])],
        ]);

        $ids = array_values(array_map('intval', $data['category_ids']));

        return [[
            'category_id' => $ids[0],
            // pri jednej kategórii sa názov berie z nej
            'name' => count($ids) > 1 && filled($data['name'] ?? null) ? trim($data['name']) : null,
            'limit_amount' => $data['limit_amount'],
            'period' => $data['period'],
        ], $ids];
    }
}
