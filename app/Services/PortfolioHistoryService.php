<?php

namespace App\Services;

use App\Models\Investment;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Rekonštruuje hodnotu portfólia po mesiacoch (alebo týždňoch) z jednotlivých
 * nákupov/predajov (lots) + historických cien (Yahoo, USD→EUR cez Frankfurter).
 * Výsledok je cache-ovaný (invaliduje sa pri zmene lots).
 */
class PortfolioHistoryService
{
    /** Mesačná séria; s $from až od toho mesiaca (inak od prvého nákupu). */
    public function monthlySeries(User $user, ?CarbonImmutable $from = null): array
    {
        return $this->series($user, 'month', $from);
    }

    /**
     * Týždenná séria od $from (najskôr od prvého nákupu). Bod = koniec týždňa
     * (nedeľa), `date` je jeho kľúč.
     */
    public function weeklySeries(User $user, CarbonImmutable $from): array
    {
        return $this->series($user, 'week', $from);
    }

    /** Denná séria od $from (najskôr od prvého nákupu), `date` je kľúč dňa. */
    public function dailySeries(User $user, CarbonImmutable $from): array
    {
        return $this->series($user, 'day', $from);
    }

    /** Séria jednej pozície ('day' | 'week' | 'month'), rovnaký tvar ako celé portfólio. */
    public function investmentSeries(Investment $investment, string $unit, ?CarbonImmutable $from = null): array
    {
        return $this->series($investment->user, $unit, $from, $investment->id);
    }

    protected function series(User $user, string $unit, ?CarbonImmutable $from = null, ?int $investmentId = null): array
    {
        $holdings = $user->investments()->with('lots')
            ->when($investmentId, fn ($q) => $q->whereKey($investmentId))
            ->get()
            ->filter(fn ($i) => $i->lots->isNotEmpty());

        if ($holdings->isEmpty()) {
            return [
                'series' => [],
                'current' => ['value' => 0, 'invested' => 0, 'gain' => 0, 'pct' => 0],
                'breakdown' => ['bought' => 0, 'price' => 0, 'holdings' => []],
            ];
        }

        $sig = md5($holdings->pluck('lots')->flatten()->map(fn ($l) => "{$l->id}:{$l->type}:{$l->units}:{$l->price}:{$l->date}")->implode('|')
            .'|'.$holdings->map(fn ($i) => $i->id.$i->current_price)->implode(',')
            .'|'.CarbonImmutable::today()->format('Y-m-d').'|'.$unit.'|'.$from?->toDateString().'|v2');

        $scope = $investmentId ? "{$user->id}:inv{$investmentId}" : $user->id;

        return Cache::remember("portfolio_history:{$scope}:$sig", now()->addHours(6), fn () => $this->build($holdings, $unit, $from));
    }

    /** Kľúč obdobia, do ktorého dátum patrí: Y-m pre mesiac, nedeľa (Y-m-d) pre týždeň, Y-m-d pre deň. */
    protected function bucketKey(CarbonImmutable $d, string $unit): string
    {
        return match ($unit) {
            'week' => $d->startOfWeek(CarbonInterface::MONDAY)->addDays(6)->toDateString(),
            'day' => $d->toDateString(),
            default => $d->format('Y-m'),
        };
    }

