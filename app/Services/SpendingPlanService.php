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

        // Mesačný príjem: ručne nastavený, inak odhad z histórie
        $incomeIsEstimate = $user->monthly_income === null;
        $income = $incomeIsEstimate ? $this->estimatedMonthlyIncome($user) : (float) $user->monthly_income;
        $savings = (float) ($user->savings_goal ?? 0);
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
            ->get(['id', 'event_id', 'category_id', 'note', 'amount', 'refunded_amount']);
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
            'configured' => $income > 0,
            'incomeIsEstimate' => $incomeIsEstimate,
            'income' => round($income, 2),
            'fixed' => round($fixed, 2),
            'savings' => round($savings, 2),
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
            'estimateSuggestion' => round($this->estimatedMonthlyIncome($user), 2),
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
    protected function subscriptionsPaidByHand(User $user, Collection $rows, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $posted = $user->transactions()->where('source', 'subscription')
            ->whereDate('date', '>=', $from->toDateString())->whereDate('date', '<=', $to->toDateString())
            ->pluck('source_id');

        $ids = [];
        foreach ($user->subscriptions()->whereNotIn('id', $posted->filter())->get(['id', 'name', 'amount', 'category_id']) as $s) {
            $price = (float) $s->amount;
            $match = $rows->first(fn ($t) => ! in_array($t->id, $ids, true) && (
                trim((string) $t->note) === ''
                    ? $t->category_id !== null && $t->category_id === $s->category_id && abs($t->net_amount - $price) < 0.005
                    : abs($t->net_amount - $price) <= $price * 0.1 && $this->suggester->sameName($t->note, $s->name)
            ));
            if ($match) {
                $ids[] = $match->id;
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

    /**
     * Odhad mesačného príjmu = priemer za posledné 3 ukončené mesiace, v ktorých
     * bol nejaký pohyb. Mesiac bez príjmu sa ráta ako nula — pri nepravidelnom
     * zárobku je súčasťou priemeru. Pôžičky a iné presuny nie sú príjem.
     */
    protected function estimatedMonthlyIncome(User $user): float
    {
        $today = CarbonImmutable::today();
        $sum = 0.0;
        $counted = 0;

        for ($i = 1; $i <= 3; $i++) {
            $m = $today->subMonthsNoOverflow($i);
            $inMonth = fn ($q) => $q->whereDate('date', '>=', $m->startOfMonth()->toDateString())->whereDate('date', '<=', $m->endOfMonth()->toDateString());
            if (! $inMonth($user->transactions()->analyzed())->exists()) {
                continue; // mesiac bez záznamov = ešte sa neevidovalo, nie nulový príjem
            }
            $sum += (float) $inMonth($this->classifier->excludeSavings($user->transactions()->analyzed(), $user))
                ->where('type', 'income')
                ->sum('amount');
            $counted++;
        }

        return $counted > 0 ? $sum / $counted : 0.0;
    }
}
