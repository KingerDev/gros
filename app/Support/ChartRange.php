<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * Dĺžka časového grafu (imanie, portfólio) v mesiacoch, 0 = celé obdobie,
 * WEEK = týždeň. Voľba z prepínača sa pamätá v session. Krátke úseky idú po
 * dňoch (1T, 1M), stredné po týždňoch (6M, 1R), dlhšie po mesiacoch.
 */
class ChartRange
{
    /** Týždeň nemá mesačné číslo. */
    public const WEEK = -1;

    public const ALLOWED = [self::WEEK, 1, 6, 12, 24, 60, 0];

    public static function fromRequest(Request $request, string $param, string $sessionKey): int
    {
        if ($request->has($param) && in_array($request->integer($param), self::ALLOWED, true)) {
            $request->session()->put($sessionKey, $request->integer($param));
        }

        $range = $request->session()->get($sessionKey, 0);

        return in_array($range, self::ALLOWED, true) ? $range : 0;
    }

    /** 'day' | 'week' | 'month' */
    public static function unit(int $range): string
    {
        return match (true) {
            in_array($range, [self::WEEK, 1], true) => 'day',
            in_array($range, [6, 12], true) => 'week',
            default => 'month',
        };
    }

    /** Prvý deň denného úseku (1T, 1M). */
    public static function dailyFrom(int $range): CarbonImmutable
    {
        return $range === self::WEEK ? CarbonImmutable::today()->subWeek() : CarbonImmutable::today()->subMonth();
    }

    /** Počet týždňov týždenného úseku (6M, 1R). */
    public static function weeks(int $range): int
    {
        return $range === 6 ? 26 : 52;
    }
}
