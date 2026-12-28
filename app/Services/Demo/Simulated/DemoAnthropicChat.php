<?php

namespace App\Services\Demo\Simulated;

use Anthropic\Beta\Messages\BetaMessage;
use App\Services\AI\AnthropicChat;
use App\Services\Demo\DemoClock;
use App\Services\Demo\DemoScripts;
use Illuminate\Support\Str;

/**
 * Claude, simulated for demonstration environments (decision A56). The task agent and the
 * implementer have their own simulations; this answers the smaller jobs that call Claude directly,
 * such as naming a task or writing repository notes, with short canned text. Nothing is sent to
 * Anthropic, and the API key is never used.
 */
class DemoAnthropicChat extends AnthropicChat
{
    public function __construct() {}

    public function send(#[\SensitiveParameter] string $apiKey, string $model, array $system, array $messages, int $maxTokens, bool $fallback = true, ?array $thinking = null, ?array $outputConfig = null, ?array $tools = null, ?array $toolChoice = null): BetaMessage
    {
        DemoClock::step(0.5);

        return $this->message($model, $this->textFor($system, $messages));
    }

    public function stream(#[\SensitiveParameter] string $apiKey, string $model, array $system, array $messages, int $maxTokens, bool $fallback = true, ?array $outputConfig = null, ?array $tools = null, ?array $toolChoice = null): BetaMessage
    {
        return $this->send($apiKey, $model, $system, $messages, $maxTokens);
    }

    public function createBatch(#[\SensitiveParameter] string $apiKey, string $customId, string $model, array $system, array $messages, int $maxTokens, ?array $outputConfig = null): string
    {
        throw new SimulatedIntegrationRefused('Overnight planning uses the Message Batches API, which a demonstration environment never calls.');
    }

    public function batchStatus(#[\SensitiveParameter] string $apiKey, string $batchId): string
    {
        return 'ended';
    }

    public function batchResults(#[\SensitiveParameter] string $apiKey, string $batchId): iterable
    {
        return [];
    }

    public function cancelBatch(#[\SensitiveParameter] string $apiKey, string $batchId): void {}

    private function textFor(array $system, array $messages): string
    {
        $instructions = strtolower(collect($system)->pluck('text')->implode(' '));
        $last = collect($messages)->last();
        $content = is_array($last['content'] ?? null) ? collect($last['content'])->pluck('text')->filter()->implode(' ') : (string) ($last['content'] ?? '');

        if (str_contains($instructions, 'ticket description')) {
            $request = Str::of($content)->between('<request>', '</request>')->after("\n\n")->trim();

            return "{$request}\n\n### Done when\n\n- The change works as described above.\n- Its tests pass.\n\n_Demo: simulated description. No AI provider was called._";
        }

        if (str_contains($instructions, 'title')) {
            return Str::of(Str::squish($content))->before('.')->words(8, '')->ucfirst()->toString() ?: 'New task';
        }

        if (str_contains($instructions, 'notes')) {
            return "## Repository notes\n\n- Laravel application tested with Pest.\n- Business logic lives in app/Services.\n- Run ./vendor/bin/pint before pushing.\n\n_Demo: simulated notes. No AI provider was called._";
        }

        return 'This is a simulated reply in a demonstration environment. No AI provider was called.';
    }

    private function message(string $model, string $text): BetaMessage
    {
        return BetaMessage::fromArray([
            'id' => 'msg_demo_'.Str::random(12), 'type' => 'message', 'role' => 'assistant', 'model' => $model,
            'content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => 'end_turn', 'stop_sequence' => null,
            'usage' => DemoScripts::usage($text, 'chat'),
        ]);
    }
}
