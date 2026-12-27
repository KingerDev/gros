<?php

namespace App\Services;

use App\Models\Transaction;
use App\Models\User;
use App\Support\Period;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * „Na čo sa pozrieť" na prehľade: len to, čo človek asi nevie a vie s tým niečo
 * urobiť. Keď nič také nie je, vráti prázdne pole a karta sa neukáže.
 *
 * Jeden nákup sa zámerne neporovnáva s kategóriou — prilba za 268 € nie je
 * „27-násobok bežnej sumy", len preto, že v Nákupoch sú inak drobnosti.
 * Porovnáva sa vždy rovnaké s rovnakým: účet s tým, čo z neho odíde, kategória
 * s jej vlastnými rovnakými dňami a pravidelná platba sama so sebou.
 *
 * Von idú čísla, vety skladá frontend — inak by ich súkromný režim neskryl.
 */
class AttentionService
{
    /** Ďalej dopredu už by varovanie strašilo pred platbou, na ktorú medzitým príde výplata. */
    protected const SHORT_DAYS = 14;

    /** Z koľkých mesiacov je „zvyčajne" a koľko ich treba, aby to niečo znamenalo. */
    protected const PACE_MONTHS = 6;

    protected const PACE_MIN_MONTHS = 3;

    protected const PACE_FACTOR = 1.3;

    protected const PACE_MIN_DIFF = 30.0;

    /** Menej nákupov nie je tempo, ale pár rozhodnutí, o ktorých človek vie. */
    protected const PACE_MIN_COUNT = 3;

    protected const PACE_LIMIT = 2;

    /** Rozostup dvoch platieb v dňoch, pri ktorom ide o mesačnú platbu (víkend ju posunie o pár dní). */
    protected const MIN_GAP = 25;

    protected const MAX_GAP = 35;

    public function __construct(
        protected ExpenseClassifier $classifier,
        protected CategorySuggester $suggester,
    ) {}

    /**
     * Zoradené podľa toho, čo súri. `key` je stály, kým trvá tá istá vec —
     * podľa neho si prehľad pamätá, čo si používateľ skryl.
     *
     * @return list<array<string, mixed>>
     */
    public function forUser(User $user): array
    {
        $today = CarbonImmutable::today();
        $rows = $this->expenses($user, $today);
        $runs = $this->monthlyRuns($rows, $today);
        $raised = $this->raisedPrices($runs);

        return [
            ...$this->shortfalls($user, $today),
            ...$this->pace($rows, $today),
            ...array_values($raised),
            ...$this->untracked($user, $runs->diffKeys($raised), $today),
        ];
    }

    /**
     * Výdavky, o ktorých sa rozhoduje: bez udalostí, vkladov do portfólia
     * a platieb, ktoré účtuje appka sama (splátky, predplatné).
     *
     * @return Collection<int, Transaction>
     */
    protected function expenses(User $user, CarbonImmutable $today): Collection
    {
        $query = $this->classifier->excludeSavings($user->transactions()->analyzed()->routine()->where('type', 'expense'), $user);

        return $this->classifier->excludeLoanPayments($query, $user)
            ->where(fn ($q) => $q->whereNull('source')->orWhere('source', '!=', 'subscription'))
            ->whereDate('date', '>=', $today->startOfMonth()->subMonths(12)->toDateString())
            ->whereDate('date', '<=', $today->toDateString())
            ->with('category:id,name')
            ->orderBy('date')
            ->orderBy('id')
            ->get(['id', 'split_id', 'category_id', 'account_id', 'date', 'note', 'amount', 'refunded_amount'])
            ->filter(fn (Transaction $t) => $t->net_amount > 0)
            ->values();
    }

