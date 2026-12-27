<?php

namespace App\Services;

use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Mesačný plán míňania ("koľko môžem ešte minúť") + projekcia tempa.
 * Vždy počíta pre AKTUÁLNY kalendárny mesiac.
 */
class SpendingPlanService
{
    public function __construct(
        protected ExpenseClassifier $classifier,
        protected CategorySuggester $suggester,
        protected GoalPlanService $goals,
        protected IncomeForecast $forecast,
    ) {}

    /** @return array<string, mixed> */
    public function current(User $user): array
    {
        $today = CarbonImmutable::today();
        $monthStart = $today->startOfMonth();
        $monthEnd = $today->endOfMonth();
        $daysInMonth = (int) $today->daysInMonth;
        $dayOfMonth = (int) $today->day;
        $daysLeft = max(1, $daysInMonth - $dayOfMonth + 1); // vrátane dneška

        // Mesačný príjem: zadaný vo Výhľade práve na tento mesiac, inak ručne
        // nastavený, inak rovnaký odhad ako vo Výhľade — čo už prišlo a čo ešte
        // má prísť podľa toho istého mesiaca pred rokom
        $own = $this->forecast->ownMonths($user)[$today->format('Y-m')] ?? null;
        $forecast = $this->forecast->forUser($user, 0);
        $month = $forecast['months'][0];
        $guess = $own === null && $user->monthly_income === null;
        $incomeIsEstimate = $guess && ($month['rest'] > 0 || $month['received'] <= 0);
        $income = $own ?? ($guess ? $month['expected'] : (float) $user->monthly_income);
        // Na ciele ide podiel z príjmu; ručne nastavené sporenie ich v sebe už má,
        // preto platí väčšie z oboch, nie súčet
        $goals = $this->goals->shareOf($this->goals->forUser($user), $income);
        $savings = max((float) ($user->savings_goal ?? 0), $goals);
        $fixed = $this->monthlyFixed($user);

        // Voľné na míňanie tento mesiac
        $disposable = $income - $fixed - $savings;

        // Už minuté tento mesiac (len výdavky, bez prevodov, po odrátaní vrátení).
        // Automaticky zaúčtované predplatné a splátky sú už vo $fixed — keby sa
        // rátali aj tu, po ich zaplatení by sa odrátali dvakrát.
        $rows = $this->classifier->excludeSavings($user->transactions()->analyzed(), $user)
            ->where('type', 'expense')
            ->where(fn ($q) => $q->whereNull('source')->orWhereNotIn('source', ['subscription', 'loan']))
            ->whereDate('date', '>=', $monthStart->toDateString())->whereDate('date', '<=', $monthEnd->toDateString())
            ->get(['id', 'split_id', 'event_id', 'category_id', 'note', 'amount', 'refunded_amount']);
        $rows = $rows->whereNotIn('id', $this->subscriptionsPaidByHand($user, $rows, $monthStart, $monthEnd));
        $spent = (float) $rows->sum('net_amount');
        $eventSpent = (float) $rows->whereNotNull('event_id')->sum('net_amount');

        $safeToSpend = $disposable - $spent;
        $dailyLimit = max(0, $safeToSpend) / $daysLeft;

        // Projekcia podľa tempa (koľko minie do konca mesiaca pri tomto tempe).
        // Fixné platby sa nepremietajú — sú vo $fixed, nie v $spent. Udalosť
        // (dovolenka) sa ráta raz — inak by týždeň v Dubline tvrdil, že takto
        // sa bude míňať celý mesiac.
        $routineSpent = $spent - $eventSpent;
        $projectedSpend = $eventSpent + ($dayOfMonth > 0 ? $routineSpent / $dayOfMonth * $daysInMonth : 0);
        $projectedLeftover = $disposable - $projectedSpend;

        return [
            // mesiac bez príjmu je pri kolísavom zárobku normálny, plán platí aj vtedy
            'configured' => $income > 0 || ($guess && $forecast['average'] > 0),
            'incomeIsEstimate' => $incomeIsEstimate,
            'income' => round($income, 2),
            'fixed' => round($fixed, 2),
            'savings' => round($savings, 2),
            'goals' => $goals,
            'disposable' => round($disposable, 2),
            'spent' => round($spent, 2),
            'eventSpent' => round($eventSpent, 2),
            'safeToSpend' => round($safeToSpend, 2),
            'dailyLimit' => round($dailyLimit, 2),
            'projectedSpend' => round($projectedSpend, 2),
            'projectedLeftover' => round($projectedLeftover, 2),
            'onTrack' => $projectedLeftover >= 0,
            'daysInMonth' => $daysInMonth,
            'dayOfMonth' => $dayOfMonth,
            'daysLeft' => $daysLeft,
            'monthLabel' => __('gros.months')[(int) $today->month].' '.$today->year,
            'estimateSuggestion' => $month['expected'],
        ];
    }

    /**
     * Predplatné, ktoré si tento mesiac zapísal ručne — nemá automatickú platbu
     * alebo si ho do Predplatného pridal až po zaplatení. Je už vo $fixed, takže
     * ako ručný výdavok by sa odrátalo druhýkrát. Každé predplatné zakryje
     * nanajvýš jednu platbu, a len keď ju tento mesiac nezaúčtovala appka.
     *
     * @param  Collection<int, Transaction>  $rows
     * @return list<int>
     */
    public function subscriptionsPaidByHand(User $user, Collection $rows, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $posted = $user->transactions()->where('source', 'subscription')
            ->whereDate('date', '>=', $from->toDateString())->whereDate('date', '<=', $to->toDateString())
            ->pluck('source_id');

        $ids = [];
        $payments = Transaction::payments($rows);
        foreach ($user->subscriptions()->whereNotIn('id', $posted->filter())->get(['id', 'name', 'amount', 'category_id']) as $s) {
            $price = (float) $s->amount;
            $match = $payments->first(fn ($t) => ! in_array($t->id, $ids, true) && (
                trim((string) $t->note) === ''
                    ? $t->category_id !== null && $t->category_id === $s->category_id && abs($t->net_amount - $price) < 0.005
                    : abs($t->net_amount - $price) <= $price * 0.1 && $this->suggester->sameName($t->note, $s->name)
            ));
            if ($match) {
                // pri rozdelenej platbe všetky jej časti
                array_push($ids, ...$rows->filter(fn ($t) => $t->paymentId() === $match->paymentId())->pluck('id'));
            }
        }

        return $ids;
    }

    /** Fixné mesačné náklady = predplatné (normalizované na mesiac) + splátky úverov (dlžím). */
    protected function monthlyFixed(User $user): float
    {
        $subs = $user->subscriptions()->get(['amount', 'cycle'])
            ->sum(fn ($s) => $s->cycle === 'yearly' ? (float) $s->amount / 12 : (float) $s->amount);

        // splatený úver už nič nestojí, aj keď v zozname ostal
        $loans = (float) $user->loans()->where('kind', 'owe')->where('balance', '>', 0)->sum('payment');

        return (float) $subs + $loans;
    }
}
