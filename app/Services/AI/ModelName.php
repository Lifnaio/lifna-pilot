<?php

namespace App\Services\AI;

/** AI models as people know them. */
class ModelName
{
    /**
     * A configured label, such as "Claude Opus 5.6 (better results)", as its name and what sets it apart.
     *
     * @return array{0: string, 1: ?string}
     */
    public static function parts(string $label): array
    {
        return preg_match('/^(.+?) \((.+)\)$/', $label, $match) ? [$match[1], ucfirst($match[2])] : [$label, null];
    }

    /** "claude-opus-5-6" as "Claude Opus 5.6". An id in any other shape is shown as it is, so nothing is guessed. */
    public static function fromId(string $id): string
    {
        return preg_match('/^claude-([a-z]+)-(\d+)(?:-(\d{1,2}))?$/', $id, $match)
            ? 'Claude '.ucfirst($match[1]).' '.$match[2].(isset($match[3]) ? '.'.$match[3] : '')
            : $id;
    }
}
