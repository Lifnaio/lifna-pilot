<?php

namespace App\Services\Tasks;

use App\Enums\OrganisationRole;
use App\Models\Task;
use App\Models\User;
use App\Notifications\TaskReviewRestrictedNotification;
use App\Notifications\TaskSharedNotification;
use App\Services\AuditLogger;
use App\Services\Notifications\TaskPushes;
use App\Services\Repositories\RepositoryAccess;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Sharing a task with teammates. Collaborators can chat and answer the agent's questions like the
 * owner, but sharing grants nothing else: plan approval stays with the team's approvers (A19), and
 * Jira updates keep running as the person who picked the ticket up (A16).
 */
class TaskCollaborators
{
    public function __construct(private readonly AuditLogger $audit, private readonly RepositoryAccess $access, private readonly TaskPushes $pushes) {}

    /** The owner, anyone already on the task, and people who manage the team's projects can share it. */
    public function canShare(Task $task, User $actor): bool
    {
        // A task planned ahead has no owner until someone picks it up, and nobody works on it before then.
        if ($task->isWaitingForPickup()) {
            return false;
        }

        $role = $task->project->organisation->roleOf($actor);

        return $role !== null && ($role->canManageProjects() || ($role->canCreateTasks() && $task->involves($actor)));
    }

    /**
     * Collaborators who are still in the team, so someone who left drops off without anyone tidying up.
     *
     * @return Collection<int, User>
     */
    public function current(Task $task): Collection
    {
        $memberIds = $task->project->organisation->members()->pluck('users.id');

        return $task->collaborators()->whereIn('users.id', $memberIds)->orderBy('name')->get();
    }

    /**
     * Teammates who could be added. Reviewers can be, so a client can answer questions on one task
     * (they stay a free seat, A21); viewers are read only.
     *
     * @return Collection<int, User>
     */
    public function candidates(Task $task): Collection
    {
        $taken = $task->collaborators()->pluck('users.id')->push($task->created_by);

        return $task->project->organisation->members()
            ->wherePivotIn('role', array_map(fn (OrganisationRole $role) => $role->value, $this->eligibleRoles()))
            ->whereNotIn('users.id', $taken)
            ->orderBy('name')
            ->get();
    }

    /** Whether this person can read every repository the task works on, by what GitHub last said. */
    public function canOpen(Task $task, User $person): bool
    {
        return $this->access->canSeeTask($person, $task);
    }

    public function add(Task $task, User $actor, User $person, ?string $note = null): void
    {
        $this->assertCanShare($task, $actor);
        $role = $task->project->organisation->roleOf($person);

        // Someone from another team gets the same answer as an unknown id, so ids can't be probed.
        if ($role === null) {
            throw new InvalidArgumentException('That person isn\'t in this team.');
        }

        if (! in_array($role, $this->eligibleRoles(), true)) {
            throw new InvalidArgumentException("{$person->name} is a viewer, so they can only read tasks. Change their role under Members first.");
        }

        if ($person->id === $task->created_by || $task->collaborators()->whereKey($person->id)->exists()) {
            throw new InvalidArgumentException("{$person->name} is already on this task.");
        }

        $task->collaborators()->attach($person->id, ['added_by' => $actor->id]);
        $this->audit->record($task->project->organisation, $actor, 'task.collaborator_added', $task, array_filter(['user_id' => $person->id, 'restricted' => ! $this->access->canSeeTask($person, $task)]));

        $this->email($task, $actor, $person, $note, added: true);
    }

    /** Sharing or a note has happened either way, so a mail outage mustn't undo it or show an error. */
    public function email(Task $task, User $actor, User $person, ?string $note, bool $added): void
    {
        $this->pushes->shared($task, $actor, $person, $added);

        // Being added or mentioned is someone asking for a look, so it follows the review requests switch.
        if (! $person->email_review_requests) {
            return;
        }

        try {
            // Someone who can't see every repository the task works on is told who invited them and nothing more.
            if (! $this->access->canSeeTask($person, $task)) {
                $person->notify(new TaskReviewRestrictedNotification($task, $actor));

                return;
            }

            $person->notify(new TaskSharedNotification($task, $actor, $note, $added));
        } catch (Throwable $e) {
            Log::warning('Could not email someone about a task', ['task_id' => $task->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Everyone who could be @mentioned on the task: people already on it and people who could be added.
     *
     * @return Collection<int, User>
     */
    public function mentionable(Task $task): Collection
    {
        return $task->project->organisation->members()
            ->wherePivotIn('role', array_map(fn (OrganisationRole $role) => $role->value, $this->eligibleRoles()))
            ->orderBy('name')
            ->get();
    }

    public function remove(Task $task, User $actor, User $person): void
    {
        // Anyone can take themselves off a task; taking someone else off needs the right to share it.
        if ($actor->id !== $person->id) {
            $this->assertCanShare($task, $actor);
        }

        if (! $task->collaborators()->whereKey($person->id)->exists()) {
            throw new InvalidArgumentException('That person isn\'t on this task.');
        }

        $task->collaborators()->detach($person->id);
        $this->audit->record($task->project->organisation, $actor, 'task.collaborator_removed', $task, ['user_id' => $person->id]);
    }

    /** @return list<OrganisationRole> */
    private function eligibleRoles(): array
    {
        return array_values(array_filter(OrganisationRole::cases(), fn (OrganisationRole $role) => $role->canReview()));
    }

    private function assertCanShare(Task $task, User $actor): void
    {
        if (! $this->canShare($task, $actor)) {
            throw new InvalidArgumentException('Only the people on this task and team admins can change who it\'s shared with.');
        }
    }
}
