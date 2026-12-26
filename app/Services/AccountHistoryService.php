<?php

namespace App\Services;

use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Zostatky účtov spätne v čase: od dnešného zostatku sa odpočítajú neskoršie
 * transakcie. Ručná oprava zostatku transakciou nie je, preto je to odhad.
 */
class AccountHistoryService
{
    /**
     * Zostatok každého účtu na konci posledných N týždňov, posledný bod je dnešok.
     *
     * @return array<int, list<float>> id účtu → zostatky od najstaršieho
     */
    public function weekly(User $user, int $weeks = 12): array
    {
        $today = CarbonImmutable::today();
        $from = $today->subWeeks($weeks);

        // zmena zostatku po účtoch a týždňoch (0 = posledných 7 dní)
        $flow = [];
        $add = function (?int $account, int $week, float $amount) use (&$flow) {
            if ($account !== null) {
                $flow[$account][$week] = ($flow[$account][$week] ?? 0) + $amount;
            }
        };

        $transactions = $user->transactions()
            ->whereDate('date', '>', $from->toDateString())
            ->get(['account_id', 'to_account_id', 'type', 'amount', 'date']);

        foreach ($transactions as $t) {
            $days = (int) CarbonImmutable::parse($t->date)->startOfDay()->diffInDays($today, false);
            $week = intdiv(max(0, $days), 7);
            $amount = (float) $t->amount;
            $add($t->account_id, $week, $t->type === 'income' ? $amount : -$amount);
            if ($t->type === 'transfer') {
                $add($t->to_account_id, $week, $amount);
            }
        }

        $out = [];
        foreach ($user->accounts()->get(['id', 'balance']) as $account) {
            $balance = (float) $account->balance;
            $series = [round($balance, 2)];
            for ($week = 0; $week < $weeks; $week++) {
                $balance -= $flow[$account->id][$week] ?? 0;
                $series[] = round($balance, 2);
            }
            $out[$account->id] = array_reverse($series);
        }

        return $out;
    }
}
