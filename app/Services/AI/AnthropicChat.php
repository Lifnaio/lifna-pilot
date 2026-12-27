<?php

namespace App\Services\AI;

use Anthropic\Beta\Messages\Batches\MessageBatchIndividualResponse;
use Anthropic\Beta\Messages\BetaMessage;
use Anthropic\Client;
use Anthropic\Lib\Streaming\MessageAccumulator;
use GuzzleHttp\Client as GuzzleClient;
use Psr\Http\Client\ClientInterface;

class AnthropicChat
{
    private const FALLBACK_BETA = 'server-side-fallback-2026-07-01';

    // A streamed reply can run for many minutes while it writes a long file.
    private const STREAM_TIMEOUT = 900.0;

    public function __construct(private readonly ?ClientInterface $http = null) {}

    /**
     * @param  list<array{text: string, cache?: bool|string}>  $system  cache is true for the 5-minute cache, or '1h' to keep the block for an hour
     * @param  list<array{role: string, content: string|list<array<string, mixed>>}>  $messages
     * @param  list<array<string, mixed>>|null  $tools
     */
    public function send(#[\SensitiveParameter] string $apiKey, string $model, array $system, array $messages, int $maxTokens, bool $fallback = true, ?array $thinking = null, ?array $outputConfig = null, ?array $tools = null, ?array $toolChoice = null): BetaMessage
    {
        return $this->client($apiKey)->beta->messages->create(
            ...$this->params($model, $system, $messages, $maxTokens, $fallback, $thinking, $outputConfig, $tools, $toolChoice),
            betas: $fallback ? [self::FALLBACK_BETA] : null,
        );
    }

    /**
     * Like send(), but streamed, for replies with a high max_tokens: a long non-streamed request
     * can be dropped by the network before Claude finishes, and would outlast the normal timeout.
     *
     * @param  list<array{text: string, cache?: bool|string}>  $system
     * @param  list<array{role: string, content: string|list<array<string, mixed>>}>  $messages
     * @param  list<array<string, mixed>>|null  $tools
     */
    public function stream(#[\SensitiveParameter] string $apiKey, string $model, array $system, array $messages, int $maxTokens, bool $fallback = true, ?array $outputConfig = null, ?array $tools = null, ?array $toolChoice = null): BetaMessage
    {
        $events = $this->client($apiKey, self::STREAM_TIMEOUT)->beta->messages->createStream(
            ...$this->params($model, $system, $messages, $maxTokens, $fallback, outputConfig: $outputConfig, tools: $tools, toolChoice: $toolChoice),
            betas: $fallback ? [self::FALLBACK_BETA] : null,
        );

        $accumulator = MessageAccumulator::forBetaMessages();
        foreach ($events as $event) {
            $accumulator->accumulate($event);
        }

        if (! $accumulator->isComplete()) {
            throw new \RuntimeException('The streamed reply ended before it was complete.');
        }

        return $accumulator->message();
    }

    /**
     * Queues one request on the Message Batches API, which bills at half price and answers within 24 hours.
     *
     * @param  list<array{text: string, cache?: bool}>  $system
     * @param  list<array{role: string, content: string}>  $messages
     */
    public function createBatch(#[\SensitiveParameter] string $apiKey, string $customId, string $model, array $system, array $messages, int $maxTokens, ?array $outputConfig = null): string
    {
        // The Batches API rejects the whole batch if a request asks for refusal fallbacks, so overnight
        // replies go without them; a declined overnight reply fails like any other and can be retried.
        return $this->client($apiKey)->beta->messages->batches->create(
            requests: [['customID' => $customId, 'params' => $this->params($model, $system, $messages, $maxTokens, false, outputConfig: $outputConfig)]],
        )->id;
    }

    /** One of in_progress, canceling or ended. */
    public function batchStatus(#[\SensitiveParameter] string $apiKey, string $batchId): string
    {
        return $this->client($apiKey)->beta->messages->batches->retrieve($batchId)->processingStatus;
    }

    /** @return iterable<MessageBatchIndividualResponse> */
    public function batchResults(#[\SensitiveParameter] string $apiKey, string $batchId): iterable
    {
        return $this->client($apiKey)->beta->messages->batches->resultsStream($batchId);
    }

    public function cancelBatch(#[\SensitiveParameter] string $apiKey, string $batchId): void
    {
        $this->client($apiKey)->beta->messages->batches->cancel($batchId);
    }

    /** @return array<string, mixed> */
    private function params(string $model, array $system, array $messages, int $maxTokens, bool $fallback, ?array $thinking = null, ?array $outputConfig = null, ?array $tools = null, ?array $toolChoice = null): array
    {
        return array_filter([
            'maxTokens' => $maxTokens,
            'messages' => $this->withoutEmptyTurns($messages),
            'model' => $model,
            // Caches the conversation so far; each new reply only pays full price for the newest turn.
            'cacheControl' => ['type' => 'ephemeral'],
            'system' => array_map(fn (array $block) => array_filter([
                'type' => 'text',
                'text' => $block['text'],
                'cacheControl' => match ($block['cache'] ?? false) {
                    false => null,
                    '1h' => ['type' => 'ephemeral', 'ttl' => '1h'],
                    default => ['type' => 'ephemeral'],
                },
            ]), $system),
            'thinking' => $thinking,
            'outputConfig' => $outputConfig,
            'tools' => $tools,
            'toolChoice' => $toolChoice,
            // If Claude declines on policy grounds, Anthropic retries on its default fallback model.
            'fallbacks' => $fallback ? 'default' : null,
        ], fn ($value) => $value !== null);
    }

    /**
     * Anthropic rejects the whole request over one empty turn or empty text block, which a turn of tool results
     * with nothing in it, or a stored message with no body, would otherwise cost the team the reply.
     *
     * @param  list<array{role: string, content: string|list<array<string, mixed>>}>  $messages
     * @return list<array{role: string, content: string|list<array<string, mixed>>}>
     */
    private function withoutEmptyTurns(array $messages): array
    {
        return array_map(function (array $message) {
            $content = $message['content'];

            if (is_array($content)) {
                $content = array_values(array_filter($content, fn ($block) => ! (($block['type'] ?? null) === 'text' && trim((string) ($block['text'] ?? '')) === '')));
            }

            if ($content === [] || (is_string($content) && trim($content) === '')) {
                $content = $message['role'] === 'assistant' ? '(No reply.)' : '(No message.)';
            }

            return [...$message, 'content' => $content];
        }, $messages);
    }

    private function client(#[\SensitiveParameter] string $apiKey, float $timeout = 180.0): Client
    {
        // Pinned so an ANTHROPIC_BASE_URL in the server environment can't redirect customer keys elsewhere.
        return new Client(apiKey: $apiKey, baseUrl: 'https://api.anthropic.com', requestOptions: [
            'transporter' => $this->http ?? new GuzzleClient(['timeout' => $timeout]),
            'maxRetries' => 2,
        ]);
    }
}
