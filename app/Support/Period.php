<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * Rozsah obdobia zo query parametrov — zdieľané prehľadom aj Analýzami.
 *  ?period=all|30d|month|year|custom  &ref=2026-05 (mesiac) / 2026 (rok)  &from=&to=
 */
class Period
{
    /** Do tohto dňa v mesiaci ukazuje prehľad uzavretý minulý mesiac (aktuálny je ešte skoro prázdny). */
    public const SETTLED_UNTIL_DAY = 7;

    public function __construct(
        public string $key,
        public ?CarbonImmutable $from,
        public ?CarbonImmutable $to,
        public string $label,
        public ?string $ref = null,
        // mesiac bez ručne zvoleného ref („Mesiac" v prepínači / predvolené)
        public bool $auto = false,
    ) {}

    /**
     * Obdobie je globálne: ak prídu parametre (z prepínača), zapamätajú sa do
     * session a použijú sa na každej stránke, kým ich nezmeníš.
     */
    public static function fromRequest(Request $request): self
    {
        $default = ['period' => 'month', 'ref' => null, 'from' => null, 'to' => null];

        if ($request->filled('period')) {
            $data = self::clean([
                'period' => $request->query('period'),
                'ref' => $request->query('ref'),
                'from' => $request->query('from'),
                'to' => $request->query('to'),
            ]);
            // neplatné parametre sa ignorujú — do session sa nedostanú (inak by stránky padali, kým sa nezmenia)
            // hľadanie v celej histórii je jednorazové, ostatným stránkam obdobie nemení
            if ($data !== null && ! $request->filled('q')) {
                $request->session()->put('gros_period', $data);
            }
        }

        $data ??= self::clean($request->session()->get('gros_period', $default)) ?? $default;

        return self::resolve($data['period'], $data['ref'], $data['from'], $data['to']);
    }

    /**
     * Overí parametre obdobia; null, keď sú neplatné.
     *
     * @return array{period: string, ref: ?string, from: ?string, to: ?string}|null
     */
    protected static function clean(mixed $data): ?array
    {
        if (! is_array($data)) {
            return null;
        }

        $period = $data['period'] ?? 'month';
        $ref = $data['ref'] ?? null;
        $from = $data['from'] ?? null;
        $to = $data['to'] ?? null;

        if (! in_array($period, ['all', '30d', 'month', 'year', 'custom'], true)) {
            return null;
        }
        $ref = $ref === '' ? null : $ref;
        if ($ref !== null && ! (is_string($ref) && preg_match('/^\d{4}(-(0[1-9]|1[0-2]))?$/', $ref))) {
            return null;
        }
        foreach ([$from, $to] as $date) {
            if ($date !== null && $date !== '' && ! (is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && strtotime($date) !== false)) {
                return null;
            }
        }

        return ['period' => $period, 'ref' => $ref, 'from' => $from ?: null, 'to' => $to ?: null];
    }

    protected static function resolve(string $key, ?string $ref, ?string $from, ?string $to): self
    {
        $today = CarbonImmutable::today();

        return match ($key) {
            'all' => new self('all', null, null, __('gros.period.all')),
            '30d' => new self('30d', $today->subDays(30), $today, __('gros.period.30d')),
            'year' => (function () use ($ref, $today) {
                $y = (int) ($ref ?: $today->year);
                $d = CarbonImmutable::create($y, 1, 1);

                return new self('year', $d->startOfYear(), $d->endOfYear(), (string) $y, (string) $y);
            })(),
            'custom' => (function () use ($from, $to) {
                $f = $from ? CarbonImmutable::parse($from) : null;
                $t = $to ? CarbonImmutable::parse($to) : null;
                $label = ($f?->format('d.m.Y') ?? '…').' – '.($t?->format('d.m.Y') ?? '…');

                return new self('custom', $f, $t, $label);
            })(),
            default => (function () use ($ref, $today) {
                $d = $ref ? CarbonImmutable::parse($ref.'-01') : $today->startOfMonth();

                return new self('month', $d->startOfMonth(), $d->endOfMonth(), self::monthLabel($d), $d->format('Y-m'), $ref === null);
            })(),
        };
    }

