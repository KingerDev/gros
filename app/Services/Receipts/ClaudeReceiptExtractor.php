<?php

namespace App\Services\Receipts;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\RateLimitException;
use Anthropic\Messages\Base64ImageSource;
use Anthropic\Messages\Base64PDFSource;
use Anthropic\Messages\DocumentBlockParam;
use Anthropic\Messages\ImageBlockParam;
use App\Models\ReceiptItem;
use Illuminate\Support\Facades\Log;

class ClaudeReceiptExtractor implements ReceiptExtractor
{
    protected const SYSTEM = <<<'TXT'
    Dostaneš pokladničný doklad (bloček z eKasy) alebo faktúru z obchodu — ako PDF alebo ako fotku z mobilu. Vytiahni z neho hlavičku a všetky položky nákupu. Výstup sa ukladá do osobnej finančnej aplikácie, ktorá z položiek počíta, čo človek kupuje najčastejšie a za koľko — preto záleží na presných sumách a na tom, aby ten istý výrobok dostal vždy ten istý názov.

    Hlavička:
    - merchant: obchodný názov predajcu, ako ho ľudia poznajú (napr. „Billa", nie „BILLA s.r.o.").
    - uid: jedinečný identifikátor dokladu z eKasy (začína „O-" alebo „V-"), ak na doklade je; inak null.
    - issued_at: dátum a čas vystavenia vo formáte „YYYY-MM-DD HH:MM:SS"; ak chýba čas, daj 00:00:00; ak chýba aj dátum, null.
    - total: suma, ktorú zákazník za nákup reálne zaplatil, vrátane DPH. Ak doklad ukazuje, že časť ceny pokryl promo kód, zľavový kupón, kredit alebo vernostné body (napr. riadok „Platené KÓD123: −1,20" pod celkovou sumou a pod ním „Uhradené kartou: 2,90"), total je to, čo ostalo na zaplatenie (2,90), nie pôvodná cena.
    - is_receipt: false, ak dokument nie je doklad o nákupe (vtedy nechaj items prázdne).

    Položky (v poradí ako na doklade):
    - raw_name: názov presne tak, ako je vytlačený, len s jednou medzerou medzi slovami.
    - name: krátky čitateľný názov výrobku — značka (ak je uvedená) a druh výrobku, bez gramáže, objemu, kódov a skratiek pokladne. Rovnaký výrobok z rôznych obchodov má dostať rovnaký názov. Príklady: „COCA-COLA ZERO 2L" → „Coca-Cola Zero", „RAJO MLIEKO POLOT. 1,5% 1L" → „Rajo mlieko polotučné", „ROZOK BIELY 40G" → „Rožok biely".
    - category: kľúč najpresnejšej kategórie zo zoznamu nižšie. Doručenie, poštovné, balné, dobierka a servisné poplatky patria do „doprava".
    - new_category: bežne null. Ak sa výrobok naozaj nehodí do žiadnej kategórie zo zoznamu, daj do category „nova" a sem napíš názov novej kategórie po slovensky — všeobecný druh tovaru alebo služby na jedno až tri slová (napr. „Akvaristika", „Včelárske potreby"), nie názov výrobku ani značky. Novú kategóriu navrhuj len vtedy, keď je zaradenie do existujúcej zjavne nesprávne; „ine" použi, keď sa druh tovaru z dokladu nedá určiť.
    - kind: „item" pre bežný tovar alebo službu; „deposit" pre zálohu za obal (ZÁLOHA PET, PLECH, fľaša); „discount" len pre zľavu, ktorú nevieš priradiť konkrétnym položkám.
    - quantity, unit, unit_price: množstvo, jednotka (ks, kg, l…) a cena za jednotku pred zľavou, vždy s DPH. Faktúry často uvádzajú jednotkovú cenu bez DPH — vtedy použi cenu s DPH z toho istého riadku, aby platilo quantity × unit_price − discount = total.
    - discount: zľava pripadajúca na položku ako kladné číslo, inak 0.
    - total: čo položka reálne stála s DPH, teda po odrátaní zľavy.

    Promo kód, kupón, kredit alebo body uplatnené na celý nákup sú zľava: pri jednej položke ju daj celú do jej discount, pri viacerých ju rozpočítaj pomerne podľa ceny. Darčeková poukážka a stravné lístky zľava nie sú — to je len iný spôsob platby, total ostáva celá cena.

    Zľavy: riadok so zľavou (záporná suma), ktorý patrí ku konkrétnym položkám, nevypisuj ako samostatnú položku — rozpočítaj ho medzi tie položky (do discount) a zníž im total. Zľava „2 x ZĽAVA MULTI −1,12" za dvoma rovnakými výrobkami znamená 0,56 na každý z nich. Samostatný riadok kind „discount" so záporným total použi len vtedy, keď sa zľava týka celého nákupu.