    /**
     * Účty, na ktorých nie je dosť na platby najbližších dní — za každý účet
     * prvá platba, na ktorú už nezostane.
     *
     * @return list<array<string, mixed>>
     */
    protected function shortfalls(User $user, CarbonImmutable $today): array
    {
        $limit = $today->addDays(self::SHORT_DAYS)->toDateString();
        $due = fn ($query) => $query->whereNotNull('account_id')->whereNotNull('next_payment')->whereDate('next_payment', '<=', $limit)->get();

        $payments = collect();
        foreach ($due($user->subscriptions()) as $s) {
            $payments->push(['key' => 'sub'.$s->id, 'account_id' => $s->account_id, 'name' => $s->name, 'date' => $s->next_payment->toDateString(), 'change' => -(float) $s->amount]);
        }
        // splátka strhnutá z výplaty z účtu neodchádza, nemá na čo chýbať
        foreach ($due($user->loans()->where('payment', '>', 0)->where('balance', '>', 0)->where('from_wage', false)) as $l) {
            // posledná splátka nepresiahne zostatok s úrokom — rovnako ako RecurringPaymentService
            $amount = min((float) $l->payment, (float) $l->balance * (1 + (float) $l->rate / 100 / 12));
            $payments->push(['key' => 'loan'.$l->id, 'account_id' => $l->account_id, 'name' => $l->name, 'date' => $l->next_payment->toDateString(), 'change' => $l->kind === 'lent' ? $amount : -$amount]);
        }

        $out = [];
        foreach ($user->accounts()->whereIn('id', $payments->pluck('account_id')->unique())->get(['id', 'name', 'balance']) as $account) {
            $left = $balance = (float) $account->balance;
            // v ten istý deň najprv to, čo príde
            foreach ($payments->where('account_id', $account->id)->sortBy([['date', 'asc'], ['change', 'desc']]) as $p) {
                $left += $p['change'];
                if ($p['change'] < 0 && round($left, 2) < 0) {
                    $out[] = [
                        'key' => "short:{$p['key']}:{$p['date']}",
                        'kind' => 'short',
                        'name' => $p['name'],
                        'date' => $p['date'],
                        'account_id' => $account->id,
                        'account' => $account->name,
                        'balance' => round($balance, 2),
                        'due' => round($balance - $left, 2),
                        'missing' => round(-$left, 2),
                    ];
                    break;
                }
            }
        }
        usort($out, fn ($a, $b) => $a['date'] <=> $b['date']);

        return $out;
    }

    /**
     * Kategórie, v ktorých sa tento mesiac míňa rýchlejšie než zvyčajne do toho
     * istého dňa. Nákup, ktorý je sám väčší než zvyčajná suma celej kategórie,
     * sa neráta: jedno veľké rozhodnutie nie je tempo.
     *
     * @param  Collection<int, Transaction>  $rows
     * @return list<array<string, mixed>>
     */
    protected function pace(Collection $rows, CarbonImmutable $today): array
    {
        // prvý týždeň ešte nie je z čoho súdiť — ako Period::settled()
        if ($today->day <= Period::SETTLED_UNTIL_DAY || $rows->isEmpty()) {
            return [];
        }

        // mesiac, v ktorom sa začalo zapisovať, býva neúplný
        $firstMonth = $rows->first()->date->format('Y-m');
        $months = collect(range(1, self::PACE_MONTHS))
            ->map(fn (int $i) => $today->startOfMonth()->subMonths($i)->format('Y-m'))
            ->filter(fn (string $ym) => $ym > $firstMonth);
        if ($months->count() < self::PACE_MIN_MONTHS) {
            return [];
        }

        $lastDay = $today->isLastOfMonth() ? 31 : $today->day;
        $thisMonth = $today->format('Y-m');

        $out = [];
        foreach ($rows->whereNotNull('category_id')->filter(fn ($t) => $t->date->day <= $lastDay)->groupBy('category_id') as $categoryId => $all) {
            $byMonth = $all->groupBy(fn ($t) => $t->date->format('Y-m'));
            $usual = $this->classifier->median($months->map(fn ($ym) => (float) ($byMonth->get($ym)?->sum('net_amount') ?? 0))->values()->all());
            if ($usual <= 0 || ! $byMonth->has($thisMonth)) {
                continue;
            }

            [$big, $rest] = $byMonth->get($thisMonth)->partition(fn ($t) => $t->net_amount > $usual);
            $spent = (float) $rest->sum('net_amount');
            if ($rest->count() < self::PACE_MIN_COUNT || $spent < $usual * self::PACE_FACTOR || $spent - $usual < self::PACE_MIN_DIFF) {
                continue;
            }

            $out[] = [
                'key' => "pace:{$categoryId}:{$thisMonth}",
                'kind' => 'pace',
                'category_id' => (int) $categoryId,
                'month' => $thisMonth,
                'day' => $today->day,
                'spent' => round($spent, 2),
                'usual' => round($usual, 2),
                // veľké nákupy, ktoré v `spent` nie sú
                'skipped' => round((float) $big->sum('net_amount'), 2),
                'top' => $rest->filter(fn ($t) => trim((string) $t->note) !== '')
                    ->groupBy(fn ($t) => trim($t->note))
                    ->map(fn ($g, $name) => ['name' => (string) $name, 'amount' => round((float) $g->sum('net_amount'), 2)])
                    ->sortByDesc('amount')->take(2)->values()->all(),
            ];
        }
        usort($out, fn ($a, $b) => $b['spent'] - $b['usual'] <=> $a['spent'] - $a['usual']);

        return array_slice($out, 0, self::PACE_LIMIT);
    }

