<?php

namespace App\Services\Tasks;

/** A plan's test steps, which the agent writes as one text, split so a tester can tick each one off. */
class TestSteps
{
    /** @return array{intro: string, steps: list<string>} no steps when the text isn't a list, and the intro is then all of it */
    public static function split(string $text): array
    {
        // Bullets under a numbered step are part of that step.
        $marker = preg_match('/^ ?\d+[.)]\s+/m', $text) ? '/^ ?\d+[.)]\s+/' : '/^ ?[-*]\s+/';
        $intro = [];
        $steps = [];

        foreach (preg_split('/\R/', trim($text)) as $line) {
            if (preg_match($marker, $line)) {
                $steps[] = [preg_replace($marker, '', $line)];
            } elseif ($steps === []) {
                $intro[] = $line;
            } else {
                $steps[array_key_last($steps)][] = trim($line);
            }
        }

        return ['intro' => trim(implode("\n", $intro)), 'steps' => array_map(fn (array $lines) => trim(implode("\n", $lines)), $steps)];
    }

    /**
     * What a tester ticked, to keep with their result. Null when there was nothing to tick or they ticked nothing, which
     * says only that they didn't use the boxes.
     *
     * @param  list<int|string>  $ticked  positions, from 0
     * @return list<array{text: string, done: bool}>|null
     */
    public static function ticked(?string $text, array $ticked): ?array
    {
        $ticked = array_map('intval', $ticked);
        $steps = array_map(fn (string $step, int $at) => ['text' => $step, 'done' => in_array($at, $ticked, true)], $all = self::split((string) $text)['steps'], array_keys($all));

        return in_array(true, array_column($steps, 'done'), true) ? $steps : null;
    }
}
