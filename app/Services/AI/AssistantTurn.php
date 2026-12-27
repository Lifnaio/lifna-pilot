<?php

namespace App\Services\AI;

use Anthropic\Beta\Messages\BetaMessage;
use Illuminate\Support\Collection;

/**
 * One of Claude's replies, as it has to go back to Anthropic with the results of the lookups it asked for.
 */
class AssistantTurn
{
    /**
     * The turn's content blocks, unchanged. Claude keeps its reasoning, and its notes between lookups, in thinking
     * blocks: without them it loses track of its own working, and newer models refuse a conversation that was edited.
     *
     * @return list<array<string, mixed>>
     */
    public static function blocks(BetaMessage $response): array
    {
        $boundary = self::boundary($response);

        return collect($response->content)
            ->map(fn ($block, int $at) => match ($block->type ?? null) {
                // What a model that declined was thinking, or about to look up, isn't sent back; its text is.
                'thinking' => $at < $boundary ? null : ['type' => 'thinking', 'thinking' => $block->thinking, 'signature' => $block->signature],
                'redacted_thinking' => $at < $boundary ? null : ['type' => 'redacted_thinking', 'data' => $block->data],
                'text' => ['type' => 'text', 'text' => $block->text],
                // An empty input must still serialise as a JSON object.
                'tool_use' => $at < $boundary ? null : ['type' => 'tool_use', 'id' => $block->id, 'name' => $block->name, 'input' => $block->input ?: new \stdClass],
                // Marks where another model took over. Anthropic checks the thinking around it, so it stays in its place.
                'fallback' => ['type' => 'fallback', 'from' => ['model' => $block->from->model], 'to' => ['model' => $block->to->model]],
                default => null,
            })
            ->filter()
            ->values()
            ->all();
    }

    /** The lookups to run: never those of a model that declined part way, or of a reply cut off for not matching its schema. */
    public static function calls(BetaMessage $response): Collection
    {
        if ($response->stopReason === 'schema_enforcement_failed') {
            return collect();
        }

        $boundary = self::boundary($response);

        return collect($response->content)->filter(fn ($block, int $at) => $at >= $boundary && ($block->type ?? null) === 'tool_use');
    }

    /** Where the last fallback model took over, or 0 when the first model wrote the whole turn. */
    private static function boundary(BetaMessage $response): int
    {
        return (int) collect($response->content)->filter(fn ($block) => ($block->type ?? null) === 'fallback')->keys()->last();
    }
}