    /** @param Collection<int, Investment> $holdings */
    protected function build($holdings, string $unit = 'month', ?CarbonImmutable $from = null): array
    {
        $firstLot = CarbonImmutable::parse($holdings->pluck('lots')->flatten()->min('date'));
        $start = $from && $from->gt($firstLot) ? $from : $firstLot;
        $start = match ($unit) {
            'week' => $start->startOfWeek(CarbonInterface::MONDAY),
            'day' => $start->startOfDay(),
            default => $start->startOfMonth(),
        };
        $today = CarbonImmutable::today();
        $currentKey = $this->bucketKey($today, $unit);

        // obdobia v rozsahu: kľúč → koniec obdobia
        $buckets = [];
        for ($d = $start; $d <= $today; $d = match ($unit) {
            'week' => $d->addWeek(),
            'day' => $d->addDay(),
            default => $d->addMonth(),
        }) {
            $buckets[$this->bucketKey($d, $unit)] = match ($unit) {
                'week' => $d->addDays(6)->endOfDay(),
                'day' => $d->endOfDay(),
                default => $d->endOfMonth(),
            };
        }

        // ceny za kus (EUR) po obdobiach pre každú pozíciu
        $priceMaps = [];
        $needFx = [];
        $native = [];
        foreach ($holdings as $inv) {
            [$map, $currency] = $this->yahooHistory($inv, $start, $unit);
            $native[$inv->id] = ['map' => $map, 'currency' => $currency];
            if ($currency && $currency !== 'EUR') {
                $needFx[$currency] = true;
            }
        }

        // FX časové rady (EUR → mena) po obdobiach
        $fx = [];
        foreach (array_keys($needFx) as $cur) {
            $fx[$cur] = $this->fxHistory($cur, $start, $unit);
        }

        // prepočet na EUR + carry-forward, aktuálne obdobie = živá cena
        foreach ($holdings as $inv) {
            $n = $native[$inv->id];
            $eur = [];
            $lastRate = null;
            foreach (array_keys($buckets) as $key) {
                $close = $n['map'][$key] ?? null;
                if ($close === null) {
                    continue;
                }
                if ($n['currency'] && $n['currency'] !== 'EUR') {
                    $lastRate = $fx[$n['currency']][$key] ?? $lastRate;
                    if ($lastRate) {
                        $eur[$key] = $close / $lastRate;
                    }
                } else {
                    $eur[$key] = $close;
                }
            }
            $eur[$currentKey] = (float) $inv->current_price; // najnovší bod = živá cena
            $priceMaps[$inv->id] = $eur;
        }

        // čisté nákupy (nákupy − predaje) po pozíciách a obdobiach
        $bought = [];
        foreach ($holdings as $inv) {
            foreach ($inv->lots as $lot) {
                $key = $this->bucketKey(CarbonImmutable::parse($lot->date), $unit);
                if (isset($buckets[$key])) {
                    $bought[$inv->id][$key] = ($bought[$inv->id][$key] ?? 0.0)
                        + ($lot->type === 'buy' ? 1 : -1) * (float) $lot->units * (float) $lot->price;
                }
            }
        }

        // séria: hodnota + vklad po obdobiach
        $series = [];
        $lastPrice = [];
        $holdingValue = [];
        foreach ($buckets as $key => $bucketEnd) {
            $value = 0.0;
            $invested = 0.0;
            foreach ($holdings as $inv) {
                [$units, $avg] = $this->positionAt($inv, $bucketEnd);
                if ($units <= 1e-9) {
                    $holdingValue[$inv->id][$key] = 0.0;

                    continue;
                }
                $price = $priceMaps[$inv->id][$key] ?? ($lastPrice[$inv->id] ?? (float) $inv->current_price);
                $lastPrice[$inv->id] = $price;
                $value += $units * $price;
                $invested += $units * $avg;
                $holdingValue[$inv->id][$key] = $units * $price;
            }
            $series[] = [
                $unit === 'month' ? 'ym' : 'date' => $key,
                'label' => $unit === 'month' ? $this->label($key) : CarbonImmutable::parse($key)->format('j. n.'),
                'value' => round($value, 2),
                'invested' => round($invested, 2),
                // čisté nákupy v období → zmena ceny = zmena hodnoty − nákupy
                'bought' => round(array_sum(array_map(fn ($b) => $b[$key] ?? 0.0, $bought)), 2),
            ];
        }

        $last = end($series) ?: ['value' => 0, 'invested' => 0];

        return [
            'series' => $series,
            'current' => [
                'value' => $last['value'],
                'invested' => $last['invested'],
                'gain' => round($last['value'] - $last['invested'], 2),
                'pct' => $last['invested'] > 0 ? round(($last['value'] - $last['invested']) / $last['invested'] * 100, 1) : 0,
            ],
            'breakdown' => $this->breakdown($holdings, array_keys($buckets), $holdingValue, $bought),
        ];
    }

    /**
     * Z čoho je zmena hodnoty od prvého po posledný bod: po pozíciách čisté
     * nákupy a zmena ceny (zmena hodnoty − nákupy). Nákupy v prvom období sú
     * už v počiatočnej hodnote, preto sa nerátajú.
     *
     * @param  Collection<int, Investment>  $holdings
     * @param  array<int, string>  $keys
     * @param  array<int, array<string, float>>  $holdingValue
     * @param  array<int, array<string, float>>  $bought
     */
    protected function breakdown($holdings, array $keys, array $holdingValue, array $bought): array
    {
        $first = $keys[0];
        $last = end($keys);
        $rest = array_slice($keys, 1);

        $rows = $holdings->map(function (Investment $inv) use ($first, $last, $rest, $holdingValue, $bought) {
            $b = array_sum(array_map(fn ($k) => $bought[$inv->id][$k] ?? 0.0, $rest));
            $change = ($holdingValue[$inv->id][$last] ?? 0.0) - ($holdingValue[$inv->id][$first] ?? 0.0);

            return [
                'ticker' => $inv->ticker,
                'name' => $inv->name,
                'color' => $inv->color,
                'bought' => round($b, 2),
                'price' => round($change - $b, 2),
            ];
        })->filter(fn ($r) => abs($r['bought']) >= 0.5 || abs($r['price']) >= 0.5)
            ->sortByDesc(fn ($r) => abs($r['price']))
            ->values();

        return [
            'bought' => round($rows->sum('bought'), 2),
            'price' => round($rows->sum('price'), 2),
            'holdings' => $rows->all(),
        ];
    }

