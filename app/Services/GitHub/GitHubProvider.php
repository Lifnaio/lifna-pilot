<?php

namespace App\Services\GitHub;

use App\Models\ProjectRepository;
use App\Services\Repositories\GitProvider;
use Illuminate\Http\Client\RequestException;

class GitHubProvider implements GitProvider
{
    public function __construct(private readonly GitHubApp $github) {}

    public function name(): string
    {
        return 'GitHub';
    }

    public function tree(ProjectRepository $repository, string $ref): array
    {
        return $this->github->repositoryTree($this->installationId($repository), $repository->full_name, $ref);
    }

    public function readme(ProjectRepository $repository): ?string
    {
        return $this->github->readme($this->installationId($repository), $repository->full_name);
    }

    public function fileContent(ProjectRepository $repository, string $path, string $ref): ?string
    {
        return $this->github->fileContent($this->installationId($repository), $repository->full_name, $path, $ref);
    }

    public function directory(ProjectRepository $repository, string $path, string $ref): ?array
    {
        return $this->github->directory($this->installationId($repository), $repository->full_name, $path, $ref);
    }

    public function searchCode(ProjectRepository $repository, string $query): array
    {
        return $this->github->searchCode($this->installationId($repository), $repository->full_name, $query);
    }

    public function branchHead(ProjectRepository $repository, string $branch): ?string
    {
        try {
            return $this->github->branchHead($this->installationId($repository), $repository->full_name, $branch);
        } catch (RequestException $e) {
            if ($e->response->status() === 404) {
                return null;
            }

            throw $e;
        }
    }

    public function isProtected(ProjectRepository $repository, string $branch): bool
    {
        return $this->github->isBranchProtected($this->installationId($repository), $repository->full_name, $branch);
    }

    public function pullRequest(ProjectRepository $repository, int $number): ?array
    {
        return $this->github->pullRequestDetails($this->installationId($repository), $repository->full_name, $number);
    }

    public function pullRequestFiles(ProjectRepository $repository, int $number): array
    {
        return $this->github->pullRequestFiles($this->installationId($repository), $repository->full_name, $number);
    }

    private function installationId(ProjectRepository $repository): int
    {
        return (int) $repository->installation->installation_id;
    }
}
