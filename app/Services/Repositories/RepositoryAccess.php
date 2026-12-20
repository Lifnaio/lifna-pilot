<?php

namespace App\Services\Repositories;

use App\Models\Organisation;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\User;
use App\Notifications\TaskAccessRequestedNotification;
use App\Services\AuditLogger;
use App\Services\GitHub\GitHubApp;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Who may see a repository and the tasks that touch it (A49). A team either shares every
 * repository with all its members, as Pilot always has, or follows GitHub: then a person sees a
 * repository only while GitHub says they can read it, and a task only when that holds for every
 * repository it works on. Pilot never grants repository access itself; owners and admins included.
 *
 * GitLab repositories stay shared with the team: Pilot has no confirmed GitLab identity for a
 * person to ask GitLab about.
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

    public function __construct(private readonly GitHubApp $github, private readonly AuditLogger $audit) {}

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

    public function follows(Organisation $organisation): bool
    {
        return $organisation->repository_access === self::MODE_PROVIDER;
    }

    /** @throws InvalidArgumentException when GitHub can't be asked, so turning this on can't lock a team out by accident */
    public function setMode(Organisation $organisation, User $actor, string $mode): void
    {
        if (! in_array($mode, [self::MODE_TEAM, self::MODE_PROVIDER], true) || $mode === $organisation->repository_access) {
            return;
        }

        if ($mode === self::MODE_PROVIDER && ! $this->github->isConfigured()) {
            throw new InvalidArgumentException('Pilot isn\'t connected to GitHub, so it can\'t ask who has access to a repository.');
        }

        $from = $organisation->repository_access;
        $organisation->forceFill(['repository_access' => $mode])->save();
        $this->audit->record($organisation, $actor, 'organisation.repository_access_changed', $organisation, ['from' => $from, 'to' => $mode]);

        if ($mode === self::MODE_PROVIDER) {
            $this->refresh($organisation);
        }
    }

    /**
     * Asks GitHub who can read each of the team's repositories and records the answer for every
     * member with a confirmed GitHub account. A repository GitHub can't answer for keeps what was
     * known, which then ages out.
     *
     * @return int repositories refreshed
     */
    public function refresh(Organisation $organisation): int
    {
        $members = $organisation->members()->whereNotNull('github_user_id')->get(['users.id', 'github_user_id']);
        $memberIds = $organisation->members()->pluck('users.id');
        $done = 0;

        foreach ($this->gitHubRepositories($organisation) as $repository) {
            $done += (int) $this->refreshRepository($repository, $members, $memberIds);
        }

        return $done;
    }

    /** A repository just added to a team that follows GitHub: ask at once, so whoever added it can see it. */
    public function added(ProjectRepository $repository): void
    {
        $organisation = $repository->project->organisation;

        if ($this->follows($organisation) && $repository->provider === ProjectRepository::PROVIDER_GITHUB && $repository->installation) {
            $this->refreshRepository($repository, $organisation->members()->whereNotNull('github_user_id')->get(['users.id', 'github_user_id']), $organisation->members()->pluck('users.id'));
        }
    }

    /**
     * @param  Collection<int, User>  $members  the team's members with a confirmed GitHub account
     * @param  Collection<int, int>  $memberIds
     */
    private function refreshRepository(ProjectRepository $repository, Collection $members, Collection $memberIds): bool
    {
        try {
            $people = collect($this->github->collaborators($repository->installation->installation_id, $repository->full_name))->keyBy('id');
        } catch (Throwable $e) {
            Log::warning('Could not ask GitHub who has access to a repository', ['repository_id' => $repository->id, 'error' => $e->getMessage()]);

            return false;
        }

        $rows = $members->map(function (User $member) use ($people, $repository) {
            $permission = $people->get($member->github_user_id)['permission'] ?? null;

            return ['project_repository_id' => $repository->id, 'user_id' => $member->id, 'permission' => $permission, 'allowed' => $this->reads($permission), 'checked_at' => now()];
        });

        DB::transaction(function () use ($repository, $rows, $members): void {
            // Anyone without a confirmed GitHub account, or no longer in the team, has no grant.
            DB::table('repository_access')->where('project_repository_id', $repository->id)->whereNotIn('user_id', $members->pluck('id'))->delete();

            if ($rows->isNotEmpty()) {
                DB::table('repository_access')->upsert($rows->all(), ['project_repository_id', 'user_id'], ['permission', 'allowed', 'checked_at']);
            }
        });

        return true;
    }

    /** What Pilot last heard from GitHub. No network call, so lists and emails can ask freely. */
    public function can(User $user, ProjectRepository $repository): bool
    {
        $organisation = $repository->project->organisation;

        if ($organisation->roleOf($user) === null) {
            return false;
        }

        if (! $this->follows($organisation) || $repository->provider !== ProjectRepository::PROVIDER_GITHUB) {
            return true;
        }

        return DB::table('repository_access')
            ->where('project_repository_id', $repository->id)->where('user_id', $user->id)->where('allowed', true)
            ->where('checked_at', '>=', now()->subHours(self::MAX_AGE_HOURS))
            ->exists();
    }

    /** As can(), but asks GitHub again when the answer is more than a few minutes old. Used when a task is opened. */
    public function verify(User $user, ProjectRepository $repository): bool
    {
        $organisation = $repository->project->organisation;

        if ($organisation->roleOf($user) === null) {
            return false;
        }

        if (! $this->follows($organisation) || $repository->provider !== ProjectRepository::PROVIDER_GITHUB) {
            return true;
        }

        $row = DB::table('repository_access')->where('project_repository_id', $repository->id)->where('user_id', $user->id)->first();

        if ($row && now()->parse($row->checked_at)->gte(now()->subMinutes(self::VERIFY_AFTER_MINUTES))) {
            return (bool) $row->allowed;
        }

        // No confirmed GitHub account means there is nobody to ask GitHub about.
        if ($user->github_user_id === null || $user->github_username === null || ! $repository->installation) {
            return false;
        }

        try {
            $answer = $this->github->collaboratorAccess($repository->installation->installation_id, $repository->full_name, $user->github_username);
        } catch (Throwable $e) {
            // An outage is not a refusal: keep what was known, which ages out, rather than record "no".
            Log::warning('Could not ask GitHub about one person\'s access', ['repository_id' => $repository->id, 'error' => $e->getMessage()]);

            return $row && $row->allowed && now()->parse($row->checked_at)->gte(now()->subHours(self::MAX_AGE_HOURS));
        }

        $permission = $answer && $answer['id'] === $user->github_user_id ? $answer['permission'] : null;

        DB::table('repository_access')->upsert(
            [['project_repository_id' => $repository->id, 'user_id' => $user->id, 'permission' => $permission, 'allowed' => $this->reads($permission), 'checked_at' => now()]],
            ['project_repository_id', 'user_id'], ['permission', 'allowed', 'checked_at'],
        );

        return $this->reads($permission);
    }

    /** @return Collection<int, ProjectRepository> every repository the task works on, whoever is asking */
    public function repositoriesOf(Task $task): Collection
    {
        return self::unrestricted(fn () => ProjectRepository::query()
            ->where(fn ($query) => $query->whereKey($task->project_repository_id)
                ->orWhereIn('id', DB::table('task_repositories')->where('task_id', $task->id)->select('project_repository_id')))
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
    private function gitHubRepositories(Organisation $organisation): Collection
    {
        return self::unrestricted(fn () => ProjectRepository::query()
            ->whereIn('project_id', $organisation->projects()->select('id'))
            ->where('provider', ProjectRepository::PROVIDER_GITHUB)
            ->whereNotNull('github_installation_id')
            ->with('installation')
            ->get());
    }
}
