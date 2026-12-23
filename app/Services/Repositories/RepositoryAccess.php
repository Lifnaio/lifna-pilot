<?php

namespace App\Services\Repositories;

use App\Models\GitLabConnection;
use App\Models\Organisation;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\User;
use App\Notifications\TaskAccessRequestedNotification;
use App\Services\AuditLogger;
use App\Services\GitHub\GitHubApp;
use App\Services\GitLab\GitLabClient;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Who may see a repository and the tasks that touch it (A49). A team either shares every
 * repository with all its members, or follows GitHub and GitLab, as new teams do: then a person
 * sees a repository only while its host says they can read it, and a task only when that holds
 * for every repository it works on. Pilot never grants repository access itself; owners and
 * admins included.
 *
 * GitHub is asked about the GitHub account a person linked. GitLab is asked as the person, with
 * the token they connected for that host, so someone who has connected none sees no GitLab
 * repository.
 */
class RepositoryAccess
{
    public const MODE_TEAM = 'team';

    public const MODE_PROVIDER = 'provider';

    /** A grant older than this no longer counts, so access can't outlive a GitHub outage for long. */
    public const MAX_AGE_HOURS = 24;

    /** Opening a task asks GitHub again once what Pilot knows is older than this. */
    public const VERIFY_AFTER_MINUTES = 5;

    private static ?int $viewer = null;

    public function __construct(private readonly GitHubApp $github, private readonly GitLabClient $gitlab, private readonly AuditLogger $audit) {}

    /** The signed-in person the current web request is for, or null for background work. */
    public static function viewer(): ?int
    {
        return self::$viewer;
    }

    public static function actAs(?User $user): void
    {
        self::$viewer = $user?->id;
    }

    /** Runs integrity checks that must count every repository, whoever is asking. */
    public static function unrestricted(callable $work): mixed
    {
        $viewer = self::$viewer;
        self::$viewer = null;

        try {
            return $work();
        } finally {
            self::$viewer = $viewer;
        }
    }

    /** Reads as this person would in the web app, for background work whose result goes to them. */
    public static function asViewer(User $user, callable $work): mixed
    {
        $viewer = self::$viewer;
        self::$viewer = $user->id;

        try {
            return $work();
        } finally {
            self::$viewer = $viewer;
        }
    }

    public function follows(Organisation $organisation): bool
    {
        return $organisation->repository_access === self::MODE_PROVIDER;
    }

    /**
     * An owner or admin chooses, or confirms, who sees the team's repositories. Confirming the mode
     * a team already has still counts as the review an older team is asked for.
     *
     * @throws InvalidArgumentException when GitHub can't be asked, so turning this on can't lock a team out by accident
     */
    public function setMode(Organisation $organisation, User $actor, string $mode): void
    {
        if (! in_array($mode, [self::MODE_TEAM, self::MODE_PROVIDER], true)) {
            return;
        }

        $from = $organisation->repository_access;

        if ($mode === $from && $organisation->repository_access_reviewed_at !== null) {
            return;
        }

        if ($mode === self::MODE_PROVIDER && $mode !== $from && ! $this->github->isConfigured() && $this->repositories($organisation)->contains(fn (ProjectRepository $repository) => ! $repository->isGitLab())) {
            throw new InvalidArgumentException('Pilot isn\'t connected to GitHub, so it can\'t ask who has access to a repository.');
        }

        $organisation->forceFill(['repository_access' => $mode, 'repository_access_reviewed_at' => now()])->save();
        $this->audit->record($organisation, $actor, 'organisation.repository_access_changed', $organisation, ['from' => $from, 'to' => $mode]);

        if ($mode === self::MODE_PROVIDER && $mode !== $from) {
            $this->refresh($organisation);
        }
    }

    /**
     * Asks GitHub and GitLab who can read each of the team's repositories and records the answer
     * for every member they can be asked about. A repository that can't be answered for keeps what
     * was known, which then ages out.
     *
     * @return int repositories refreshed
     */
    public function refresh(Organisation $organisation): int
    {
        $done = 0;

        foreach ($this->repositories($organisation) as $repository) {
            $done += (int) $this->refreshRepository($repository->setRelation('project', $repository->project->setRelation('organisation', $organisation)));
        }

        return $done;
    }

