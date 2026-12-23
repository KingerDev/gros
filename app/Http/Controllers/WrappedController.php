<?php

namespace App\Http\Controllers;

use App\Jobs\AnalyzeWrappedYear;
use App\Models\WrappedResolution;
use App\Models\WrappedYear;
use App\Services\WrappedResolutions;
use App\Services\WrappedService;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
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
            return Inertia::render('gros/Wrapped', ['year' => null, 'years' => [], 'wrapped' => null, 'history' => [], 'nextResolutions' => []]);
        }

        $row = $wrapped->forYear($user, $year);

        return Inertia::render('gros/Wrapped', [
            'year' => $year,
            'years' => $years,
            'wrapped' => [
                'data' => $row->data,
                'comment' => $row->comment,
                'analysis' => $row->analysis,
                'analysisStatus' => $this->analysisStatus($row),
                'analysisError' => $row->analysis_status === 'failed' ? $row->analysis_error : null,
                'final' => $row->isFinal(),
                'finalizedAt' => $row->finalized_at?->toIso8601String(),
                'seen' => $row->seen_at !== null,
                // uzavrieť sa dá až rok, ktorý skončil
                'canFinalize' => $year < CarbonImmutable::today()->year,
            ],
            'history' => $wrapped->history($user, $years),
            // ciele, ktoré si si z tohto roka zobral na ďalší
            'nextResolutions' => $user->wrappedResolutions()->with('category')->where('year', $year + 1)->orderBy('id')->get()
                ->map(fn (WrappedResolution $r) => [
                    'id' => $r->id,
                    'type' => $r->type,
                    'target' => $r->target,
                    'label' => WrappedResolutions::label($r->type, $r->target, $r->category?->name),
                    'reason' => $r->reason,
                ])->all(),
        ]);
    }

    /** Príbeh bol prehratý — nabudúce sa otvorí rovno prehľad. */
    public function seen(Request $request, int $year): RedirectResponse
    {
        $request->user()->wrappedYears()->where('year', $year)->whereNull('seen_at')->update(['seen_at' => now()]);

        return back();
    }

    /** Uzavrie rok: posledný prepočet, zmrazenie a analýza od Clauda. */
    public function finalize(Request $request, int $year, WrappedService $wrapped): RedirectResponse
    {
        if ($year >= CarbonImmutable::today()->year) {
            throw ValidationException::withMessages(['year' => 'Rok sa dá uzavrieť až po jeho skončení.']);
        }

        $row = $request->user()->wrappedYears()->firstOrNew(['year' => $year]);
        $row->data = $wrapped->build($request->user(), $year);
        $row->finalized_at = now();
        $row->save();

        if (! $row->analysisRunning()) {
            $this->startAnalysis($row);
        }

        return back()->with('success', "Rok {$year} je uzavretý. Claude k nemu píše analýzu.");
    }

    /** Znova otvorí uzavretý rok — čísla sa začnú znova prepočítavať. */
    public function reopen(Request $request, int $year): RedirectResponse
    {
        $request->user()->wrappedYears()->where('year', $year)->update(['finalized_at' => null]);

        return back()->with('success', "Rok {$year} je znova otvorený.");
    }

    /** Nová analýza od Clauda nad aktuálnymi číslami roka (beží na pozadí). */
    public function analyze(Request $request, int $year, WrappedService $wrapped): RedirectResponse
    {
        abort_unless(in_array($year, $wrapped->availableYears($request->user()), true), 404);

        $row = $wrapped->forYear($request->user(), $year);
        if ($row->analysisRunning()) {
            throw ValidationException::withMessages(['analysis' => 'Analýza už beží.']);
        }

        $this->startAnalysis($row);

        return back();
    }

    /** Prevezme navrhnuté ciele na ďalší rok (nahradí doterajšie ciele toho roka). */
    public function storeResolutions(Request $request, int $year): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'goals' => ['present', 'array', 'max:10'],
            'goals.*.type' => ['required', Rule::in(array_keys(WrappedResolutions::TYPES))],
            'goals.*.target' => ['required', 'numeric', 'gt:0', 'max:100000000'],
            'goals.*.categoryId' => ['nullable', 'integer', Rule::exists('categories', 'id')->where('user_id', $user->id)],
            'goals.*.reason' => ['nullable', 'string', 'max:500'],
        ]);

        foreach ($data['goals'] as $i => $g) {
            if ($g['type'] === 'category_max' && empty($g['categoryId'])) {
                throw ValidationException::withMessages(["goals.{$i}.categoryId" => 'Vyber kategóriu.']);
            }
            if ($g['type'] === 'savings_rate_min' && $g['target'] > 100) {
                throw ValidationException::withMessages(["goals.{$i}.target" => 'Miera úspor môže byť najviac 100 %.']);
            }
        }

        $target = $year + 1;
        $user->wrappedResolutions()->where('year', $target)->delete();
        foreach ($data['goals'] as $g) {
            $user->wrappedResolutions()->create([
                'year' => $target,
                'type' => $g['type'],
                'target' => $g['target'],
                'category_id' => $g['type'] === 'category_max' ? $g['categoryId'] : null,
                'reason' => $g['reason'] ?? null,
            ]);
        }

        return back()->with('success', count($data['goals']) ? "Ciele na rok {$target} sú uložené." : "Ciele na rok {$target} sú zrušené.");
    }

    public function destroyResolution(Request $request, WrappedResolution $resolution): RedirectResponse
    {
        abort_unless($resolution->user_id === $request->user()->id, 404);
        $resolution->delete();

        return back();
    }

    protected function startAnalysis(WrappedYear $row): void
    {
        $row->update(['analysis_status' => 'pending', 'analysis_error' => null, 'analysis_started_at' => now()]);
        AnalyzeWrappedYear::dispatchAfterResponse($row->id);
    }

    protected function analysisStatus(WrappedYear $row): ?string
    {
        if ($row->analysis_status === 'pending') {
            return $row->analysisRunning() ? 'pending' : 'failed';
        }

        return $row->analysis_status;
    }
}
