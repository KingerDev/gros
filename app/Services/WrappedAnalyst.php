<?php

namespace App\Services;

use App\Models\User;
use App\Models\WrappedYear;
use App\Services\Assistant\AssistantException;
use App\Services\Assistant\StructuredClient;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Ročná analýza od Clauda: sekcie s grafmi, odporúčania a návrh merateľných
 * cieľov na ďalší rok. Model dostane len hotové čísla — grafy vykreslí
 * frontend z tých istých dát, takže si nemôže vymyslieť hodnoty.
 */
class WrappedAnalyst
{
    public const CHARTS = ['none', 'months', 'categories', 'history', 'weekday'];

    public function __construct(
        protected StructuredClient $client,
        protected WrappedService $wrapped,
    ) {}

    /** Spustí analýzu a uloží výsledok aj chybu do riadku roka. */
    public function run(WrappedYear $row): void
    {
        try {
            $analysis = $this->analyze($row->user, $row->year, $row->data);
            $row->update(['analysis' => $analysis, 'analysis_status' => 'done', 'analysis_error' => null]);
        } catch (AssistantException $e) {
            $row->update(['analysis_status' => 'failed', 'analysis_error' => $e->getMessage()]);
        } catch (Throwable $e) {
            Log::error('Wrapped: analýza spadla', ['year' => $row->year, 'error' => $e->getMessage()]);
            $row->update(['analysis_status' => 'failed', 'analysis_error' => 'Analýza spadla, skús to znova.']);
        }
    }

