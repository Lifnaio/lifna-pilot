<?php

namespace App\Services\AI;

use Anthropic\Beta\Messages\BetaMessage;
use Anthropic\Client;
use GuzzleHttp\Client as GuzzleClient;
use Psr\Http\Client\ClientInterface;

class AnthropicChat
{
    public function __construct(private readonly ?ClientInterface $http = null) {}

    /**
     * @param  list<array{text: string, cache?: bool}>  $system
     * @param  list<array{role: string, content: string}>  $messages
     */
    public function send(#[\SensitiveParameter] string $apiKey, string $model, array $system, array $messages, int $maxTokens, bool $fallback = true, ?array $thinking = null, ?array $outputConfig = null): BetaMessage
    {
        // Pinned so an ANTHROPIC_BASE_URL in the server environment can't redirect customer keys elsewhere.
        $client = new Client(apiKey: $apiKey, baseUrl: 'https://api.anthropic.com', requestOptions: [
            'transporter' => $this->http ?? new GuzzleClient(['timeout' => 180.0]),
            'maxRetries' => 2,
        ]);

        return $client->beta->messages->create(
            maxTokens: $maxTokens,
            messages: $messages,
            model: $model,
            // Caches the conversation so far; each new reply only pays full price for the newest turn.
            cacheControl: ['type' => 'ephemeral'],
            system: array_map(fn (array $block) => array_filter([
                'type' => 'text',
                'text' => $block['text'],
                'cacheControl' => ($block['cache'] ?? false) ? ['type' => 'ephemeral'] : null,
            ]), $system),
            thinking: $thinking,
            outputConfig: $outputConfig,
            // If Claude declines on policy grounds, Anthropic retries on its default fallback model.
            fallbacks: $fallback ? 'default' : null,
            betas: $fallback ? ['server-side-fallback-2026-07-01'] : null,
        );
    }
}
