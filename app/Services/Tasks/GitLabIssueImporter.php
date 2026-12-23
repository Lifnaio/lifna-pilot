<?php

namespace App\Services\Tasks;

use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\User;
use App\Models\Workflow;
use App\Services\GitLab\GitLabClient;
use App\Services\GitLab\GitLabProvider;
use Illuminate\Support\Str;

class GitLabIssueImporter
{
    private const MAX_BODY = 20000;

    public function __construct(
        private readonly GitLabClient $gitlab,
        private readonly GitLabProvider $provider,
        private readonly TaskService $tasks,
    ) {}

    public static function reference(ProjectRepository $repository, int $iid): string
    {
        return "{$repository->full_name}#{$iid}";
    }

    /**
     * Returns null when the issue doesn't exist or the linking token can't see it. Reads with the token that linked the repository.
     *
     * @param  iterable<ProjectRepository>  $also
     */
    public function import(Project $project, User $actor, ProjectRepository $repository, int $iid, bool $overnight = false, iterable $also = [], ?Workflow $workflow = null): ?Task
    {
        $reference = self::reference($repository, $iid);
        $existing = $project->tasks()->where('source', Task::SOURCE_GITLAB_ISSUE)->where('external_id', $reference)->first();

        if ($existing) {
            return $existing;
        }

        $issue = $this->gitlab->issue($this->provider->connection($repository), $repository->gitlab_project_id, $iid);

        if (! $issue) {
            return null;
        }

        return $this->tasks->import(
            $project,
            $actor,
            $repository,
            Task::SOURCE_GITLAB_ISSUE,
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
        $lines = ["Picked up from GitLab issue {$reference}, opened by @{$issue['author']}."];

        if ($issue['labels'] !== []) {
            $lines[] = 'Labels: '.implode(', ', $issue['labels']);
        }

        $body = trim($issue['body']);
        $lines[] = '';
        $lines[] = $body === '' ? '(The issue has no description.)' : Str::limit($body, self::MAX_BODY, "\n\n(Cut short; the full issue is on GitLab.)");

        return implode("\n", $lines);
    }
}
