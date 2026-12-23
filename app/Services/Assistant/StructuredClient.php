<?php

namespace App\Services\Assistant;

/**
 * Jedno volanie modelu, ktoré vráti JSON podľa schémy (štruktúrovaný výstup).
 */
interface StructuredClient
{
    /**
     * @param  array<string, mixed>  $schema  JSON Schema odpovede
     * @return array<string, mixed>
     *
     * @throws AssistantException
     */
    public function json(string $model, string $effort, string $system, string $user, array $schema): array;
}
