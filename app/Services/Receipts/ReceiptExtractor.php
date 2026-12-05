<?php

namespace App\Services\Receipts;

/**
 * Z bločku alebo faktúry (PDF alebo fotka) vytiahne hlavičku a položky.
 *
 * Za rozhraním je model od Anthropicu; testy si ho nahrádzajú vlastným,
 * aby nevolali API.
 */
interface ReceiptExtractor
{
    /**
     * @param  string  $file  obsah súboru
     * @param  string  $mime  application/pdf alebo image/jpeg
     * @param  array<string, string>  $categories  kam sa dajú položky zaradiť (kľúč → názov);
     *                                             model môže namiesto nich vrátiť ItemCategories::NEW
     *                                             a v new_category navrhnúť vlastnú
     * @return array{
     *   is_receipt: bool,
     *   merchant: ?string,
     *   uid: ?string,
     *   issued_at: ?string,
     *   total: float|int,
     *   items: list<array{
     *     raw_name: string, name: string, category: string, new_category: ?string, kind: string,
     *     quantity: float|int, unit: ?string, unit_price: float|int,
     *     discount: float|int, total: float|int
     *   }>
     * }
     *
     * @throws ReceiptExtractionException keď sa doklad nepodarilo prečítať
     */
    public function extract(string $file, string $mime, array $categories): array;
}
