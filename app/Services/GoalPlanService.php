<?php

namespace App\Services;

use App\Models\Goal;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Koľko odkladať na sporiace ciele. Pevná suma mesačne pri kolísavom príjme
 * nefunguje — v slabom mesiaci na ňu nie je a v silnom by šlo dať viac. Preto
 * podiel: zvyšok do cieľa delený všetkým, čo do termínu ešte príde.
 */
class GoalPlanService
{
    /** Cieľ, ktorý by zjedol viac než polovicu príjmu, do plánu mesiaca nevstupuje. */
    public const MAX_SHARE = 0.5;

    protected const MAX_MONTHS = 120;

    public function __construct(protected IncomeForecast $income) {}

    /**
     * status: done | open (bez termínu) | late | no_income (do termínu nič nepríde)
     * | hard (treba priveľa) | ok
     *
     * @return list<array<string, mixed>>
     */
    public function forUser(User $user): array
    {
        $today = CarbonImmutable::today();
        $goals = $user->goals()->orderBy('created_at')->orderBy('id')->get();

        $last = $goals->filter(fn (Goal $g) => $g->deadline && $this->remaining($g) > 0)->max('deadline');
        $months = [];
        if ($last && $today->lte($last)) {
            $ahead = (int) $today->startOfMonth()->diffInMonths(CarbonImmutable::parse($last)->startOfMonth());
            $months = $this->income->forUser($user, min(self::MAX_MONTHS, $ahead))['months'];
        }

        $rows = $goals->map(fn (Goal $g) => $this->plan($g, $months, $today))->all();

        // do mesačného plánu sa zmestia ciele od najbližšieho termínu, kým spolu nechcú priveľa
        $total = 0.0;
        $order = array_keys($rows);
        usort($order, fn ($a, $b) => ($rows[$a]['deadline'] ?? '9999') <=> ($rows[$b]['deadline'] ?? '9999'));
        foreach ($order as $i) {
            if ($rows[$i]['status'] === 'ok' && $total + $rows[$i]['share'] <= self::MAX_SHARE + 1e-9) {
                $total += $rows[$i]['share'];
                $rows[$i]['in_plan'] = true;
            }
        }

        return $rows;
    }

    /**
     * Koľko z príjmu tohto mesiaca patrí cieľom: podiel tých, ktoré sú v pláne,
     * najmenej však to, čo sa z neho už naozaj odložilo.
     *
     * @param  list<array<string, mixed>>  $goals
     */
    public function shareOf(array $goals, float $income): float
    {
        $sum = 0.0;
        foreach ($goals as $g) {
            $share = $g['in_plan'] ? min($g['remaining'] + $g['deposited'], $g['share'] * $income) : 0.0;
            $sum += max($g['deposited'], $share);
        }

        return round($sum, 2);
    }

    /**
     * @param  list<array<string, mixed>>  $months
     * @return array<string, mixed>
     */
    protected function plan(Goal $goal, array $months, CarbonImmutable $today): array
    {
        $remaining = $this->remaining($goal);
        $deadline = $goal->deadline?->toDateString();

        // počíta sa len to, čo príde po dnešku a najneskôr v deň termínu
        $coming = array_filter($months, fn ($m) => $deadline !== null && $m['rest'] > 0 && $m['date'] <= $deadline);
        $income = array_sum(array_column($coming, 'rest'));

        // celé percentá nahor: ľahšie sa pamätajú a termín vyjde s malou rezervou
        $share = $income > 0 && $remaining > 0 ? ceil(round($remaining / $income * 100, 6)) / 100 : null;

        $status = match (true) {
            $remaining <= 0 => 'done',
            $deadline === null => 'open',
            $deadline < $today->toDateString() => 'late',
            $share === null => 'no_income',
            $share > self::MAX_SHARE => 'hard',
            default => 'ok',
        };
        $known = in_array($status, ['ok', 'hard'], true);
        $amounts = $known ? array_map(fn ($m) => $m['rest'] * $share, $coming) : [];

        return [
            'id' => $goal->id,
            'name' => $goal->name,
            'target_amount' => (float) $goal->target_amount,
            'saved_amount' => (float) $goal->saved_amount,
            // odložené tento mesiac cez „Prišli peniaze"
            'deposited' => (float) ($goal->deposits[$today->format('Y-m')] ?? 0),
            'color' => $goal->color,
            'deadline' => $deadline,
            'remaining' => $remaining,
            'status' => $status,
            'share' => $known ? $share : null,
            // v najslabšom a najsilnejšom mesiaci do termínu
            'least' => $amounts ? round(min($amounts), 2) : null,
            'most' => $amounts ? round(max($amounts), 2) : null,
            'income' => $known ? round($income, 2) : null,
            'in_plan' => false,
        ];
    }

    protected function remaining(Goal $goal): float
    {
        return round(max(0, (float) $goal->target_amount - (float) $goal->saved_amount), 2);
    }
}