    /**
     * Platby, ktoré chodia raz za mesiac: rad posledných platieb s mesačnými
     * rozostupmi. Obchod, kam sa chodí častejšie, rad pretrhne.
     *
     * @param  Collection<int, Transaction>  $rows
     * @return Collection<string, list<Transaction>> od najstaršej platby
     */
    protected function monthlyRuns(Collection $rows, CarbonImmutable $today): Collection
    {
        // rozdelená platba prišla raz, nie toľkokrát, koľko má častí
        return Transaction::payments($rows)->groupBy(fn (Transaction $t) => $this->identity($t))
            ->forget('')
            ->map(function (Collection $group) {
                $run = [$group->last()];
                foreach ($group->reverse()->skip(1) as $t) {
                    $gap = (int) round($t->date->diffInDays($run[0]->date));
                    if ($gap < self::MIN_GAP || $gap > self::MAX_GAP) {
                        break;
                    }
                    array_unshift($run, $t);
                }

                return $run;
            })
            ->filter(fn (array $run) => count($run) >= 3 && end($run)->date->gte($today->subDays(self::MAX_GAP)));
    }

    /** Podľa čoho je platba „tá istá": poznámka, bez nej kategória. */
    protected function identity(Transaction $t): string
    {
        if (trim((string) $t->note) === '') {
            return $t->category_id ? 'c'.$t->category_id : '';
        }
        $key = $this->suggester->key($t->note);

        return $key === '' ? '' : 'n'.$key;
    }

    /**
     * Mesačné platby, ktoré mali stálu cenu a naposledy prišla vyššia.
     *
     * @param  Collection<string, list<Transaction>>  $runs
     * @return array<string, array<string, mixed>>
     */
    protected function raisedPrices(Collection $runs): array
    {
        return $runs->map(function (array $run) {
            $last = array_pop($run);
            $before = array_map(fn ($t) => $t->net_amount, array_slice($run, -3));
            $old = end($before);
            // kolísavá faktúra (energie) nezdražela, len je zakaždým iná
            if (count($before) < 3 || max($before) - min($before) > $old * 0.01 || $last->net_amount - $old < max(1, $old * 0.03)) {
                return null;
            }

            return [
                'key' => 'price:'.$last->id,
                'kind' => 'price',
                'name' => $this->nameOf($last),
                'category_id' => $last->category_id,
                'date' => $last->date->toDateString(),
                'amount' => $last->net_amount,
                'before' => $old,
            ];
        })->filter()->all();
    }

    /**
     * Mesačné platby, ktoré nie sú v Predplatnom ani v Úveroch — plán míňania
     * sa o nich dozvie, až keď prídu.
     *
     * @param  Collection<string, list<Transaction>>  $runs
     * @return list<array<string, mixed>>
     */
    protected function untracked(User $user, Collection $runs, CarbonImmutable $today): array
    {
        if ($runs->isEmpty()) {
            return [];
        }

        $known = $user->subscriptions()->get(['name', 'amount'])
            ->concat($user->loans()->where('kind', 'owe')->get(['name', 'payment as amount']));

        $out = [];
        foreach ($runs as $identity => $run) {
            $last = end($run);
            $recent = array_map(fn ($t) => $t->net_amount, array_slice($run, -3));
            if (min($recent) < 3 || max($recent) > min($recent) * 1.1) {
                continue;
            }

            $isKnown = $known->contains(fn ($k) => abs((float) $k->amount - $last->net_amount) < 0.005
                || $this->suggester->sameName($k->name, $this->nameOf($last)));
            if ($isKnown) {
                continue;
            }

            $next = CarbonImmutable::parse($last->date);
            do {
                $next = $next->addMonthNoOverflow();
            } while ($next->lte($today));

            $out[] = [
                'key' => 'regular:'.substr(md5($identity), 0, 10),
                'kind' => 'regular',
                'name' => $this->nameOf($last),
                'amount' => $last->net_amount,
                'count' => count($run),
                'next' => $next->toDateString(),
                'category_id' => $last->category_id,
                'account_id' => $last->account_id,
            ];
        }
        usort($out, fn ($a, $b) => $b['amount'] <=> $a['amount']);

        return $out;
    }

    protected function nameOf(Transaction $t): string
    {
        return trim((string) $t->note) ?: (string) $t->category?->name;
    }
}
