<?php

namespace App\Services;

use App\Jobs\ScanRepository;
use App\Models\GitHubInstallation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\User;
use App\Services\GitHub\GitHubApp;
use Illuminate\Validation\ValidationException;

class ProjectRepositoryService
{
    public function __construct(
        private readonly GitHubApp $github,
        private readonly AuditLogger $audit,
    ) {}

    /** @return list<array{installation: GitHubInstallation, repositories: list<array{id: int, full_name: string, default_branch: string, private: bool}>}> */
    public function available(Project $project): array
    {
        $linked = $project->repositories()->pluck('github_repository_id')->all();

        return $project->organisation->githubInstallations()->orderBy('account_login')->get()
            ->map(fn (GitHubInstallation $installation) => [
                'installation' => $installation,
                'repositories' => array_values(array_filter(
                    $this->github->installationRepositories($installation->installation_id),
                    fn (array $repo) => ! in_array($repo['id'], $linked, true),
                )),
            ])
            ->all();
    }

    public function add(Project $project, User $actor, GitHubInstallation $installation, int $repositoryId): ProjectRepository
    {
        // Callers resolve the installation through the project's organisation; this is the backstop.
        abort_unless($installation->organisation_id === $project->organisation_id, 404);

        // Re-read from GitHub rather than trusting the submitted id: the installation may have lost access.
        $repo = collect($this->github->installationRepositories($installation->installation_id))->firstWhere('id', $repositoryId);

        if ($repo === null) {
            throw ValidationException::withMessages(['repository_id' => 'That repository is not available to this GitHub installation.']);
        }

        if ($project->repositories()->where('github_repository_id', $repositoryId)->exists()) {
            throw ValidationException::withMessages(['repository_id' => 'That repository is already in this project.']);
        }

        $repository = $project->repositories()->create([
            'github_installation_id' => $installation->id,
            'github_repository_id' => $repo['id'],
            'full_name' => $repo['full_name'],
            'default_branch' => $repo['default_branch'],
            'private' => $repo['private'],
        ]);

        $this->audit->record($project->organisation, $actor, 'project.repository.added', $repository, ['full_name' => $repo['full_name']]);
        ScanRepository::dispatchAfterResponse($repository);

        return $repository;
    }

    public function remove(ProjectRepository $repository, User $actor): void
    {
        $repository->delete();

        $this->audit->record($repository->project->organisation, $actor, 'project.repository.removed', $repository, ['full_name' => $repository->full_name]);
    }
}