    /** Predchádzajúce obdobie rovnakej dĺžky (na porovnanie ▲/▼). Null pre 'all' a neúplný custom. */
    public function previous(): ?self
    {
        if (! $this->from || ! $this->to) {
            return null;
        }

        if ($this->key === 'month') {
            $m = $this->from->subMonthsNoOverflow(1);

            return new self('month', $m->startOfMonth(), $m->endOfMonth(), self::monthLabel($m), $m->format('Y-m'));
        }

        if ($this->key === 'year') {
            $y = $this->from->subYear();

            return new self('year', $y->startOfYear(), $y->endOfYear(), (string) $y->year, (string) $y->year);
        }

        $days = $this->from->diffInDays($this->to);
        $to = $this->from->subDay();
        $from = $to->subDays($days);

        return new self($this->key, $from, $to, $from->format('d.m.Y').' – '.$to->format('d.m.Y'));
    }

    /**
     * Pre prehľad: začiatkom mesiaca (do SETTLED_UNTIL_DAY) namiesto takmer
     * prázdneho aktuálneho mesiaca celý minulý. Len keď mesiac nebol zvolený ručne.
     */
    public function settled(): self
    {
        $today = CarbonImmutable::today();
        if ($this->key !== 'month' || ! $this->auto || $today->day > self::SETTLED_UNTIL_DAY) {
            return $this;
        }

        $m = $today->subMonthNoOverflow()->startOfMonth();

        return new self('month', $m, $m->endOfMonth(), self::monthLabel($m), $m->format('Y-m'), true);
    }

    /**
     * Obdobie na porovnanie ▲/▼. Rozbehnutý mesiac sa porovná len s rovnakými
     * dňami minulého mesiaca (1.–3. nov vs 1.–3. okt), inak ako previous().
     */
    public function comparable(): ?self
    {
        $prev = $this->previous();
        if (! $prev || $this->key !== 'month' || ! $this->running()) {
            return $prev;
        }

        $cut = $this->sameDaysOf($prev);
        $cut->label .= ' (1.–'.$cut->to->day.'.)';

        return $cut;
    }

    /** Dnešok je v období, takže jeho súčty ešte nie sú konečné. */
    public function running(): bool
    {
        $today = CarbonImmutable::today();

        return $this->from && $this->to && $today->betweenIncluded($this->from, $this->to);
    }

    /** Bežiace obdobie od začiatku po dnešok — bez platieb zapísaných dopredu. */
    public function soFar(): self
    {
        return $this->running() ? new self($this->key, $this->from, CarbonImmutable::today(), $this->label, $this->ref) : $this;
    }

    /**
     * Zo skoršieho obdobia len tie dni, ktoré z tohto už prešli: 26. decembra
     * z novembra 1.–26., z roka 2025 po 26. december.
     */
    public function sameDaysOf(self $earlier): self
    {
        if (! $this->running() || ! $earlier->from || ! $earlier->to) {
            return $earlier;
        }

        $today = CarbonImmutable::today();
        $to = $this->key === 'year'
            ? $today->subYearsNoOverflow($this->from->year - $earlier->from->year)
            : $earlier->from->addDays((int) $this->from->diffInDays($today));

        return new self($earlier->key, $earlier->from, $to->min($earlier->to), $earlier->label, $earlier->ref);
    }

    /** Aplikuje rozsah na query (stĺpec date). */
    public function apply($query, string $column = 'date')
    {
        if ($this->from) {
            $query->where($column, '>=', $this->from->toDateString());
        }
        if ($this->to) {
            $query->where($column, '<=', $this->to->toDateString());
        }

        return $query;
    }

    public static function monthLabel(CarbonImmutable $d): string
    {
        // podľa jazyka (web po slovensky, appka podľa zariadenia)
        return __('gros.months')[$d->month].' '.$d->year;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'ref' => $this->ref,
            'from' => $this->from?->toDateString(),
            'to' => $this->to?->toDateString(),
            'label' => $this->label,
            'auto' => $this->auto,
        ];
    }
}
