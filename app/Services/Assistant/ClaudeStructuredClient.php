<?php

namespace App\Services\Assistant;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\RateLimitException;
use Anthropic\Lib\Streaming\MessageAccumulator;
use Illuminate\Support\Facades\Log;

/**
 * Štruktúrovaný výstup cez Claude API. Streamuje sa — dlhá analýza s premýšľaním
 * by inak narazila na časový limit HTTP spojenia.
 */
class ClaudeStructuredClient implements StructuredClient
{
    public function json(string $model, string $effort, string $system, string $user, array $schema): array
    {
        $key = config('assistant.api_key');
        if (! $key) {
            throw new AssistantException('Claude nie je nastavený (chýba ANTHROPIC_API_KEY).');
        }

        $client = new Client(apiKey: $key, requestOptions: ['timeout' => 600.0, 'maxRetries' => 1]);

        try {
            $stream = $client->beta->messages->createStream(
                model: $model,
                maxTokens: 64000,
                system: $system,
                messages: [['role' => 'user', 'content' => $user]],
                thinking: ['type' => 'adaptive'],
                outputConfig: [
                    'effort' => $effort,
                    'format' => ['type' => 'json_schema', 'schema' => $schema],
                ],
                // pri odmietnutí bezpečnostným filtrom to API skúsi na záložnom modeli
                fallbacks: 'default',
                betas: ['server-side-fallback-2026-07-01'],
            );

            $acc = MessageAccumulator::forBetaMessages();
            foreach ($stream as $event) {
                $acc->accumulate($event);
            }
        } catch (AuthenticationException $e) {
            Log::error('Wrapped: neplatný kľúč k Anthropic API', ['error' => $e->getMessage()]);

            throw new AssistantException('Claude nie je správne nastavený (neplatný API kľúč).', previous: $e);
        } catch (RateLimitException $e) {
            throw new AssistantException('Služba je práve vyťažená, skús to o chvíľu.', previous: $e);
        } catch (APIStatusException $e) {
            Log::error('Wrapped: chyba Anthropic API', ['status' => $e->getCode(), 'error' => $e->getMessage()]);

            throw new AssistantException('Claude teraz nevie odpovedať, skús to znova.', previous: $e);
        } catch (APIConnectionException $e) {
            throw new AssistantException('Služba neodpovedá, skús to znova.', previous: $e);
        }

        if (! $acc->isComplete()) {
            throw new AssistantException('Spojenie sa prerušilo uprostred odpovede, skús to znova.');
        }

        $message = $acc->message();
        if ($message->stopReason !== 'end_turn') {
            Log::warning('Wrapped: analýza neskončila normálne', ['stop_reason' => $message->stopReason]);

            throw new AssistantException('Analýza sa nedokončila, skús to znova.');
        }

        foreach (array_reverse($message->content) as $block) {
            if ($block->type === 'text') {
                $data = json_decode($block->text, true);
                if (is_array($data)) {
                    return $data;
                }
            }
        }

        throw new AssistantException('Odpoveď nemala očakávaný tvar, skús to znova.');
    }
}
