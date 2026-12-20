<?php

namespace App\Services\Tasks;

/**
 * Splits a plan's Markdown into a summary and titled sections, so the task page can show the
 * summary and fold the detail away. The text itself is never changed: joined back together it is
 * the plan as the agent wrote it.
 */
class PlanSections
{
    /**
     * @return array{summary: string, sections: list<array{title: string, body: string}>}
     */
    public static function split(string $markdown): array
    {
        $summary = [];
        $sections = [];
        $current = null;
        $fenced = false;

        foreach (preg_split('/\R/', $markdown) ?: [] as $line) {
            // A "#" inside a code block is a comment, not a heading.
            if (preg_match('/^\s*(```|~~~)/', $line)) {
                $fenced = ! $fenced;
            }

            if (! $fenced && preg_match('/^#{1,3}\s+(.+?)\s*#*\s*$/', $line, $match)) {
                $current = count($sections);
                $sections[] = ['title' => trim($match[1], " \t*_:"), 'body' => ''];

                continue;
            }

            if ($current === null) {
                $summary[] = $line;
            } else {
                $sections[$current]['body'] .= $line."\n";
            }
        }

        $summary = trim(implode("\n", $summary));

        // Plans usually open with a "Summary" heading; that section is the summary.
        if ($summary === '' && $sections !== [] && preg_match('/^(summary|overview|what|goal)/i', $sections[0]['title'])) {
            $summary = trim(array_shift($sections)['body']);
        }

        return [
            'summary' => $summary,
            'sections' => array_values(array_filter(
                array_map(fn (array $section) => ['title' => $section['title'], 'body' => trim($section['body'])], $sections),
                fn (array $section) => $section['body'] !== '',
            )),
        ];
    }
}
