<?php

namespace App\Http\Controllers;

use App\Models\Goal;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class GoalController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $request->user()->goals()->create($this->validated($request));

        return back()->with('success', 'Cieľ pridaný.');
    }

    public function update(Request $request, Goal $goal): RedirectResponse
    {
        abort_unless($goal->user_id === $request->user()->id, 403);

        $goal->update($this->validated($request));

        return back()->with('success', 'Cieľ upravený.');
    }

    public function destroy(Request $request, Goal $goal): RedirectResponse
    {
        abort_unless($goal->user_id === $request->user()->id, 403);

        $goal->delete();

        return back()->with('success', 'Cieľ zmazaný.');
    }

    /** Rozdelí peniaze, ktoré práve prišli, medzi ciele. */
    public function deposit(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.id' => ['required', 'integer', 'distinct', Rule::exists('goals', 'id')->where('user_id', $request->user()->id)],
            'items.*.amount' => ['required', 'numeric', 'min:0', 'max:999999999'],
        ]);

        DB::transaction(function () use ($request, $data) {
            $month = CarbonImmutable::today()->format('Y-m');
            foreach ($data['items'] as $item) {
                $amount = round((float) $item['amount'], 2);
                $goal = $request->user()->goals()->lockForUpdate()->findOrFail($item['id']);
                $goal->update([
                    'saved_amount' => round((float) $goal->saved_amount + $amount, 2),
                    'deposits' => [...($goal->deposits ?? []), $month => round(($goal->deposits[$month] ?? 0) + $amount, 2)],
                ]);
            }
        });

        return back()->with('success', 'Odložené na ciele.');
    }

    /** @return array<string, mixed> */
    protected function validated(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'target_amount' => ['required', 'numeric', 'min:0.01', 'max:999999999'],
            'saved_amount' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'color' => ['required', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'deadline' => ['nullable', 'date'],
        ]);
    }
}
