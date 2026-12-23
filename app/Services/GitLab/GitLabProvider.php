<?php

namespace App\Services\GitLab;

use App\Models\GitLabConnection;
use App\Models\ProjectRepository;
use App\Services\Repositories\GitProvider;
use App\Services\Repositories\RepositoryUnavailable;

class GitLabProvider implements GitProvider
{
    public function __construct(private readonly GitLabClient $gitlab) {}

    public function name(): string
    {
        return 'GitLab';
    }

    public function tree(ProjectRepository $repository, string $ref): array
    {
        return $this->gitlab->tree($this->connection($repository), $repository->gitlab_project_id, $ref);
    }

    public function readme(ProjectRepository $repository): ?string
    {
        return $this->gitlab->readme($this->connection($repository), $repository->gitlab_project_id, $repository->default_branch);
    }

    public function fileContent(ProjectRepository $repository, string $path, string $ref): ?string
    {
        return $this->gitlab->fileContent($this->connection($repository), $repository->gitlab_project_id, $path, $ref);
    }

    public function directory(ProjectRepository $repository, string $path, string $ref): ?array
    {
        return $this->gitlab->directory($this->connection($repository), $repository->gitlab_project_id, $path, $ref);
    }

    public function searchCode(ProjectRepository $repository, string $query): array
    {
        return $this->gitlab->searchCode($this->connection($repository), $repository->gitlab_project_id, $query);
    }

    public function branchHead(ProjectRepository $repository, string $branch): ?string
    {
        return $this->gitlab->branchHead($this->connection($repository), $repository->gitlab_project_id, $branch);
    }

    public function isProtected(ProjectRepository $repository, string $branch): bool
    {
        return $this->gitlab->isBranchProtected($this->connection($repository), $repository->gitlab_project_id, $branch);
    }

    public function pullRequest(ProjectRepository $repository, int $number): ?array
    {
        return $this->gitlab->mergeRequestDetails($this->connection($repository), $repository->gitlab_project_id, $number);
    }

    public function pullRequestFiles(ProjectRepository $repository, int $number): array
    {
        return $this->gitlab->mergeRequestFiles($this->connection($repository), $repository->gitlab_project_id, $number);
    }

    public function connection(ProjectRepository $repository): GitLabConnection
    {
        $connection = $repository->gitlabConnection;

        // The token's owner must still be on the repository's team: Pilot reads GitLab as them.
        if (! $connection
            || $connection->organisation_id !== $repository->project->organisation_id
            || $connection->host !== $repository->gitlab_host
            || $connection->organisation->roleOf($connection->user) === null) {
            throw new RepositoryUnavailable("Nobody's GitLab token is linked to {$repository->full_name}. Add it to the project again with your own token.");
        }

        return $connection;
    }
}