    /** A repository just added to a team that follows its host: ask at once, so whoever added it can see it. */
    public function added(ProjectRepository $repository): void
    {
        if ($this->follows($repository->project->organisation)) {
            $this->refreshRepository($repository);
        }
    }

    private function refreshRepository(ProjectRepository $repository): bool
    {
        $organisation = $repository->project->organisation;
        $kept = [];

        try {
            $permissions = $repository->isGitLab() ? $this->gitLabPermissions($repository, $organisation, $kept) : $this->gitHubPermissions($repository, $organisation);
        } catch (Throwable $e) {
            Log::warning('Could not ask who has access to a repository', ['repository_id' => $repository->id, 'error' => $e->getMessage()]);

            return false;
        }

        if ($permissions === null) {
            return false;
        }

        $rows = collect($permissions)->map(fn (?string $permission, int $userId) => ['project_repository_id' => $repository->id, 'user_id' => $userId, 'permission' => $permission, 'allowed' => $this->reads($permission), 'checked_at' => now()])->values();

        DB::transaction(function () use ($repository, $rows, $permissions, $kept): void {
            // Anyone who can't be asked about, or is no longer in the team, has no grant.
            DB::table('repository_access')->where('project_repository_id', $repository->id)->whereNotIn('user_id', [...array_keys($permissions), ...$kept])->delete();

            if ($rows->isNotEmpty()) {
                DB::table('repository_access')->upsert($rows->all(), ['project_repository_id', 'user_id'], ['permission', 'allowed', 'checked_at']);
            }
        });

        return $kept === [];
    }

    /** @return array<int, ?string>|null permission by user id for members with a linked GitHub account; null when there is no installation to ask through */
    private function gitHubPermissions(ProjectRepository $repository, Organisation $organisation): ?array
    {
        if (! $repository->installation) {
            return null;
        }

        $people = collect($this->github->collaborators($repository->installation->installation_id, $repository->full_name))->keyBy('id');

        return $organisation->members()->whereNotNull('github_user_id')->get(['users.id', 'github_user_id'])
            ->mapWithKeys(fn (User $member) => [$member->id => $people->get($member->github_user_id)['permission'] ?? null])->all();
    }

    /**
     * Each member is asked about with their own token. When GitLab can't be reached for one of
     * them, what was known about that person is left as it was, so it still ages out, and the
     * others are not held up.
     *
     * @param  list<int>  $kept  filled with the people whose rows must be left alone
     * @return array<int, ?string>
     */
    private function gitLabPermissions(ProjectRepository $repository, Organisation $organisation, array &$kept): array
    {
        $permissions = [];

        foreach ($this->gitLabIdentities($organisation, (string) $repository->gitlab_host) as $connection) {
            try {
                $permissions[$connection->user_id] = $this->gitlab->access($connection, (int) $repository->gitlab_project_id);
            } catch (Throwable $e) {
                Log::warning('Could not ask GitLab about one person\'s access', ['repository_id' => $repository->id, 'error' => $e->getMessage()]);
                $kept[] = $connection->user_id;
            }
        }

        return $permissions;
    }

    /** @return Collection<int, GitLabConnection> the GitLab accounts members of the team have proved are theirs on this host */
    private function gitLabIdentities(Organisation $organisation, string $host): Collection
    {
        return GitLabConnection::query()
            ->where('organisation_id', $organisation->id)->where('host', $host)
            ->whereIn('user_id', $organisation->members()->select('users.id'))
            ->get();
    }

    /** What Pilot last heard from the repository's host. No network call, so lists and emails can ask freely. */
    public function can(User $user, ProjectRepository $repository): bool
    {
        $organisation = $repository->project->organisation;

        if ($organisation->roleOf($user) === null) {
            return false;
        }

        if (! $this->follows($organisation)) {
            return true;
        }

        return DB::table('repository_access')
            ->where('project_repository_id', $repository->id)->where('user_id', $user->id)->where('allowed', true)
            ->where('checked_at', '>=', now()->subHours(self::MAX_AGE_HOURS))
            ->exists();
    }

