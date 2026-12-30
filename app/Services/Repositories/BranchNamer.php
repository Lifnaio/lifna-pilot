<?php

namespace App\Services\Repositories;

use App\Models\ProjectRepository;
use App\Models\Task;
use Illuminate\Support\Str;

/**
 * Turns a repository's branch and pull request title patterns into real names for a task.
 */
class BranchNamer
{
    public const DEFAULT_BRANCH_PATTERN = 'pilot/task-{task}-{slug}';

    public const DEFAULT_TITLE_FORMAT = '{title}';

    public const BRANCH_TOKENS = ['task', 'slug', 'issue', 'jira'];

    public const TITLE_TOKENS = ['title', 'task', 'issue', 'jira'];

    public function branch(ProjectRepository $repository, Task $task): string
    {
        $pattern = $repository->branch_pattern ?: self::DEFAULT_BRANCH_PATTERN;
        $values = [
            'task' => (string) $task->id,
            'slug' => Str::limit(Str::slug($task->title), 40, ''),
            'issue' => $this->issueNumber($task),
            'jira' => $this->jiraKey($task),
        ];

        // Without its ticket, "feature/{jira}" would come out as "feature" for every such task, and Git can't keep that beside "feature/ABC-1".
        preg_match_all('/\{([a-z]+)\}/', $pattern, $used);
        if ($used[1] !== [] && implode('', array_intersect_key($values, array_flip($used[1]))) === '') {
            $pattern = Str::replaceFirst($used[0][0], trim("task-{$values['task']}-{$values['slug']}", '-'), $pattern);
        }

        $name = $this->fill($pattern, $values);

        // A token with no value (no Jira key yet, say) leaves separators behind; tidy them so the name stays valid.
        $name = preg_replace(['#[-_.]{2,}#', '#/[-_.]+#', '#[-_.]+/#', '#/{2,}#'], ['-', '/', '/', '/'], $name);
        $name = trim($name, '-_./');

        return self::isValidBranch($name) ? $name : 'pilot/task-'.$task->id;
    }

    public function title(ProjectRepository $repository, Task $task, string $title): string
    {
        $formatted = $this->fill($repository->pr_title_format ?: self::DEFAULT_TITLE_FORMAT, [
            'title' => $title,
            'task' => (string) $task->id,
            'issue' => $this->issueNumber($task) !== '' ? '#'.$this->issueNumber($task) : '',
            'jira' => $this->jiraKey($task),
        ]);

        return Str::limit(trim(preg_replace('/^[\s:\-]+/', '', $formatted)) ?: $title, 200);
    }

    /** Placeholders in a pattern that Pilot doesn't know, so a typo is caught when the setting is saved. */
    public static function unknownTokens(string $pattern, array $allowed): array
    {
        preg_match_all('/\{([^}]*)\}/', $pattern, $matches);

        return array_values(array_diff($matches[1], $allowed));
    }

    /** The rules git itself applies to branch names (git check-ref-format). */
    public static function isValidBranch(string $name): bool
    {
        return $name !== ''
            && strlen($name) <= 200
            && ! preg_match('#[\x00-\x20\x7f~^:?*\[\\\\]|\.\.|@\{|//|^[/.-]|/$|\.$|\.lock(/|$)|/\.#', $name)
            && $name !== '@';
    }

    /** @param  array<string, string>  $values */
    private function fill(string $pattern, array $values): string
    {
        return preg_replace_callback('/\{([a-z]+)\}/', fn ($m) => $values[$m[1]] ?? '', $pattern);
    }

    private function issueNumber(Task $task): string
    {
        if (! in_array($task->source, [Task::SOURCE_GITHUB_ISSUE, Task::SOURCE_GITLAB_ISSUE], true) || ! $task->external_id) {
            return '';
        }

        return (string) Str::afterLast($task->external_id, '#');
    }

    private function jiraKey(Task $task): string
    {
        return $task->source === Task::SOURCE_JIRA ? (string) $task->external_id : '';
    }
}