    /** Units + priemerná cena pozície k dátumu (average-cost). */
    public function positionAt(Investment $inv, CarbonImmutable $date): array
    {
        $units = 0.0;
        $avg = 0.0;
        foreach ($inv->lots as $lot) {
            if ($lot->date->gt($date)) {
                continue;
            }
            $u = (float) $lot->units;
            $p = (float) $lot->price;
            if ($lot->type === 'buy') {
                $nu = $units + $u;
                $avg = $nu > 0 ? ($units * $avg + $u * $p) / $nu : 0;
                $units = $nu;
            } else {
                $units = max(0, $units - $u);
            }
        }

        return [$units, $avg];
    }

    /**
     * Uzatváracie ceny z Yahoo po obdobiach (posledná známa v období).
     *
     * @return array{0: array<string,float>, 1: ?string} kľúč obdobia → close, mena
     */
    protected function yahooHistory(Investment $inv, CarbonImmutable $start, string $unit): array
    {
        $symbol = $inv->quote_source === 'yahoo' && $inv->quote_symbol
            ? $inv->quote_symbol
            : ($inv->kind === 'crypto' ? strtoupper($inv->ticker).'-EUR' : null);

        if (! $symbol) {
            return [[], 'EUR'];
        }

        try {
            // Yahoo začína intervaly dňom z period1 → poludnie UTC je ten istý deň na každej burze
            $res = Http::timeout(20)->withHeaders(['User-Agent' => 'Mozilla/5.0'])
                ->get('https://query1.finance.yahoo.com/v8/finance/chart/'.urlencode($symbol), [
                    'period1' => $start->setTime(12, 0)->timestamp,
                    'period2' => CarbonImmutable::today()->addDay()->timestamp,
                    'interval' => ['week' => '1wk', 'day' => '1d'][$unit] ?? '1mo',
                ]);
            if (! $res->ok()) {
                return [[], 'EUR'];
            }
            $r = data_get($res->json(), 'chart.result.0');
            $ts = data_get($r, 'timestamp', []);
            $cl = data_get($r, 'indicators.quote.0.close', []);
            // časové značky sú polnoc v čase burzy (napr. 1. 1. 00:00 Berlín = 31. 12. 23:00 UTC)
            $tz = data_get($r, 'meta.exchangeTimezoneName') ?: 'UTC';
            $map = [];
            foreach ($ts as $i => $t) {
                $c = $cl[$i] ?? null;
                if ($c !== null) {
                    $map[$this->bucketKey(CarbonImmutable::createFromTimestamp($t, $tz), $unit)] = (float) $c;
                }
            }

            return [$map, data_get($r, 'meta.currency', 'EUR')];
        } catch (\Throwable) {
            return [[], 'EUR'];
        }
    }

    /** EUR→mena kurz po obdobiach (posledný deň obdobia). */
    protected function fxHistory(string $currency, CarbonImmutable $start, string $unit): array
    {
        try {
            $res = Http::timeout(20)->get(
                'https://api.frankfurter.dev/v1/'.$start->format('Y-m-d').'..'.CarbonImmutable::today()->format('Y-m-d'),
                ['base' => 'EUR', 'symbols' => $currency]
            );
            $rates = data_get($res->json(), 'rates', []);
            $byBucket = [];
            foreach ($rates as $date => $vals) {
                // posledný záznam obdobia prepíše
                $byBucket[$this->bucketKey(CarbonImmutable::parse($date), $unit)] = (float) ($vals[$currency] ?? 0);
            }

            return $byBucket;
        } catch (\Throwable) {
            return [];
        }
    }

    public function label(string $ym): string
    {
        [$y, $m] = explode('-', $ym);
        $short = ['', 'Jan', 'Feb', 'Mar', 'Apr', 'Máj', 'Jún', 'Júl', 'Aug', 'Sep', 'Okt', 'Nov', 'Dec'];

        return $short[(int) $m].' '.substr($y, 2);
    }
}
