<?php

namespace App\Services\Tasks;

use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\User;
use App\Models\Workflow;
use App\Services\GitHub\GitHubApp;
use Illuminate\Support\Str;

class GitHubIssueImporter
{
    private const MAX_BODY = 20000;

    public function __construct(
        private readonly GitHubApp $github,
        private readonly TaskService $tasks,
    ) {}

    public static function reference(ProjectRepository $repository, int $number): string
    {
        return "{$repository->full_name}#{$number}";
    }

    /**
     * @return array{issues: list<array<string, mixed>>, more: bool}
     */
    public function list(ProjectRepository $repository, int $page = 1): array
    {
        $result = $this->github->openIssues((int) $repository->installation->installation_id, $repository->full_name, $page);

        $imported = $repository->project->tasks()
            ->where('source', Task::SOURCE_GITHUB_ISSUE)
            ->whereIn('external_id', array_map(fn ($issue) => self::reference($repository, $issue['number']), $result['issues']))
            ->pluck('id', 'external_id');

        $result['issues'] = array_map(fn ($issue) => [
            ...$issue,
            'task_id' => $imported[self::reference($repository, $issue['number'])] ?? null,
        ], $result['issues']);

        return $result;
    }

    /**
     * Returns null when the issue doesn't exist or is a pull request.
     *
     * @param  iterable<ProjectRepository>  $also
     */
    public function import(Project $project, User $actor, ProjectRepository $repository, int $number, bool $overnight = false, iterable $also = [], ?Workflow $workflow = null): ?Task
    {
        $reference = self::reference($repository, $number);
        $existing = $project->tasks()->where('source', Task::SOURCE_GITHUB_ISSUE)->where('external_id', $reference)->first();

        if ($existing) {
            return $existing;
        }

        $issue = $this->github->issue((int) $repository->installation->installation_id, $repository->full_name, $number);

        if (! $issue) {
            return null;
        }

        return $this->tasks->import(
            $project,
            $actor,
            $repository,
            Task::SOURCE_GITHUB_ISSUE,
            $reference,
            $issue['url'],
            $issue['title'],
            $this->describe($reference, $issue),
            $overnight,
            also: $also,
            workflow: $workflow,
        );
    }

    /** @param  array{title: string, body: string, author: string, labels: list<string>}  $issue */
    private function describe(string $reference, array $issue): string
    {
        $lines = ["Picked up from GitHub issue {$reference}, opened by @{$issue['author']}."];

        if ($issue['labels'] !== []) {
            $lines[] = 'Labels: '.implode(', ', $issue['labels']);
        }

        $body = trim($issue['body']);
        $lines[] = '';
        $lines[] = $body === '' ? '(The issue has no description.)' : Str::limit($body, self::MAX_BODY, "\n\n(Cut short; the full issue is on GitHub.)");

        return implode("\n", $lines);
    }
}