    /**
     * @param  array<string, mixed>  $data  WrappedService::build
     * @return array<string, mixed>
     *
     * @throws AssistantException
     */
    public function analyze(User $user, int $year, array $data): array
    {
        $raw = $this->client->json(
            config('assistant.wrapped_model'),
            config('assistant.wrapped_effort'),
            $this->system(),
            "Podklady (JSON):\n".json_encode($this->context($user, $year, $data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $this->schema(),
        );

        return $this->normalize($user, $raw) + ['model' => config('assistant.wrapped_model'), 'generatedAt' => now()->toIso8601String()];
    }

    /** @return array<string, mixed> */
    protected function context(User $user, int $year, array $data): array
    {
        $compact = $data;
        unset($compact['generatedAt']);
        $years = $this->wrapped->availableYears($user);

        return [
            'dnes' => now()->toDateString(),
            'analyzovanyRok' => $year,
            'cieleSaNastavujuNaRok' => $year + 1,
            'rok' => $compact,
            'vydavkyPoKategoriachAMesiacoch' => $this->wrapped->categoryMonths($user, $year),
            'vsetkyRoky' => $this->wrapped->history($user, array_values(array_filter($years, fn ($y) => $y <= $year))),
            'predsavzatiaNaTentoRok' => $data['resolutions'] ?? [],
            'sporiaceCiele' => $user->goals()->get(['name', 'target_amount', 'saved_amount', 'deadline'])->toArray(),
            'uvery' => $user->loans()->get()->map(fn ($l) => [
                'nazov' => $l->name,
                'druh' => $l->kind === 'owe' ? 'dlžím' : 'požičal som',
                'zostatok' => (float) $l->balance,
                'istina' => (float) $l->principal,
                'splatka' => (float) $l->payment,
                'urok' => (float) $l->rate,
            ])->all(),
            'kategorieVydavkov' => $user->categories()->where('type', 'expense')->get(['id', 'name'])->toArray(),
            'typyCielov' => collect(WrappedResolutions::TYPES)->map(fn ($t, $k) => $t['label'].' ('.$t['unit'].', '.($t['dir'] === 'min' ? 'treba dosiahnuť aspoň' : 'neprekročiť').')')->all(),
        ];
    }

    protected function system(): string
    {
        return <<<'TXT'
            Si osobný finančný analytik v appke Groš. Raz za rok píšeš podrobnú analýzu roka používateľa (ako Spotify Wrapped, ale do hĺbky).
            Používateľ je študent s brigádou, investuje do ETF. Analýza je pre neho, nie pre banku: tykaj, buď priamy, konkrétny a ľudský, kľudne s ľahkým humorom.

            Ako pracovať:
            - Najprv si dôkladne prejdi všetky podklady: celý rok, mesiace, kategórie po mesiacoch, medziročné porovnanie, všetky predošlé roky, investície, imanie a úvery, predplatné, bločky, udalosti, sporiace ciele a minuloročné predsavzatia.
            - Hľadaj vzorce, nie len súčty: sezónnosť, mesiace, ktoré sa vymykajú, kategórie, ktoré rastú rok po roku, dopad nového úveru na imanie, pomer investícií k príjmu, čo sa zlepšilo a čo zhoršilo.
            - Používaj len čísla z podkladov. Môžeš ich porovnávať, sčítať či počítať podiely, ale nič si nevymýšľaj. Ak niečo z dát nevyplýva, nepíš to. Sumy píš ako „1 234 €".
            - Ak je rok ešte rozbehnutý (rok.partial = true), povedz, že čísla sú predbežné.

            Výstup (po slovensky, bez markdownu, odseky oddeľuj prázdnym riadkom):
            - headline: jedna výstižná veta o roku.
            - summary: 2–3 odseky — celkový obraz roka.
            - sections: 4–7 tematických sekcií (napr. príjmy a sporenie, kde idú peniaze, mesiace a sezónnosť, investície a majetok, dlh, porovnanie s minulými rokmi, zvyky). Každá má 1–3 odseky s konkrétnymi číslami. Ku každej vyber graf, ktorý ju najlepšie dokladá: months (príjmy a výdavky po mesiacoch), categories (top kategórie a minulý rok), history (rok po roku), weekday (výdavky podľa dňa v týždni), alebo none. tone: good / warn / neutral.
            - recommendations: 3–6 konkrétnych odporúčaní na ďalší rok, každé naviazané na dáta (žiadne všeobecné „sprav si rozpočet"). impact: odhad prínosu v číslach, ak sa dá (napr. „asi 600 € ročne"), inak prázdny reťazec.
            - goals: 3–5 merateľných cieľov na ďalší rok z povolených typov (typyCielov). Ciele musia byť realistické vzhľadom na tohtoročné čísla — o kúsok lepšie, nie sci-fi. Pri category_max vyplň categoryId z kategorieVydavkov, pri ostatných daj categoryId 0. reason: jedna veta, prečo práve tento cieľ a ako ho dosiahnuť.
            - resolutionsReview: ak boli na tento rok predsavzatia, zhodnoť, ako dopadli (1 odsek). Inak prázdny reťazec.
            TXT;
    }

    /** @return array<string, mixed> */
    protected function schema(): array
    {
        $str = ['type' => 'string'];
        $obj = fn (array $props) => [
            'type' => 'object',
            'properties' => $props,
            'required' => array_keys($props),
            'additionalProperties' => false,
        ];

        return $obj([
            'headline' => $str,
            'summary' => $str,
            'sections' => ['type' => 'array', 'items' => $obj([
                'title' => $str,
                'body' => $str,
                'tone' => ['type' => 'string', 'enum' => ['good', 'warn', 'neutral']],
                'chart' => ['type' => 'string', 'enum' => self::CHARTS],
            ])],
            'recommendations' => ['type' => 'array', 'items' => $obj([
                'title' => $str,
                'body' => $str,
                'impact' => $str,
            ])],
            'goals' => ['type' => 'array', 'items' => $obj([
                'type' => ['type' => 'string', 'enum' => array_keys(WrappedResolutions::TYPES)],
                'target' => ['type' => 'number'],
                'categoryId' => ['type' => 'integer'],
                'reason' => $str,
            ])],
            'resolutionsReview' => $str,
        ]);
    }

    /**
     * Odpoveď modelu do bezpečného tvaru: neznáme typy a cudzie kategórie preč.
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    protected function normalize(User $user, array $raw): array
    {
        $cats = $user->categories()->where('type', 'expense')->pluck('name', 'id');
        $text = fn ($v, int $max = 6000) => mb_substr(trim((string) $v), 0, $max);
        $list = fn ($v) => is_array($v) ? array_values(array_filter($v, 'is_array')) : [];

        $goals = collect($list($raw['goals'] ?? []))
            ->filter(fn ($g) => isset(WrappedResolutions::TYPES[$g['type'] ?? '']) && (float) ($g['target'] ?? 0) > 0)
            ->filter(fn ($g) => $g['type'] !== 'category_max' || $cats->has((int) ($g['categoryId'] ?? 0)))
            ->map(function ($g) use ($cats, $text) {
                $categoryId = $g['type'] === 'category_max' ? (int) $g['categoryId'] : null;
                $target = $g['type'] === 'savings_rate_min' ? min(100.0, (float) $g['target']) : round((float) $g['target'], 2);

                return [
                    'type' => $g['type'],
                    'target' => $target,
                    'categoryId' => $categoryId,
                    'label' => WrappedResolutions::label($g['type'], $target, $categoryId ? $cats->get($categoryId) : null),
                    'reason' => $text($g['reason'] ?? '', 500),
                ];
            })
            ->take(6)->values()->all();

        return [
            'headline' => $text($raw['headline'] ?? '', 300),
            'summary' => $text($raw['summary'] ?? ''),
            'sections' => collect($list($raw['sections'] ?? []))->map(fn ($s) => [
                'title' => $text($s['title'] ?? '', 120),
                'body' => $text($s['body'] ?? ''),
                'tone' => in_array($s['tone'] ?? '', ['good', 'warn', 'neutral'], true) ? $s['tone'] : 'neutral',
                'chart' => in_array($s['chart'] ?? '', self::CHARTS, true) ? $s['chart'] : 'none',
            ])->filter(fn ($s) => $s['title'] !== '' && $s['body'] !== '')->take(8)->values()->all(),
            'recommendations' => collect($list($raw['recommendations'] ?? []))->map(fn ($r) => [
                'title' => $text($r['title'] ?? '', 160),
                'body' => $text($r['body'] ?? '', 2000),
                'impact' => $text($r['impact'] ?? '', 120),
            ])->filter(fn ($r) => $r['title'] !== '')->take(8)->values()->all(),
            'goals' => $goals,
            'resolutionsReview' => $text($raw['resolutionsReview'] ?? ''),
        ];
    }
}
