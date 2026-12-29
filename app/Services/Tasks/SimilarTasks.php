<?php

namespace App\Services\Tasks;

use App\Models\Project;
use App\Models\Task;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

/**
 * Open tasks with no ticket whose title reads like a ticket's, so someone can look before starting the same work twice. Only a
 * hint: whether a ticket already has a task is decided by its source and reference, never by its title.
 */
class SimilarTasks
{
    private const LOOK_THROUGH = 300;

    private const SHOWN = 3;

    /** How much of the two titles' words must be shared. */
    private const ALIKE = 0.6;

    /** @return Collection<int, Task> newest first, from the repositories this person can open */
    public function to(Project $project, string $title): Collection
    {
        $words = self::words($title);

        return $project->tasks()->openWork()->whereNull('external_id')->whereNull('archived_at')->latest('id')->limit(self::LOOK_THROUGH)->get()
            ->filter(fn (Task $task) => self::alike($words, self::words($task->title)))
            ->take(self::SHOWN)->values();
    }

    /**
     * @param  list<string>  $one
     * @param  list<string>  $other
     */
    private static function alike(array $one, array $other): bool
    {
        $shared = count(array_intersect($one, $other));

        return $shared >= 2 && $shared / count(array_unique([...$one, ...$other])) >= self::ALIKE;
    }

    /** @return list<string> */
    private static function words(string $title): array
    {
        return array_values(array_unique(array_filter(preg_split('/[^\p{L}\p{N}]+/u', Str::lower($title)) ?: [], fn (string $word) => mb_strlen($word) > 2 && ! in_array($word, ['the', 'and', 'for', 'with', 'from', 'when', 'into'], true))));
    }
}
