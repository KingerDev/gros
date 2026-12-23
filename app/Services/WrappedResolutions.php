<?php

namespace App\Services;

use App\Models\WrappedResolution;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Ročné ciele z Wrapped: aké typy existujú a ako sa vyhodnocujú nad číslami roka
 * (WrappedService::build). Nič sa nepočíta zvlášť — cieľ sa meria tým istým,
 * čo ukazuje Wrapped.
 */
class WrappedResolutions
{
    /**
     * dir: min = treba dosiahnuť aspoň target, max = neprekročiť target.
     * pace: či sa dá počas roka merať priebežne (pomerná časť cieľa).
     */
    public const TYPES = [
        'savings_rate_min' => ['label' => 'Miera úspor aspoň', 'unit' => '%', 'dir' => 'min', 'pace' => false],
        'expense_max' => ['label' => 'Výdavky za rok najviac', 'unit' => '€', 'dir' => 'max', 'pace' => true],
        'category_max' => ['label' => 'Za kategóriu najviac', 'unit' => '€', 'dir' => 'max', 'pace' => true],
        'income_min' => ['label' => 'Príjmy za rok aspoň', 'unit' => '€', 'dir' => 'min', 'pace' => true],
        'invest_min' => ['label' => 'Investovať aspoň', 'unit' => '€', 'dir' => 'min', 'pace' => true],
        'no_spend_days_min' => ['label' => 'Dní bez míňania aspoň', 'unit' => 'dní', 'dir' => 'min', 'pace' => true],
        'net_worth_min' => ['label' => 'Čisté imanie na konci roka aspoň', 'unit' => '€', 'dir' => 'min', 'pace' => false],
        'debt_repaid_min' => ['label' => 'Splatiť dlh aspoň', 'unit' => '€', 'dir' => 'min', 'pace' => true],
    ];

    /** Čitateľný názov cieľa, napr. „Jedlo najviac 1 800 €". */
    public static function label(string $type, float $target, ?string $category = null): string
    {
        $t = self::TYPES[$type];
        $amount = $t['unit'] === '€'
            ? number_format($target, 0, ',', ' ').' €'
            : number_format($target, 0, ',', ' ').' '.$t['unit'];

        if ($type === 'category_max') {
            return ($category ?? 'Kategória').' najviac '.$amount;
        }

        return $t['label'].' '.$amount;
    }

    /** Skutočná hodnota cieľa z čísel roka. */
    public static function actual(string $type, array $d, ?int $categoryId): ?float
    {
        return match ($type) {
            'savings_rate_min' => (float) $d['totals']['savingsRate'],
            'expense_max' => (float) $d['totals']['expense'],
            'income_min' => (float) $d['totals']['income'],
            'category_max' => (float) (collect($d['categories']['all'] ?? [])->firstWhere('id', $categoryId)['amount'] ?? 0),
            'invest_min' => (float) ($d['investments']['bought'] ?? 0),
            'no_spend_days_min' => (float) $d['days']['noSpend'],
            'net_worth_min' => isset($d['netWorth']['end']) ? (float) $d['netWorth']['end'] : null,
            'debt_repaid_min' => (float) ($d['netWorth']['debtRepaid'] ?? 0),
            default => null,
        };
    }

    /**
     * @param  Collection<int, WrappedResolution>  $resolutions
     * @param  array<string, mixed>  $d  WrappedService::build
     * @return list<array<string, mixed>>
     */
    public static function evaluate(Collection $resolutions, array $d): array
    {
        $from = CarbonImmutable::parse($d['from']);
        $to = CarbonImmutable::parse($d['to']);
        $daysInYear = $from->daysInYear;
        $elapsed = min(1.0, ((int) $from->diffInDays($to) + 1) / $daysInYear);

        return $resolutions->filter(fn (WrappedResolution $r) => isset(self::TYPES[$r->type]))
            ->map(function (WrappedResolution $r) use ($d, $elapsed) {
                $t = self::TYPES[$r->type];
                $actual = self::actual($r->type, $d, $r->category_id);
                $target = $r->target;
                $partial = (bool) $d['partial'];
                // pri priebežnom cieli sa porovnáva s pomernou časťou roka
                $expected = $partial && $t['pace'] ? $target * $elapsed : $target;

                if ($actual === null) {
                    $status = 'unknown';
                } elseif ($t['dir'] === 'min') {
                    $status = $actual >= $target ? 'done' : ($partial ? ($actual >= $expected ? 'on_track' : 'behind') : 'failed');
                } else {
                    $status = $actual > $target ? 'failed' : ($partial ? ($actual <= $expected ? 'on_track' : 'behind') : 'done');
                }

                return [
                    'id' => $r->id,
                    'type' => $r->type,
                    'label' => self::label($r->type, $target, $r->category?->name),
                    'unit' => $t['unit'],
                    'dir' => $t['dir'],
                    'target' => $target,
                    'actual' => $actual === null ? null : round($actual, 2),
                    'expected' => round($expected, 2),
                    'pct' => $actual === null || $target == 0.0 ? null : round($actual / $target * 100, 1),
                    'status' => $status,
                    'reason' => $r->reason,
                ];
            })->values()->all();
    }
}
