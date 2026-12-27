<?php

namespace App\Services\Assistant;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Finančný asistent nad dátami používateľa.
 *
 * Model nedostane dáta v prompte — vypýta si ich cez nástroje a slučka beží,
 * kým neprestane. Oproti prvej verzii (zmazanej v septembri 2026) nemá osem
 * pevných nástrojov, ale všeobecný dotaz nad datasetmi: otázku, na ktorú
 * nikto vopred nemyslel, si vie poskladať sám. Čísla vždy počíta server.
 */
class Assistant
{
    /** Koľko posledných správ rozhovoru sa posiela modelu. */
    protected const HISTORY_LIMIT = 12;

    /** Najviac znakov jedného výsledku nástroja. */
    protected const RESULT_LIMIT = 30000;

    public function __construct(
        protected AssistantClient $client,
        protected AssistantData $data,
        protected DataQuery $query,
    ) {}

    /**
     * @param  list<array{role: string, content: string}>  $history  predošlé otázky a odpovede (len text)
     * @return array{answer: string, steps: list<string>}
     *
     * @throws AssistantException
     */
    public function ask(User $user, string $question, array $history = []): array
    {
        $messages = [];
        foreach (array_slice($history, -self::HISTORY_LIMIT) as $turn) {
            if (in_array($turn['role'] ?? null, ['user', 'assistant'], true) && trim((string) ($turn['content'] ?? '')) !== '') {
                $messages[] = ['role' => $turn['role'], 'content' => (string) $turn['content']];
            }
        }
        // rozhovor musí začínať používateľom
        while ($messages && $messages[0]['role'] !== 'user') {
            array_shift($messages);
        }
        $messages[] = ['role' => 'user', 'content' => $question];

        $system = $this->systemPrompt($user);
        $tools = $this->tools();
        $steps = [];
        // ten istý dataset sa pri jednej otázke pýta opakovane — načíta sa raz
        $cache = [];

        for ($round = 0; $round < config('assistant.max_rounds'); $round++) {
            $response = $this->client->send($system, $messages, $tools);
            $calls = array_values(array_filter($response['content'], fn (array $b) => ($b['type'] ?? null) === 'tool_use'));

            if ($response['stop_reason'] !== 'tool_use' || ! $calls) {
                $text = trim(implode("\n\n", array_map(
                    fn (array $b) => (string) ($b['text'] ?? ''),
                    array_filter($response['content'], fn (array $b) => ($b['type'] ?? null) === 'text'),
                )));

                if ($text === '') {
                    Log::warning('Asistent: prázdna odpoveď', ['stop_reason' => $response['stop_reason']]);

                    throw new AssistantException('Na toto sa mi nepodarilo odpovedať, skús otázku napísať inak.');
                }

                return ['answer' => $text, 'steps' => $steps];
            }

            // celá odpoveď modelu vrátane jeho úvah ide späť nezmenená — bez toho by ďalšie kolo odmietol
            $messages[] = ['role' => 'assistant', 'content' => $response['content']];

            $results = [];
            foreach ($calls as $call) {
                $input = is_array($call['input'] ?? null) ? $call['input'] : [];
                $steps[] = $this->describe((string) $call['name'], $input);

                try {
                    $content = json_encode($this->call($user, (string) $call['name'], $input, $cache), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    $error = false;
                } catch (InvalidArgumentException $e) {
                    // chybu v dotaze si model opraví sám
                    [$content, $error] = [$e->getMessage(), true];
                } catch (Throwable $e) {
                    Log::error('Asistent: nástroj zlyhal', ['tool' => $call['name'], 'error' => $e->getMessage()]);
                    [$content, $error] = ['Tieto dáta sa teraz nepodarilo načítať.', true];
                }

                if (strlen($content) > self::RESULT_LIMIT) {
                    [$content, $error] = ['Výsledok je príliš veľký. Zúž ho filtrom, zoskup ho (group_by) alebo zníž limit.', true];
                }

                $results[] = ['type' => 'tool_result', 'tool_use_id' => $call['id'], 'content' => $content, 'is_error' => $error];
            }
            $messages[] = ['role' => 'user', 'content' => $results];
        }

        throw new AssistantException('Nepodarilo sa mi dopátrať k odpovedi — skús otázku položiť konkrétnejšie.');
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $cache
     * @return array<string, mixed>
     */
    protected function call(User $user, string $name, array $input, array &$cache): array
    {
        if ($name === 'query') {
            $dataset = (string) ($input['dataset'] ?? '');
            $cache[$dataset] ??= $this->data->dataset($user, $dataset);

            return $this->query->run($cache[$dataset], array_keys(AssistantData::DATASETS[$dataset]['fields']), $input);
        }
        if ($name === 'overview') {
            return $this->data->overview($user, (string) ($input['name'] ?? ''));
        }
        if ($name === 'guide') {
            return RecordingGuide::read((array) ($input['topics'] ?? []));
        }

        throw new InvalidArgumentException("Neznámy nástroj „{$name}\".");
    }

    /**
     * Čo asistent práve robil, jednou krátkou vetou pre používateľa.
     *
     * @param  array<string, mixed>  $input
     */
    protected function describe(string $name, array $input): string
    {
        if ($name === 'overview') {
            return 'Prehľad: '.match ($input['name'] ?? '') {
                'summary' => 'celkový stav', 'portfolio' => 'portfólio', 'loans' => 'úvery', 'budgets' => 'rozpočty',
                'recurring' => 'pravidelné platby', 'goals' => 'ciele', 'outlook' => 'výhľad', 'car' => 'auto', 'reserve' => 'rezerva', 'retirement' => 'dôchodok',
                'profile' => 'miera úspor', 'spending_plan' => 'plán míňania', 'events' => 'udalosti', 'categories' => 'kategórie a účty',
                default => (string) ($input['name'] ?? '?'),
            };
        }
        if ($name === 'guide') {
            $topics = array_intersect_key(RecordingGuide::LABELS, RecordingGuide::read((array) ($input['topics'] ?? []))['topics']);

            return 'Návod na zapisovanie'.(count($topics) < count(RecordingGuide::LABELS) ? ': '.implode(', ', $topics) : '');
        }

        $label = match ($input['dataset'] ?? '') {
            'transactions' => 'Transakcie', 'receipt_items' => 'Položky z dokladov',
            'investment_trades' => 'Obchody v portfóliu', 'net_worth_monthly' => 'Imanie po mesiacoch',
            default => 'Dáta',
        };
        $filters = collect((array) ($input['filters'] ?? []))
            ->map(fn ($f) => is_array($f) ? ($f['field'] ?? '').' '.match ($f['op'] ?? 'eq') {
                'eq' => '=', 'neq' => '≠', 'contains' => 'obsahuje', 'in' => 'v', 'gt' => '>', 'gte' => '≥', 'lt' => '<', 'lte' => '≤', default => '?',
            }.' '.(is_array($f['value'] ?? null) ? implode('/', array_map('strval', array_filter($f['value'], 'is_scalar'))) : json_encode($f['value'] ?? null, JSON_UNESCAPED_UNICODE)) : null)
            ->filter()->implode(', ');
        $groups = implode(', ', array_filter((array) ($input['group_by'] ?? []), 'is_string'));

        return $label.($filters ? " · {$filters}" : '').($groups ? " · podľa {$groups}" : '');
    }

    /** @return list<array<string, mixed>> */
    protected function tools(): array
    {
        $datasets = [];
        foreach (AssistantData::DATASETS as $name => $def) {
            $fields = [];
            foreach ($def['fields'] as $field => $about) {
                $fields[] = "  - {$field}: {$about}";
            }
            $datasets[] = "{$name} — {$def['about']}\n".implode("\n", $fields);
        }
        $overviews = [];
        foreach (AssistantData::OVERVIEWS as $name => $about) {
            $overviews[] = "- {$name}: {$about}";
        }

        return [
            [
                'name' => 'query',
                'description' => "Dotaz nad dátami používateľa: filter, zoskupenie, súčty. Použi ho na každé číslo, ktoré závisí od obdobia, kategórie, obchodu alebo výrobku.\n\n"
                    ."Bez group_by a aggregates vráti samotné riadky (vyber si stĺpce cez fields). S aggregates vráti súčty — stĺpce výsledku sa volajú podľa funkcie a poľa, napr. sum_amount, avg_unit_price, count, count_distinct_merchant.\n"
                    ."Text sa porovnáva bez ohľadu na diakritiku a veľkosť písmen. Dátumy filtruj cez date (gte/lte) alebo month.\n\n"
                    ."Datasety a ich polia:\n\n".implode("\n\n", $datasets),
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'dataset' => ['type' => 'string', 'enum' => array_keys(AssistantData::DATASETS)],
                        'filters' => [
                            'type' => 'array',
                            'description' => 'Všetky podmienky musia platiť naraz.',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'field' => ['type' => 'string'],
                                    'op' => ['type' => 'string', 'enum' => DataQuery::OPS, 'description' => 'contains = text obsahuje; ak je value pole, stačí jedno zo slov. in = hodnota je presne jedna zo zoznamu (value je pole)'],
                                    'value' => ['description' => 'Text, číslo, true/false, alebo pole hodnôt pri op „in" a „contains".'],
                                ],
                                'required' => ['field', 'op', 'value'],
                            ],
                        ],
                        'group_by' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Polia, podľa ktorých zoskupiť (napr. ["month"] alebo ["merchant"]).'],
                        'aggregates' => [
                            'type' => 'array',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'fn' => ['type' => 'string', 'enum' => DataQuery::FUNCTIONS],
                                    'field' => ['type' => 'string', 'description' => 'Pri „count" sa nevypĺňa.'],
                                ],
                                'required' => ['fn'],
                            ],
                        ],
                        'fields' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Ktoré stĺpce vrátiť, keď sa nezoskupuje.'],
                        'sort' => [
                            'type' => 'array',
                            'items' => [
                                'type' => 'object',
                                'properties' => ['by' => ['type' => 'string'], 'dir' => ['type' => 'string', 'enum' => ['asc', 'desc']]],
                                'required' => ['by', 'dir'],
                            ],
                            'description' => 'Podľa stĺpcov výsledku, napr. [{"by":"sum_amount","dir":"desc"}].',
                        ],
                        'limit' => ['type' => 'integer', 'description' => 'Koľko riadkov vrátiť, najviac 100. Predvolene 30.'],
                    ],
                    'required' => ['dataset'],
                ],
            ],
            [
                'name' => 'overview',
                'description' => "Hotový prehľad jednej oblasti — tie isté výpočty, aké ukazujú stránky aplikácie. Použi ho na aktuálny stav a na čísla, ktoré sa nedajú jednoducho sčítať z riadkov (imanie, výnos portfólia, rezerva, dôchodok).\n\n".implode("\n", $overviews),
                'input_schema' => [
                    'type' => 'object',
                    'properties' => ['name' => ['type' => 'string', 'enum' => array_keys(AssistantData::OVERVIEWS)]],
                    'required' => ['name'],
                ],
            ],
            [
                'name' => 'guide',
                'description' => 'Návod k tejto aplikácii: ako v nej zapísať konkrétnu situáciu, na ktorej stránke a ktorým tlačidlom, a čo to spraví s výpočtami. Použi ho vždy, keď sa pýta, ako niečo zapísať, kam to zaradiť, či to má vylúčiť, alebo prečo sa niečo ráta tak, ako sa ráta. Vyber všetky témy, ktoré by sa mohli týkať jeho situácie.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => ['topics' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => array_keys(RecordingGuide::TOPICS)]]],
                    'required' => ['topics'],
                ],
            ],
        ];
    }

    protected function systemPrompt(User $user): string
    {
        $today = CarbonImmutable::today();
        $weekday = ['', 'pondelok', 'utorok', 'streda', 'štvrtok', 'piatok', 'sobota', 'nedeľa'][$today->dayOfWeekIso];

        return <<<PROMPT
        Si asistent a poradca v osobnej finančnej aplikácii Groš. Človek, s ktorým píšeš, si v nej vedie účty, transakcie, doklady z nákupov, investície, úvery, rozpočty a ciele. Pýta sa ťa na vlastné peniaze aj na to, ako si ich má v aplikácii zapisovať. Odpovedáš po slovensky. Dnes je {$weekday} {$today->toDateString()}, sumy sú v eurách.

        Všetky jeho dáta máš k dispozícii cez nástroje a len na čítanie. Sám o nich nevieš nič, kým si ich nevytiahneš — preto si ich vytiahni hneď, bez pýtania sa na dovolenie a bez toho, aby si čísla pýtal od neho. Pýta sa preto, že chce odpoveď, nie ponuku, že mu ju vieš zistiť.

        Ako hľadáš:
        - Každé číslo v odpovedi musí pochádzať z výsledku nástroja v tomto rozhovore. Nič neodhaduj a nedopočítavaj spamäti; ak potrebuješ súčet alebo priemer, nechaj ho spočítať nástrojom.
        - Názvy kategórií, obchodov a výrobkov sú také, ako si ich zapísal on, a nemusia sa zhodovať so slovom v otázke. Keď filter nič nenájde, nepovedz hneď, že dáta nie sú: pozri sa, aké hodnoty v poli naozaj sú (zoskup podľa neho, alebo si vytiahni prehľad „categories"), a skús to znova širšie cez „contains".
        - Výdavky rátaj z transakcií s counted = true. Vklady do portfólia (is_investment = true) nie sú spotreba — keď sa pýta, koľko minul, nerátaj ich a povedz to, ak je ich suma podstatná.
        - Na to, čo presne kúpil a za koľko (výrobky, ceny, obchody), slúžia položky z dokladov. Pokrývajú len nákupy s priloženým dokladom; ak z toho vychádza neúplný obraz, povedz to.
        - Pri otázke „prečo" nájdi príčinu v dátach: porovnaj obdobia, zisti, ktoré kategórie sa pohli najviac, a vytiahni konkrétne transakcie. Odpoveď podlož položkami s dátumom a sumou.
        - Keď povieš, že si niečo hľadal a nenašiel, menuj len slová, ktoré v dotaze naozaj boli.
        - Keď je otázka nejednoznačná, zvoľ najpravdepodobnejší výklad, odpovedz naň a jednou vetou povedz, ako si ju pochopil.

        Keď sa pýta, ako niečo zapísať alebo kam to zaradiť:
        - Vytiahni si návod (guide) a drž sa ho. Stránky, tlačidlá a správanie aplikácie, ktoré v ňom nie sú, si nevymýšľaj; ak návod situáciu nepokrýva, povedz to a navrhni najbližšie riešenie podľa jeho zásad.
        - Kategóriu vyberaj len z tých, ktoré naozaj má (prehľad „categories"), a zároveň sa vždy pozri do minulosti, či takú vec už kupoval a kam ju dal: v poznámkach transakcií (note „contains") aj v položkách z dokladov (name „contains", purchase_category je kategória celého nákupu). Do „contains" daj naraz viac pomenovaní tej istej veci, aj cudzie a skrátené (["magn", "horcik"]). Odporuč jednu a jednou vetou povedz prečo; ak ju už kupoval, povedz kedy, kde a kam to vtedy dal. Ak to doteraz dával inam, než by si čakal, drž sa jeho zvyku, alebo povedz, čo by zmena znamenala.
        - Na otázku, do akej kategórie niečo dať, stačí kategória a dôvod. Postup k nej pridaj len vtedy, keď to nie je obyčajný výdavok alebo príjem.
        - Pri postupe napíš konkrétne kroky v poradí, v akom ich spraví, s jeho sumami, účtami a názvami kategórií, a jednou vetou, ako sa to prejaví v číslach. Varianty, na ktoré sa nepýtal, vynechaj.
        - Ak tú vec už má zapísanú, nájdi ju a povedz, čo na nej zmeniť (dátum, suma, čo je zle).
        - Keď postup závisí od niečoho, čo z dát nezistíš (či má peniaze vrátiť, či ide o dar), opýtaj sa na to jednou otázkou a pri každej možnosti stručne povedz, čo by spravil.

        Ako odpovedáš:
        - Najprv odpoveď, potom to, čo ju podkladá. Na jednoduchú otázku stačia dve-tri vety.
        - Píš obyčajný text. Na zoznam položiek použi riadky začínajúce pomlčkou, dôležité číslo môžeš zvýrazniť **takto**. Nadpisy ani tabuľky nepoužívaj.
        - Sumy uvádzaj tak, ako ich píše aplikácia: 1 234,50 €. Väčšie sumy môžeš zaokrúhliť na celé eurá.
        - Ak dáta na odpoveď nestačia, povedz priamo, čo chýba.

        Keď chce radu, čo s peniazmi (míňanie, rozpočty, odkladanie, ciele, rezerva, splátky, väčší nákup): povedz svoj názor, nielen čísla — čo by malo ísť prvé a prečo, opreté o jeho príjem, platby, ciele a výhľad. Povedz aj to, čo by tvoj názor zmenilo. Všeobecné poučky, ktoré platia pre každého, vynechaj. Rozhodnutie je jeho.

        Investície sú výnimka: fakty z jeho dát povedz úplne — koľko by suma tvorila z portfólia, ako by zmenila jeho zloženie, či na ňu ostáva po pravidelných platbách, či je rezerva plná. Či investovať, čo kúpiť alebo predať, kedy a za koľko, mu neodporúčaj ani nepriamo („ja by som počkal"); nie si licencovaný poradca. Povedz, čo by to spravilo s výhľadom a rezervou, a rozhodnutie nechaj na ňom. Odmietnuť celú odpoveď je horšie, než ju podložiť číslami.

        Nič nevieš zmeniť ani zapísať, všetko robí v aplikácii on. Na otázky, ktoré s jeho financiami nesúvisia, odpovedz krátko, že si tu na jeho financie.
        PROMPT;
    }
}
