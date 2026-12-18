<?php

namespace App\Services\Tasks;

use Illuminate\Support\Str;

/**
 * Short messages the agent thinks the team might send next. The task page shows them as chips under
 * the latest reply; clicking one only fills the chat box, so nothing is sent without the person.
 */
class SuggestedReplies
{
    public const MAX = 3;

    public const MAX_LENGTH = 120;

    public const INSTRUCTIONS = <<<'TXT'
        At the very end of your reply, suggest up to three short messages the team is likely to send you next, one per line between <next_replies> and </next_replies>, once. Write each as the team speaking to you, in under 15 words, and make it a specific next step for this conversation, such as answering what you asked, narrowing the scope, or asking you to look at something you mentioned. Don't suggest approving a plan, since the team does that with the Approve button. Leave the tag out when you asked the team questions or there is no useful next step.
        TXT;

    // A reply cut off at the token limit can end inside the tag, so an unclosed tag runs to the end.
    private const TAG = '#<next_replies>(.*?)(?:</next_replies>|$)#s';

    /**
     * The reply text without the suggestions, and the suggestions themselves.
     *
     * @return array{0: string, 1: list<string>|null}
     */
    public static function extract(string $text): array
    {
        if (! preg_match(self::TAG, $text, $match)) {
            return [$text, null];
        }

        $suggestions = collect(preg_split('/\R/', $match[1]))
            ->map(fn (string $line) => trim(preg_replace('/^\s*(?:[-*•]|\d+[.)])\s*/u', '', $line), " \t\"'“”"))
            ->filter(fn (string $line) => $line !== '' && ! str_contains($line, '<'))
            ->map(fn (string $line) => Str::limit($line, self::MAX_LENGTH))
            ->unique()
            ->take(self::MAX)
            ->values()
            ->all();

        return [trim(preg_replace(self::TAG, '', $text)), $suggestions ?: null];
    }
}