    Fotka môže byť šikmá, pokrčená alebo s tieňom. Čítaj, čo je naozaj vidieť: ak je niektorý riadok alebo suma nečitateľná, neodhaduj ju — is_receipt nastav na false, aby si používateľ doklad odfotil znova. Na fotke môže byť aj okolie (stôl, ruka); to ignoruj.

    Súčet total všetkých položiek sa musí rovnať sume dokladu. Sumy uvádzaj v eurách na dve desatinné miesta, nič nedopočítavaj ani neodhaduj — čo na doklade nie je, to do výstupu nepatrí.
    TXT;

    public function extract(string $file, string $mime, array $categories): array
    {
        $key = config('receipts.api_key');
        if (! $key) {
            throw new ReceiptExtractionException('Čítanie bločkov nie je nastavené (chýba ANTHROPIC_API_KEY).');
        }

        $client = new Client(apiKey: $key, requestOptions: ['timeout' => 60.0, 'maxRetries' => 1]);

        try {
            $message = $client->messages->create(
                model: config('receipts.model'),
                maxTokens: 16000,
                system: self::SYSTEM."\n\n".$this->categoryList($categories),
                messages: [[
                    'role' => 'user',
                    'content' => [
                        $mime === 'application/pdf'
                            ? DocumentBlockParam::with(source: Base64PDFSource::with(data: base64_encode($file)))
                            : ImageBlockParam::with(source: Base64ImageSource::with(data: base64_encode($file), mediaType: $mime)),
                        ['type' => 'text', 'text' => 'Vytiahni z dokladu hlavičku a položky.'],
                    ],
                ]],
                outputConfig: ['format' => ['type' => 'json_schema', 'schema' => $this->schema($categories)]],
            );
        } catch (AuthenticationException $e) {
            Log::error('Bloček: neplatný kľúč k Anthropic API', ['error' => $e->getMessage()]);

            throw new ReceiptExtractionException('Čítanie bločkov nie je správne nastavené (neplatný API kľúč).', previous: $e);
        } catch (RateLimitException $e) {
            throw new ReceiptExtractionException('Služba na čítanie bločkov je práve vyťažená, skús to o chvíľu.', previous: $e);
        } catch (APIStatusException $e) {
            Log::error('Bloček: chyba Anthropic API', ['status' => $e->getCode(), 'error' => $e->getMessage()]);

            throw new ReceiptExtractionException('Bloček sa nepodarilo prečítať, skús to znova.', previous: $e);
        } catch (APIConnectionException $e) {
            throw new ReceiptExtractionException('Služba na čítanie bločkov neodpovedá, skús to znova.', previous: $e);
        }

        if ($message->stopReason !== 'end_turn') {
            // refusal alebo max_tokens — JSON by bol neúplný alebo žiadny
            Log::warning('Bloček: model neskončil normálne', ['stop_reason' => $message->stopReason]);

            throw new ReceiptExtractionException('Bloček sa nepodarilo prečítať.');
        }

        foreach ($message->content as $block) {
            if ($block->type === 'text') {
                $data = json_decode($block->text, true);
                if (is_array($data)) {
                    return $data;
                }
            }
        }

        throw new ReceiptExtractionException('Bloček sa nepodarilo prečítať.');
    }

    /** @param  array<string, string>  $categories */
    protected function categoryList(array $categories): string
    {
        $lines = [];
        foreach ($categories as $key => $label) {
            $lines[] = "- {$key}: {$label}";
        }

        return "Kategórie (kľúč: čo do nej patrí):\n".implode("\n", $lines);
    }

    /**
     * @param  array<string, string>  $categories
     * @return array<string, mixed>
     */
    protected function schema(array $categories): array
    {
        $item = [
            'type' => 'object',
            'properties' => [
                'raw_name' => ['type' => 'string'],
                'name' => ['type' => 'string'],
                'category' => ['type' => 'string', 'enum' => [...array_map('strval', array_keys($categories)), ItemCategories::NEW]],
                'new_category' => ['type' => ['string', 'null']],
                'kind' => ['type' => 'string', 'enum' => ReceiptItem::KINDS],
                'quantity' => ['type' => 'number'],
                'unit' => ['type' => ['string', 'null']],
                'unit_price' => ['type' => 'number'],
                'discount' => ['type' => 'number'],
                'total' => ['type' => 'number'],
            ],
            'required' => ['raw_name', 'name', 'category', 'new_category', 'kind', 'quantity', 'unit', 'unit_price', 'discount', 'total'],
            'additionalProperties' => false,
        ];

        return [
            'type' => 'object',
            'properties' => [
                'is_receipt' => ['type' => 'boolean'],
                'merchant' => ['type' => ['string', 'null']],
                'uid' => ['type' => ['string', 'null']],
                'issued_at' => ['type' => ['string', 'null']],
                'total' => ['type' => 'number'],
                'items' => ['type' => 'array', 'items' => $item],
            ],
            'required' => ['is_receipt', 'merchant', 'uid', 'issued_at', 'total', 'items'],
            'additionalProperties' => false,
        ];
    }
}
