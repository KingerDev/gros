<?php

namespace App\Services\Assistant;

/**
 * Jedno volanie modelu. Oddelené od slučky asistenta, aby sa dala v testoch
 * nahradiť bez siete.
 */
interface AssistantClient
{
    /**
     * @param  list<array<string, mixed>>  $messages  správy v tvare Messages API
     * @param  list<array<string, mixed>>  $tools
     * @return array{stop_reason: string|null, content: list<array<string, mixed>>} odpoveď v tvare Messages API
     *
     * @throws AssistantException
     */
    public function send(string $system, array $messages, array $tools): array;
}