    /** As can(), but asks the host again when the answer is more than a few minutes old. Used when a task is opened. */
    public function verify(User $user, ProjectRepository $repository): bool
    {
        $organisation = $repository->project->organisation;

        if ($organisation->roleOf($user) === null) {
            return false;
        }

        if (! $this->follows($organisation)) {
            return true;
        }

        $row = DB::table('repository_access')->where('project_repository_id', $repository->id)->where('user_id', $user->id)->first();

        if ($row && now()->parse($row->checked_at)->gte(now()->subMinutes(self::VERIFY_AFTER_MINUTES))) {
            return (bool) $row->allowed;
        }

        try {
            $permission = $repository->isGitLab() ? $this->askGitLab($user, $repository, $organisation) : $this->askGitHub($user, $repository);
        } catch (Throwable $e) {
            // An outage is not a refusal: keep what was known, which ages out, rather than record "no".
            Log::warning('Could not ask about one person\'s access', ['repository_id' => $repository->id, 'error' => $e->getMessage()]);

            return $row && $row->allowed && now()->parse($row->checked_at)->gte(now()->subHours(self::MAX_AGE_HOURS));
        }

        if ($permission === false) {
            // Nobody to ask about: no linked GitHub account, or no GitLab token of their own.
            return false;
        }

        DB::table('repository_access')->upsert(
            [['project_repository_id' => $repository->id, 'user_id' => $user->id, 'permission' => $permission, 'allowed' => $this->reads($permission), 'checked_at' => now()]],
            ['project_repository_id', 'user_id'], ['permission', 'allowed', 'checked_at'],
        );

        return $this->reads($permission);
    }

    /** @return string|false|null false when there is no confirmed GitHub account to ask about */
    private function askGitHub(User $user, ProjectRepository $repository): string|false|null
    {
        if ($user->github_user_id === null || $user->github_username === null || ! $repository->installation) {
            return false;
        }

        $answer = $this->github->collaboratorAccess($repository->installation->installation_id, $repository->full_name, $user->github_username);

        // The login could have passed to someone else since it was linked; the numeric id can't.
        return $answer && $answer['id'] === $user->github_user_id ? $answer['permission'] : null;
    }

    /** @return string|false|null false when the person has connected no GitLab token for this host */
    private function askGitLab(User $user, ProjectRepository $repository, Organisation $organisation): string|false|null
    {
        $connection = GitLabConnection::query()->where('organisation_id', $organisation->id)->where('user_id', $user->id)->where('host', $repository->gitlab_host)->first();

        return $connection ? $this->gitlab->access($connection, (int) $repository->gitlab_project_id) : false;
    }

    /** Someone has just proved which GitLab account is theirs: ask about them now, not at the next refresh. */
    public function identified(Organisation $organisation, User $user, string $host): void
    {
        if (! $this->follows($organisation)) {
            return;
        }

        foreach ($this->repositories($organisation)->where('provider', ProjectRepository::PROVIDER_GITLAB)->where('gitlab_host', $host) as $repository) {
            DB::table('repository_access')->where('project_repository_id', $repository->id)->where('user_id', $user->id)->delete();
            $this->verify($user, $repository->setRelation('project', $repository->project->setRelation('organisation', $organisation)));
        }
    }

    /** The same once someone has linked a GitHub account, in every team of theirs that follows GitHub. */
    public function identifiedOnGitHub(User $user): void
    {
        foreach ($user->organisations()->get()->filter(fn (Organisation $organisation) => $this->follows($organisation)) as $organisation) {
            foreach ($this->repositories($organisation)->where('provider', ProjectRepository::PROVIDER_GITHUB) as $repository) {
                $this->verify($user, $repository->setRelation('project', $repository->project->setRelation('organisation', $organisation)));
            }
        }
    }

    /** Whether a task is closed to this person only because Pilot has no account of theirs to ask a host about. */
    public function lacksIdentity(User $user, Task $task): bool
    {
        $organisation = $task->project->organisation;

        return $this->repositoriesOf($task)->contains(fn (ProjectRepository $repository) => $repository->isGitLab()
            ? ! GitLabConnection::query()->where('organisation_id', $organisation->id)->where('user_id', $user->id)->where('host', $repository->gitlab_host)->exists()
            : $user->github_user_id === null);
    }

