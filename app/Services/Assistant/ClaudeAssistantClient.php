<?php

namespace App\Services\Assistant;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\RateLimitException;
use Illuminate\Support\Facades\Log;

class ClaudeAssistantClient implements AssistantClient
{
    public function send(string $system, array $messages, array $tools): array
    {
        $key = config('assistant.api_key');
        if (! $key) {
            throw new AssistantException('Asistent nie je nastavený (chýba ANTHROPIC_API_KEY).');
        }

        $client = new Client(apiKey: $key, requestOptions: ['timeout' => 90.0, 'maxRetries' => 1]);

        try {
            $args = [
                'model' => config('assistant.model'),
                'maxTokens' => 8000,
                'system' => $system,
                'messages' => $messages,
                'thinking' => ['type' => 'adaptive'],
            ];
            // komentár k Wrapped volá model bez nástrojov — prázdny zoznam sa vôbec neposiela
            if ($tools) {
                $args['tools'] = $tools;
            }
            $message = $client->messages->create(...$args);
        } catch (AuthenticationException $e) {
            Log::error('Asistent: neplatný kľúč k Anthropic API', ['error' => $e->getMessage()]);

            throw new AssistantException('Asistent nie je správne nastavený (neplatný API kľúč).', previous: $e);
        } catch (RateLimitException $e) {
            throw new AssistantException('Služba je práve vyťažená, skús to o chvíľu.', previous: $e);
        } catch (APIStatusException $e) {
            Log::error('Asistent: chyba Anthropic API', ['status' => $e->getCode(), 'error' => $e->getMessage()]);

            throw new AssistantException('Asistent teraz nevie odpovedať, skús to znova.', previous: $e);
        } catch (APIConnectionException $e) {
            throw new AssistantException('Služba neodpovedá, skús to znova.', previous: $e);
        }

        // bloky späť do tvaru, v akom prišli po sieti — rovnaký tvar sa posiela v ďalšom kole;
        // prázdny vstup nástroja musí ostať objektom, zoznam by API odmietlo
        $content = array_map(
            fn (array $b) => ($b['input'] ?? null) === [] ? [...$b, 'input' => (object) []] : $b,
            json_decode(json_encode($message->content), true) ?: [],
        );

        return ['stop_reason' => $message->stopReason, 'content' => $content];
    }
}
