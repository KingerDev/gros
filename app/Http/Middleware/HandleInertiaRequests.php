<?php

namespace App\Http\Middleware;

use App\Models\Loan;
use App\Models\User;
use App\Services\FocusPanel;
use App\Support\DefaultCategories;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $user,
            ],
            'settings' => $user ? [
                'accent' => $user->accent,
                'showDecimals' => (bool) $user->show_decimals,
                'privacyMode' => (bool) $user->privacy_mode,
            ] : null,
            'summary' => $user ? $this->summary($user) : null,
            // pravý panel s rozpočtami a cieľmi (pri čiastočnom reloade sa nepočíta)
            'focus' => fn () => $user ? app(FocusPanel::class)->for($user) : null,
            // príkazové pole (⌘K): kam sa zapíše „obed 12,50"
            'quick' => fn () => $user ? $this->quick($user) : null,
            'categories' => $user ? $this->categories($user) : [],
            'recentCategoryIds' => $user ? $this->recentCategoryIds($user) : [],
            'events' => $user ? $this->events($user) : [],
            // POZOR: nesmie sa volať 'ref' — Inertia spreadne page-propy na vnode
            // stránky a Vue by 'ref' vyložil ako template ref (crash v prode).
            'catalog' => [
                'kindLabels' => __('gros.kind_labels'),
                // hodnoty accounts.type + preložený názov (formulár účtu v appke)
                'accountTypes' => collect(__('gros.account_types'))
                    ->map(fn ($label, $value) => ['value' => $value, 'label' => $label])
                    ->values(),
                'palette' => config('gros.palette'),
                'accentOptions' => config('gros.accent_options'),
            ],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
            ],
        ];
    }

    /**
     * Lightweight net-worth summary shown in the sidebar on every page.
     *
     * @return array<string, mixed>
     */
    protected function summary(User $user): array
    {
        $cash = (float) $user->accounts()->sum('balance');

        $portfolio = 0.0;
        foreach ($user->investments()->get(['units', 'current_price']) as $inv) {
            $portfolio += (float) $inv->units * (float) $inv->current_price;
        }

        $debt = (float) $user->loans()->where('kind', 'owe')->sum('balance');

        return [
            'cash' => $cash,
            'portfolio' => $portfolio,
            'netWorth' => $cash + $portfolio + Loan::assetsOf($user) - $debt,
            'accountCount' => $user->accounts()->count(),
        ];
    }

    /**
     * Účty na rýchly zápis; predvolený je ten, z ktorého sa naposledy platilo.
     *
     * @return array<string, mixed>
     */
    protected function quick(User $user): array
    {
        $accounts = $user->accounts()->orderBy('name')->get(['id', 'name']);
        $last = $user->transactions()->where('type', 'expense')->orderByDesc('date')->orderByDesc('id')->value('account_id');

        return [
            'accounts' => $accounts,
            'accountId' => $accounts->contains('id', $last) ? $last : $accounts->first()?->id,
        ];
    }

    /**
     * Plochý zoznam kategórií používateľa (frontend si z neho postaví strom
     * aj mapu id → {name, color, icon} na zobrazovanie).
     *
     * @return array<int, array<string, mixed>>
     */
    protected function categories(User $user): array
    {
        return $user->categories()
            ->orderBy('position')
            ->orderBy('name')
            ->get(['id', 'parent_id', 'name', 'type', 'color', 'icon', 'is_savings', 'no_receipt'])
            // appka v angličtine dostane aj slovensky založené kategórie po anglicky (a naopak)
            ->map(fn ($c) => ['name' => DefaultCategories::displayName($c->name, app()->getLocale())] + $c->toArray())
            ->toArray();
    }

    /**
     * Udalosti (dovolenka…) — na výber pri transakcii a na štítky v zoznamoch.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function events(User $user): array
    {
        return $user->events()
            ->orderByDesc('starts_on')
            ->get(['id', 'name', 'starts_on', 'ends_on', 'color', 'icon'])
            ->map(fn ($e) => [
                'id' => $e->id,
                'name' => $e->name,
                'starts_on' => $e->starts_on->toDateString(),
                'ends_on' => $e->ends_on->toDateString(),
                'color' => $e->color,
                'icon' => $e->icon,
            ])
            ->all();
    }

    /**
     * ID naposledy použitých kategórií (na rýchly výber pri zápise transakcie).
     *
     * @return array<int, int>
     */
    protected function recentCategoryIds(User $user): array
    {
        return $user->transactions()
            ->whereNotNull('category_id')
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->limit(40)
            ->pluck('category_id')
            ->unique()
            ->take(8)
            ->values()
            ->all();
    }
}
