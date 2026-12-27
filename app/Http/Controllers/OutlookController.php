<?php

namespace App\Http\Controllers;

use App\Services\OutlookService;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Výhľad: koľko bude na účtoch, či vyjdú ciele a ako bude vyzerať mesiac po škole. */
class OutlookController extends Controller
{
    public function index(Request $request, OutlookService $outlook): Response
    {
        $user = $request->user();
        $last = $user->transactions()->analyzed()->where('type', 'income')
            ->whereDate('date', '>=', CarbonImmutable::today()->subDays(31)->toDateString())
            ->whereDate('date', '<=', CarbonImmutable::today()->toDateString())
            ->orderByDesc('date')->orderByDesc('id')->first(['amount', 'date', 'note']);

        return Inertia::render('gros/Outlook', [
            'outlook' => $outlook->forUser($user),
            'after' => $outlook->afterSchool($user),
            // na predvyplnenie „prišli peniaze"
            'lastIncome' => $last ? ['amount' => (float) $last->amount, 'date' => $last->date->toDateString()] : null,
            // pevný príjem z Nastavení má na Prehľade prednosť pred odhadom mesiaca
            'fixedIncome' => $user->monthly_income !== null ? (float) $user->monthly_income : null,
        ]);
    }

    /** Vlastný očakávaný príjem na mesiac; prázdna suma vráti odhad. */
    public function income(Request $request): RedirectResponse
    {
        $current = CarbonImmutable::today()->format('Y-m');
        $data = $request->validate([
            'month' => ['required', 'date_format:Y-m', 'after_or_equal:'.$current],
            'amount' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
        ]);

        $user = $request->user();
        // čo už prešlo, výhľad nepotrebuje
        $own = array_filter((array) ($user->outlook['income'] ?? []), fn ($ym) => $ym >= $current, ARRAY_FILTER_USE_KEY);
        unset($own[$data['month']]);
        if (isset($data['amount'])) {
            $own[$data['month']] = round((float) $data['amount'], 2);
        }
        ksort($own);

        $user->update(['outlook' => ['income' => $own] + ($user->outlook ?? [])]);

        return back()->with('success', isset($data['amount']) ? 'Príjem mesiaca uložený.' : 'Mesiac sa opäť odhaduje.');
    }

    /** Či sa veľký výdavok zopakuje. Rozhodnutie platí aj pre Rezervu. */
    public function oneOff(Request $request): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'id' => ['required', 'integer', Rule::exists('transactions', 'id')->where('user_id', $user->id)],
            'recurring' => ['required', 'boolean'],
        ]);

        $id = (int) $data['id'];
        $ids = array_values(array_diff(array_map('intval', $user->reserve_profile['recurring_transaction_ids'] ?? []), [$id]));
        if ($data['recurring']) {
            $ids[] = $id;
        }
        $user->update(['reserve_profile' => ['recurring_transaction_ids' => $ids] + ($user->reserve_profile ?? [])]);

        return back()->with('success', $data['recurring'] ? 'Ráta sa medzi bežné výdavky.' : 'Do budúcna sa neráta.');
    }

    /** Predstava o mesiaci po škole. Plán v Dôchodku nemení. */
    public function after(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'income' => ['required', 'numeric', 'min:0', 'max:9999999'],
            'housing' => ['required', 'numeric', 'min:0', 'max:9999999'],
            'extra' => ['required', 'numeric', 'min:0', 'max:9999999'],
        ]);

        $user = $request->user();
        $user->update(['outlook' => ['after' => array_map('floatval', $data)] + ($user->outlook ?? [])]);

        return back()->with('success', 'Uložené.');
    }
}
