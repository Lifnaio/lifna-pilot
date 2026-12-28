<?php

namespace App\Services\Tasks;

use Illuminate\Support\Str;

/**
 * A reply that ends by saying what the agent will look into, with nothing for the team to answer, read or approve.
 * The agent does nothing between replies, so without this the task would wait on people for no reason they can see.
 */
class UnfinishedReply
{
    public const CARRY_ON = 'Carry on and tell me what you find';

    public const NOTICE = '**Pilot stopped before doing this, and nothing is running now.** It hasn\'t asked you anything. Reply "'.self::CARRY_ON.'" and Pilot picks it up from here.';

    private const PROMISE = '/\b(?:I[\'’]ll|I will|I[\'’]m|I am|let me)\s+(?:\w+\s+){0,4}?'
        .'(?:look(?:ing)?|investigat(?:e|ing)|explor(?:e|ing)|check(?:ing)?|read(?:ing)?|search(?:ing)?|trac(?:e|ing)|examin(?:e|ing)|inspect(?:ing)?|review(?:ing)?|dig(?:ging)?|find(?:ing)?|go(?:ing)? through|start(?:ed|ing)?|research(?:ing)?|analy[sz](?:e|ing))\b/iu';

    // "Send me the log and I'll check it" does leave the next move with the team; "I'll check if it is cached" doesn't.
    private const DEPENDS_ON_TEAM = '/\b(?:(?:if|once|when|after|as soon as|unless|until) (?:you|we|someone|the team|the plan|approved|that)|send me|share|paste|please|tell me|let me know|happy to|glad to|reply (?:with|["“\']))/iu';

    /** Only the last paragraph counts: findings that end by asking for something, or simply end, are a finished reply. */
    public static function onlyAnnounces(string $text): bool
    {
        [$text] = SuggestedReplies::extract($text);

        // A plan or comment is something to act on, and any question gives the team something to answer.
        if (Str::contains($text, ['<plan>', '<jira_comment>', '<needs_design>'], ignoreCase: true) || preg_match('/\?(?:[\s*_"”)]|$)/u', $text)) {
            return false;
        }

        // "I'll look at:" and a list of places is one announcement.
        $text = preg_replace('/:\s*\R(?:\s*(?:[-*•]|\d+[.)])\s[^\n]*(?:\n|$))+\s*$/u', ':', trim($text));
        $last = Str::afterLast("\n\n".preg_replace('/\R/', "\n", trim($text)), "\n\n");

        return preg_match(self::PROMISE, $last) === 1 && preg_match(self::DEPENDS_ON_TEAM, $last) !== 1;
    }
}
