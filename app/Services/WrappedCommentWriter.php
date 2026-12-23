<?php

namespace App\Services;

use App\Services\Assistant\AssistantClient;
use App\Services\Assistant\AssistantException;

/**
 * Krátky komentár k roku od Clauda. Dostane len hotové čísla zo zhrnutia —
 * nič si nedopočítava a nič nevymýšľa.
 */
class WrappedCommentWriter
{
    public function __construct(protected AssistantClient $client) {}

    /**
     * @param  array<string, mixed>  $data  WrappedService::build
     *
     * @throws AssistantException
     */
    public function write(array $data): string
    {
        $system = <<<'TXT'
            Píšeš krátky komentár do ročného zhrnutia osobných financií (ako Spotify Wrapped) v appke Groš.
            Pravidlá:
            - Po slovensky, tykaj, priateľsky a s ľahkým humorom, ale vecne. Používateľ je študent s brigádou, investuje do ETF.
            - 3 až 5 viet, jeden odstavec, bez nadpisu, bez odrážok, bez markdownu, najviac jedno emoji.
            - Používaj LEN čísla z dát. Nič nedopočítavaj okrem zjavného (napr. porovnanie dvoch uvedených súm). Sumy píš ako „1 234 €".
            - Vyzdvihni 2–3 najzaujímavejšie veci (aj medziročné porovnanie, ak je), a jednu vec, na ktorú si dať v novom roku pozor. Žiadne všeobecné rady typu „vytvor si rozpočet".
            - Ak je rok ešte rozbehnutý (partial = true), spomeň, že čísla sú zatiaľ predbežné.
            TXT;

        $compact = $data;
        unset($compact['months']['list'], $compact['weekday']['list'], $compact['generatedAt']);

        $response = $this->client->send($system, [[
            'role' => 'user',
            'content' => "Dáta roka (JSON):\n".json_encode($compact, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]], []);

        $text = trim(implode("\n\n", array_map(
            fn (array $b) => (string) ($b['text'] ?? ''),
            array_filter($response['content'], fn (array $b) => ($b['type'] ?? null) === 'text'),
        )));

        if ($text === '') {
            throw new AssistantException('Komentár sa nepodarilo napísať, skús to znova.');
        }

        return $text;
    }
}
