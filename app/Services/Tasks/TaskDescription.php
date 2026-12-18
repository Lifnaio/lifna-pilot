<?php

namespace App\Services\Tasks;

use App\Models\Task;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/** How a task's opening post is shown: the importer's summary apart from the ticket itself, which is read as Markdown. */
class TaskDescription
{
    /** @return array{intro: list<string>, labels: list<string>, body: HtmlString} */
    public function present(Task $task): array
    {
        $text = str_replace("\r\n", "\n", trim((string) $task->description));
        $imported = $task->isImported();
        $intro = [];
        $labels = [];

        // The importers write a short summary, then a blank line, then the ticket's own words.
        if ($imported && str_starts_with($text, 'Picked up from ')) {
            [$head, $text] = array_pad(explode("\n\n", $text, 2), 2, '');

            foreach (explode("\n", $head) as $line) {
                if (str_starts_with($line, 'Labels: ')) {
                    $labels = array_values(array_filter(array_map('trim', explode(',', Str::after($line, 'Labels: ')))));
                } else {
                    $intro[] = $line;
                }
            }
        }

        return [
            'intro' => $intro,
            'labels' => $labels,
            'body' => new HtmlString(Str::markdown($imported ? $this->structure($text) : $text, [
                'html_input' => 'escape',
                'allow_unsafe_links' => false,
                // Tickets are written line by line, not as Markdown paragraphs, so a single line break stays a break.
                'renderer' => ['soft_break' => "<br>\n"],
            ])),
        ];
    }

    /**
     * Only for tickets: what people type into Pilot is left as they wrote it. Older imports flattened Jira headings to plain lines and run "Label: value" lines together, so a short line
     * standing on its own becomes a heading and a leading label is set in bold. Code blocks are left as written.
     */
    private function structure(string $text): string
    {
        $lines = explode("\n", $text);
        $inCode = false;

        foreach ($lines as $i => $line) {
            if (str_starts_with(ltrim($line), '```')) {
                $inCode = ! $inCode;

                continue;
            }

            if ($inCode || $line === '' || preg_match('/^\s*([-*+>#|]|\d+[.)])/', $line)) {
                continue;
            }

            $alone = ($lines[$i - 1] ?? '') === '' && ($lines[$i + 1] ?? null) === '';

            if ($alone && mb_strlen($line) <= 60 && ! preg_match('/[.:;,!?]$|^\(|https?:\/\//', $line)) {
                $lines[$i] = '### '.$line;
            } elseif (preg_match('/^([A-Z][\w\/&\' -]{0,30}):\s+\S/u', $line, $match)) {
                $lines[$i] = '**'.$match[1].':**'.substr($line, strlen($match[1]) + 1);
            }
        }

        return implode("\n", $lines);
    }
}
