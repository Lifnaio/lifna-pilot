<?php

namespace App\Services;

use App\Jobs\ScanRepository;
use App\Models\GitHubInstallation;
use App\Models\GitLabConnection;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\User;
use App\Services\Billing\Billing;
use App\Services\GitHub\GitHubApp;
use App\Services\GitLab\GitLabClient;
use App\Services\Repositories\RepositoryAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

class ProjectRepositoryService
{
    public function __construct(
        private readonly GitHubApp $github,
        private readonly GitLabClient $gitlab,
        private readonly AuditLogger $audit,
        private readonly Billing $billing,
    ) {}

    /** @return list<array{installation: GitHubInstallation, repositories: list<array{id: int, full_name: string, default_branch: string, private: bool}>}> */
    public function available(Project $project): array
    {
        // Every linked repository, including any the person can't see, so none is offered twice.
        $linked = RepositoryAccess::unrestricted(fn () => $this->teamRepositories($project)->whereNotNull('github_repository_id')->pluck('github_repository_id')->all());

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

        // Connected once per team: a second copy would count twice towards the plan and split its tasks.
        if (RepositoryAccess::unrestricted(fn () => $this->teamRepositories($project)->where('github_repository_id', $repositoryId)->exists())) {
            throw ValidationException::withMessages(['repository_id' => 'That repository is already connected to this team.']);
        }

        $repository = $this->billing->addingRepository($project->organisation, fn () => $project->repositories()->create([
            'github_installation_id' => $installation->id,
            'github_repository_id' => $repo['id'],
            'full_name' => $repo['full_name'],
            'default_branch' => $repo['default_branch'],
            'private' => $repo['private'],
        ]));

        $this->audit->record($project->organisation, $actor, 'project.repository.added', $repository, ['full_name' => $repo['full_name']]);
        app(RepositoryAccess::class)->added($repository);
        ScanRepository::dispatchAfterResponse($repository);

        return $repository;
    }

    /** @return list<array{id: int, full_name: string, default_branch: string, private: bool}> */
    public function availableOnGitLab(Project $project, GitLabConnection $connection): array
    {
        $linked = RepositoryAccess::unrestricted(fn () => $this->teamRepositories($project)->where('gitlab_host', $connection->host)->pluck('gitlab_project_id')->all());

        return array_values(array_filter(
            $this->gitlab->projects($connection),
            fn (array $repo) => ! in_array($repo['id'], $linked, true),
        ));
    }

    public function addFromGitLab(Project $project, User $actor, GitLabConnection $connection, int $projectId): ProjectRepository
    {
        // Callers resolve the connection as the actor's own on the project's team; this is the backstop.
        abort_unless($connection->organisation_id === $project->organisation_id && $connection->user_id === $actor->id, 404);

        // Re-read from GitLab rather than trusting the submitted id, and only accept projects the token can push to.
        $repo = collect($this->gitlab->projects($connection))->firstWhere('id', $projectId);

        if ($repo === null) {
            throw ValidationException::withMessages(['gitlab_project_id' => 'Your GitLab token can\'t see that project, or you aren\'t a maintainer of it.']);
        }

        if (RepositoryAccess::unrestricted(fn () => $this->teamRepositories($project)->where('gitlab_host', $connection->host)->where('gitlab_project_id', $projectId)->exists())) {
            throw ValidationException::withMessages(['gitlab_project_id' => 'That repository is already connected to this team.']);
        }

        $repository = $this->billing->addingRepository($project->organisation, fn () => $project->repositories()->create([
            'provider' => ProjectRepository::PROVIDER_GITLAB,
            'gitlab_connection_id' => $connection->id,
            'gitlab_host' => $connection->host,
            'gitlab_project_id' => $repo['id'],
            'full_name' => $repo['full_name'],
            'default_branch' => $repo['default_branch'],
            'private' => $repo['private'],
        ]));

        $this->audit->record($project->organisation, $actor, 'project.repository.added', $repository, ['full_name' => $repo['full_name'], 'host' => $connection->host]);
        app(RepositoryAccess::class)->added($repository);
        ScanRepository::dispatchAfterResponse($repository);

        return $repository;
    }

    public function remove(ProjectRepository $repository, User $actor): void
    {
        $repository->delete();

        $this->audit->record($repository->project->organisation, $actor, 'project.repository.removed', $repository, ['full_name' => $repository->full_name]);
    }

    /** @return Builder<ProjectRepository> every repository on the project's team */
    private function teamRepositories(Project $project): Builder
    {
        return ProjectRepository::query()->whereIn('project_id', $project->organisation->projects()->select('id'));
    }
}