    /** A GitLab token was removed or replaced: what it proved about its owner goes with it. */
    public function forgetGitLab(GitLabConnection $connection): void
    {
        DB::table('repository_access')->where('user_id', $connection->user_id)
            ->whereIn('project_repository_id', self::unrestricted(fn () => ProjectRepository::query()
                ->where('provider', ProjectRepository::PROVIDER_GITLAB)->where('gitlab_host', $connection->host)
                ->whereIn('project_id', DB::table('projects')->where('organisation_id', $connection->organisation_id)->select('id'))
                ->pluck('id')))
            ->delete();
    }

    /** @return Collection<int, ProjectRepository> every repository the task works on, or did before it was removed, whoever is asking */
    public function repositoriesOf(Task $task): Collection
    {
        return self::unrestricted(fn () => ProjectRepository::query()
            ->where(fn ($query) => $query->whereKey($task->project_repository_id)
                ->orWhereIn('id', DB::table('task_repositories')->where('task_id', $task->id)->select('project_repository_id'))
                ->orWhereIn('id', DB::table('task_removed_repositories')->where('task_id', $task->id)->select('project_repository_id')))
            ->with('project.organisation', 'installation')
            ->get());
    }

    /** A task is seen only by someone who can read every repository it works on. */
    public function canSeeTask(User $user, Task $task, bool $verify = false): bool
    {
        if ($task->project->organisation->roleOf($user) === null) {
            return false;
        }

        if (! $this->follows($task->project->organisation)) {
            return true;
        }

        return $this->repositoriesOf($task)->every(fn (ProjectRepository $repository) => $verify ? $this->verify($user, $repository) : $this->can($user, $repository));
    }

    /**
     * Someone invited to a task they can't open asks for access. Pilot can't grant it: it tells the
     * people GitHub says administer the missing repositories, and whoever invited them.
     *
     * @return bool false when they had already asked
     */
    public function requestAccess(Task $task, User $person): bool
    {
        if (! $this->invited($task, $person) || $this->canSeeTask($person, $task)) {
            throw new InvalidArgumentException('There is nothing to request.');
        }

        $created = DB::table('task_access_requests')->insertOrIgnore(['task_id' => $task->id, 'user_id' => $person->id, 'created_at' => now()]);

        if (! $created) {
            return false;
        }

        $organisation = $task->project->organisation;
        $missing = $this->repositoriesOf($task)->reject(fn (ProjectRepository $repository) => $this->can($person, $repository));
        $this->audit->record($organisation, $person, 'task.access_requested', $task, ['repository_ids' => $missing->pluck('id')->all()]);

        foreach ($missing as $repository) {
            $administrators = User::query()
                ->whereIn('id', DB::table('repository_access')->where('project_repository_id', $repository->id)->where('permission', 'admin')->where('allowed', true)->select('user_id'))
                ->whereIn('id', $organisation->members()->select('users.id'))
                ->get();

            // Whoever invited them can see the task, so they may be told which repository it is too.
            $people = $administrators->push($this->inviter($task, $person))->filter()->unique('id')
                ->filter(fn (User $each) => $each->id !== $person->id && $this->can($each, $repository));

            foreach ($people as $each) {
                try {
                    $each->notify(new TaskAccessRequestedNotification($person, $repository, $administrators->contains('id', $each->id)));
                } catch (Throwable $e) {
                    Log::warning('Could not email about a request for repository access', ['repository_id' => $repository->id, 'error' => $e->getMessage()]);
                }
            }
        }

        return true;
    }

    /** Someone the task was shared with, or who started it, and who is still in the team. */
    public function invited(Task $task, User $person): bool
    {
        return self::unrestricted(fn () => $task->involves($person));
    }

    public function inviter(Task $task, User $person): ?User
    {
        $addedBy = DB::table('task_collaborators')->where('task_id', $task->id)->where('user_id', $person->id)->value('added_by');

        return $addedBy ? User::find($addedBy) : null;
    }

    public function hasRequested(Task $task, User $person): bool
    {
        return DB::table('task_access_requests')->where('task_id', $task->id)->where('user_id', $person->id)->exists();
    }

    private function reads(?string $permission): bool
    {
        return $permission !== null && $permission !== 'none';
    }

    /** @return Collection<int, ProjectRepository> */
    private function repositories(Organisation $organisation): Collection
    {
        return self::unrestricted(fn () => ProjectRepository::query()
            ->whereIn('project_id', $organisation->projects()->select('id'))
            ->with('installation', 'project')
            ->get());
    }
}
