<?php

namespace App\Http\Controllers;

use App\Services\Assistant\AssistantException;
use App\Services\WrappedCommentWriter;
use App\Services\WrappedService;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Groš Wrapped — ročné zhrnutie. Kým rok neuzavrieš, počíta sa naživo;
 * uzavretý rok ostane zmrazený na porovnanie v ďalších rokoch.
 */
class WrappedController extends Controller
{
    public function index(Request $request, WrappedService $wrapped): Response
    {
        $user = $request->user();
        $years = $wrapped->availableYears($user);
        $asked = (int) $request->query('year');
        $year = in_array($asked, $years, true) ? $asked : (end($years) ?: null);

        if ($year === null) {
            return Inertia::render('gros/Wrapped', ['year' => null, 'years' => [], 'wrapped' => null, 'history' => []]);
        }

        $row = $wrapped->forYear($user, $year);

        return Inertia::render('gros/Wrapped', [
            'year' => $year,
            'years' => $years,
            'wrapped' => [
                'data' => $row->data,
                'comment' => $row->comment,
                'final' => $row->isFinal(),
                'finalizedAt' => $row->finalized_at?->toIso8601String(),
                'seen' => $row->seen_at !== null,
                // uzavrieť sa dá až rok, ktorý skončil
                'canFinalize' => $year < CarbonImmutable::today()->year,
            ],
            'history' => $wrapped->history($user, $years),
        ]);
    }

    /** Príbeh bol prehratý — nabudúce sa otvorí rovno prehľad. */
    public function seen(Request $request, int $year): RedirectResponse
    {
        $request->user()->wrappedYears()->where('year', $year)->whereNull('seen_at')->update(['seen_at' => now()]);

        return back();
    }

    /** Uzavrie rok: posledný prepočet, zmrazenie a komentár od Clauda. */
    public function finalize(Request $request, int $year, WrappedService $wrapped, WrappedCommentWriter $writer): RedirectResponse
    {
        if ($year >= CarbonImmutable::today()->year) {
            throw ValidationException::withMessages(['year' => 'Rok sa dá uzavrieť až po jeho skončení.']);
        }

        $row = $request->user()->wrappedYears()->firstOrNew(['year' => $year]);
        $row->data = $wrapped->build($request->user(), $year);
        $row->finalized_at = now();
        $row->save();

        set_time_limit(120);
        try {
            $row->update(['comment' => $writer->write($row->data)]);
        } catch (AssistantException $e) {
            Log::warning('Wrapped: komentár sa nenapísal', ['error' => $e->getMessage()]);

            return back()->with('success', "Rok {$year} je uzavretý. Komentár sa nepodarilo napísať — skús ho vygenerovať znova.");
        }

        return back()->with('success', "Rok {$year} je uzavretý a uložený.");
    }

    /** Znova otvorí uzavretý rok — čísla sa začnú znova prepočítavať. */
    public function reopen(Request $request, int $year): RedirectResponse
    {
        $request->user()->wrappedYears()->where('year', $year)->update(['finalized_at' => null]);

        return back()->with('success', "Rok {$year} je znova otvorený.");
    }

    /** Nový komentár od Clauda nad aktuálnymi číslami roka. */
    public function comment(Request $request, int $year, WrappedService $wrapped, WrappedCommentWriter $writer): RedirectResponse
    {
        abort_unless(in_array($year, $wrapped->availableYears($request->user()), true), 404);

        $row = $wrapped->forYear($request->user(), $year);

        set_time_limit(120);
        try {
            $row->update(['comment' => $writer->write($row->data)]);
        } catch (AssistantException $e) {
            throw ValidationException::withMessages(['comment' => $e->getMessage()]);
        }

        return back();
    }
}
