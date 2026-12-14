<?php

namespace App\Services\Repositories;

use App\Models\ProjectRepository;
use App\Services\GitHub\GitHubProvider;
use App\Services\GitLab\GitLabProvider;

class GitProviders
{
    public function __construct(
        private readonly GitHubProvider $github,
        private readonly GitLabProvider $gitlab,
    ) {}

    public function for(ProjectRepository $repository): GitProvider
    {
        return $repository->isGitLab() ? $this->gitlab : $this->github;
    }
}
