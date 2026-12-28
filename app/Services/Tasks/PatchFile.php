<?php

namespace App\Services\Tasks;

/**
 * Whether a patch file the agent wrote could apply at all. Pilot can't run it, but a file with no diff in it, or a hunk
 * whose header promises more lines than follow, stops every install that uses it.
 */
class PatchFile
{
    /** What is wrong with a .patch or .diff file, or null when nothing is or it is another kind of file. */
    public static function problem(string $path, string $content): ?string
    {
        if (! preg_match('/\.(?:patch|diff)$/i', $path)) {
            return null;
        }

        $lines = preg_split('/\r?\n/', $content);
        $hunks = 0;

        for ($i = 0; $i < count($lines); $i++) {
            if (! preg_match('/^@@ -\d+(?:,(\d+))? \+\d+(?:,(\d+))? @@/', $lines[$i], $m, PREG_UNMATCHED_AS_NULL)) {
                continue;
            }

            $hunks++;
            $header = $lines[$i];
            [$old, $new] = [(int) ($m[1] ?? 1), (int) ($m[2] ?? 1)];

            while (($old > 0 || $new > 0) && $i + 1 < count($lines)) {
                $kind = $lines[$i + 1][0] ?? ' ';

                if (! in_array($kind, [' ', '+', '-', '\\'], true)) {
                    break;
                }

                $old -= in_array($kind, [' ', '-'], true) ? 1 : 0;
                $new -= in_array($kind, [' ', '+'], true) ? 1 : 0;
                $i++;
            }

            // A line of the diff left over means the header counted too few. "-- " starts the signature git adds at the end.
            $left = $lines[$i + 1] ?? '';

            if ($old !== 0 || $new !== 0 || preg_match('/^(?:[ +]|-(?!- ?$|-- ))/', $left)) {
                return "The line counts in its hunk header \"{$header}\" don't match the lines under it, so the patch can't apply.";
            }
        }

        // Renames, mode changes, empty files and binary files have no hunks.
        return $hunks > 0 || preg_match('/^(?:rename from |old mode |new file mode |deleted file mode |GIT binary patch)/m', $content)
            ? null
            : 'It holds no diff, so nothing can apply it.';
    }
}
