<?php

namespace App\Services\Assistant;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Filter, zoskupenie a agregácia nad plochými riadkami — malý dotazovací
 * jazyk, ktorým si asistent ťahá čísla. Dotaz píše model, preto sa všetko
 * overuje a chyba sa vracia ako text, z ktorého sa model vie opraviť.
 */
class DataQuery
{
    public const OPS = ['eq', 'neq', 'contains', 'in', 'gt', 'gte', 'lt', 'lte'];

    public const FUNCTIONS = ['sum', 'avg', 'min', 'max', 'count', 'count_distinct'];

    protected const MAX_ROWS = 100;

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  list<string>  $fields  polia, ktoré dataset má
     * @param  array<string, mixed>  $spec
     * @return array<string, mixed>
     */
    public function run(Collection $rows, array $fields, array $spec): array
    {
        $check = function (mixed $field) use ($fields): string {
            if (! is_string($field) || ! in_array($field, $fields, true)) {
                throw new InvalidArgumentException('Neznáme pole „'.(is_scalar($field) ? $field : '?').'". Dostupné polia: '.implode(', ', $fields).'.');
            }

            return $field;
        };

        foreach ((array) ($spec['filters'] ?? []) as $filter) {
            $field = $check($filter['field'] ?? null);
            $op = $filter['op'] ?? 'eq';
            if (! in_array($op, self::OPS, true)) {
                throw new InvalidArgumentException("Neznámy operátor „{$op}\". Dostupné: ".implode(', ', self::OPS).'.');
            }
            $value = $filter['value'] ?? null;
            $rows = $rows->filter(fn (array $r) => $this->matches($r[$field] ?? null, $op, $value));
        }
        $rows = $rows->values();
        $matched = $rows->count();

        $groupBy = array_map($check, array_values((array) ($spec['group_by'] ?? [])));
        $aggregates = [];
        foreach ((array) ($spec['aggregates'] ?? []) as $a) {
            $fn = $a['fn'] ?? null;
            if (! in_array($fn, self::FUNCTIONS, true)) {
                throw new InvalidArgumentException('Neznáma funkcia „'.(is_scalar($fn) ? $fn : '?').'". Dostupné: '.implode(', ', self::FUNCTIONS).'.');
            }
            $field = $fn === 'count' ? null : $check($a['field'] ?? null);
            $aggregates[$fn === 'count' ? 'count' : "{$fn}_{$field}"] = [$fn, $field];
        }

        if ($groupBy || $aggregates) {
            $aggregates = $aggregates ?: ['count' => ['count', null]];
            $out = $rows
                ->groupBy(fn (array $r) => json_encode(array_map(fn (string $f) => $r[$f] ?? null, $groupBy)))
                ->map(function (Collection $group) use ($groupBy, $aggregates) {
                    $row = [];
                    foreach ($groupBy as $f) {
                        $row[$f] = $group->first()[$f] ?? null;
                    }
                    foreach ($aggregates as $name => [$fn, $field]) {
                        $row[$name] = $this->aggregate($group, $fn, $field);
                    }

                    return $row;
                })
                ->values();
            $columns = [...$groupBy, ...array_keys($aggregates)];
        } else {
            $select = array_map($check, array_values((array) ($spec['fields'] ?? [])));
            $out = $select ? $rows->map(fn (array $r) => array_intersect_key($r, array_flip($select))) : $rows;
            $columns = $select ?: $fields;
        }

        $sort = [];
        foreach ((array) ($spec['sort'] ?? []) as $s) {
            $by = $s['by'] ?? null;
            if (! is_string($by) || ! in_array($by, $columns, true)) {
                throw new InvalidArgumentException('Radiť sa dá len podľa stĺpcov výsledku: '.implode(', ', $columns).'.');
            }
            $sort[] = [$by, ($s['dir'] ?? 'desc') === 'asc' ? 'asc' : 'desc'];
        }
        if ($sort) {
            $out = $out->sortBy($sort)->values();
        }

        $limit = max(1, min(self::MAX_ROWS, (int) ($spec['limit'] ?? 30)));

        return [
            'matched_rows' => $matched,
            'returned' => min($limit, $out->count()),
            'total_result_rows' => $out->count(),
            'rows' => $out->take($limit)->values()->all(),
        ];
    }

    protected function matches(mixed $actual, string $op, mixed $value): bool
    {
        if ($op === 'in') {
            return collect((array) $value)->contains(fn ($v) => $this->compare($actual, $v) === 0);
        }
        if ($op === 'contains') {
            // zoznam slov = stačí jedno z nich; tá istá vec má na bločkoch rôzne mená
            $words = array_map(fn ($v) => $this->fold((string) $v), array_filter((array) $value, 'is_scalar'));

            return $actual !== null && Str::contains($this->fold((string) $actual), $words);
        }
        if ($actual === null) {
            // prázdna hodnota sa rovná len prázdnej a nie je väčšia ani menšia než čokoľvek
            return match ($op) {
                'eq' => $value === null,
                'neq' => $value !== null,
                default => false,
            };
        }

        $cmp = $this->compare($actual, $value);

        return match ($op) {
            'eq' => $cmp === 0,
            'neq' => $cmp !== 0,
            'gt' => $cmp > 0,
            'gte' => $cmp >= 0,
            'lt' => $cmp < 0,
            'lte' => $cmp <= 0,
        };
    }

    protected function compare(mixed $a, mixed $b): int
    {
        if (is_bool($a) || is_bool($b)) {
            return (int) filter_var($a, FILTER_VALIDATE_BOOLEAN) <=> (int) filter_var($b, FILTER_VALIDATE_BOOLEAN);
        }
        if (is_numeric($a) && is_numeric($b)) {
            return (float) $a <=> (float) $b;
        }

        return $this->fold(is_scalar($a) ? (string) $a : '') <=> $this->fold(is_scalar($b) ? (string) $b : '');
    }

    /** @param  Collection<int, array<string, mixed>>  $group */
    protected function aggregate(Collection $group, string $fn, ?string $field): int|float|string|null
    {
        if ($fn === 'count') {
            return $group->count();
        }
        $values = $group->pluck($field)->filter(fn ($v) => $v !== null);
        if ($fn === 'count_distinct') {
            return $values->unique()->count();
        }
        if ($values->isEmpty()) {
            return null;
        }
        if ($fn === 'min' || $fn === 'max') {
            $v = $fn === 'min' ? $values->min() : $values->max();

            return is_numeric($v) ? round((float) $v, 3) : $v;
        }
        $numbers = $values->filter(fn ($v) => is_numeric($v))->map(fn ($v) => (float) $v);
        if ($numbers->isEmpty()) {
            return null;
        }

        return round($fn === 'sum' ? $numbers->sum() : $numbers->avg(), 3);
    }

    /** Bez diakritiky a veľkých písmen — „kava" nájde „Káva". */
    protected function fold(string $text): string
    {
        return Str::lower(Str::ascii(trim($text)));
    }
}
