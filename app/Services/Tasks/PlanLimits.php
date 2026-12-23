<?php

namespace App\Services\Tasks;

use App\Models\Task;
use App\Services\Repositories\ComposerLocks;
use App\Services\Repositories\RepositoryPaths;

/**
 * What a build can and can't do, told to the agent while it plans, and checked before a plan is offered for approval
 * (A76). Without it the agent planned work the build then had to refuse, after someone had approved it.
 */
class PlanLimits
{
    private const INSTRUCTIONS = <<<'TXT'
        Only plan what Pilot can build. Once a plan is approved, Pilot carries it out by editing files and nothing else:
        - It can create text files, change existing ones, and delete files. In each repository it writes up to %1$d files in one commit, and a longer plan in parts, one commit each on the same pull request, after a single approval. So never leave work out or ask the team to split it because it is large. It deletes at most %2$d.
        - Put each file under a heading for its area, such as "Back end" or "Header panel", with whatever the others depend on first: the parts follow that order. Files are deleted with the last part.
        - It deletes only the files the plan lists. When the plan deletes anything, add a section headed "Files to delete" with one bullet per file, starting with its full path in backticks, then why. List every file, never just a folder. With several repositories, put that section under the repository's own heading, one heading level lower. Leave the section out when nothing is deleted.
        - To move or rename a file, list the old path under "Files to delete" and say where the new file goes. Pilot writes the new file out in full, so it can't move images, other binary files or files over 60 KB.
        - Before you plan a deletion, search for what still uses the file, and include those changes. When a running site has to do something first, such as uninstalling a Drupal module before its code goes, say so at the top of the plan, with who has to do it.
        - It can't run commands or code, so no Drush, database updates, config exports, npm, builds, generators or tests. It can't write or delete workflow files under .github/workflows, .env files, keys or other files that may hold secrets, or create binary files.
        If part of the work needs something Pilot can't do, say in the plan that a person does that part, and what exactly. If the main part does, tell the team instead of writing a plan.
        A plan that deletes files always waits for a person to approve it, even when it answers failed checks or a Fix and push.
        TXT;

    public static function instructions(): string
    {
        return sprintf(self::INSTRUCTIONS, PlanImplementer::MAX_FILES, PlanImplementer::MAX_DELETIONS);
    }

    /**
     * Why the build would refuse this plan's deletions, in words for the agent and the team. Empty when it wouldn't.
     *
     * @return list<string>
     */
    public static function problems(Task $task, string $plan): array
    {
        $all = PlanSections::deletions($plan);
        $problems = array_map(fn (string $line) => "\"{$line}\" under \"Files to delete\" doesn't start with a file path in backticks.", PlanSections::unreadableDeletions($plan));

        foreach ($all as $path) {
            $problem = match (true) {
                str_ends_with($path, '/') => "`{$path}` is a folder. List each file in it that should be deleted.",
                RepositoryPaths::writable($path) === null => "Pilot never deletes `{$path}`, because it is a workflow file, may hold secrets or isn't a path in the repository. A person has to.",
                ComposerLocks::isLock($path) && ! in_array(preg_replace('~composer\.lock$~', 'composer.json', $path), $all, true) => "`{$path}` can only be deleted together with the composer.json beside it.",
                default => null,
            };

            if ($problem !== null) {
                $problems[] = $problem;
            }
        }

        $names = $task->legs()->map(fn (Task $leg) => $leg->repository?->full_name)->filter();
        $each = $names->count() > 1 ? $names->map(fn (string $name) => PlanSections::deletions($plan, $name)) : collect([$all]);

        if ($lost = array_values(array_diff($all, $each->flatten()->all()))) {
            $problems[] = 'It isn\'t clear which repository '.self::listed($lost).' should be deleted from. Put "Files to delete" under that repository\'s own heading.';
        }

        if ($each->contains(fn (array $paths) => count($paths) > PlanImplementer::MAX_DELETIONS)) {
            $problems[] = 'Pilot deletes at most '.PlanImplementer::MAX_DELETIONS.' files in one repository at a time. Split the work, or have a person delete them.';
        }

        return array_values(array_unique($problems));
    }

    /** @param  list<string>  $paths */
    public static function listed(array $paths): string
    {
        $shown = collect($paths)->take(5)->map(fn (string $path) => "`{$path}`");

        return count($paths) > 5 ? $shown->implode(', ').' and '.(count($paths) - 5).' more' : $shown->join(', ', ' and ');
    }
}
