<?php

namespace App\Services\GitHub;

use App\Models\ProjectRepository;
use App\Services\Repositories\GitProvider;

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

    private function installationId(ProjectRepository $repository): int
    {
        return (int) $repository->installation->installation_id;
    }
}
