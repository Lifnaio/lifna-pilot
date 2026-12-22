<?php

namespace App\Services\Tasks;

use App\Models\Task;
use App\Models\TaskPlan;
use App\Models\User;
use App\Notifications\PlanReviewRequestedNotification;
use App\Services\AuditLogger;
use App\Services\Repositories\RepositoryAccess;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Asking one teammate to review the plan waiting for approval. Only people who may approve plans and can read
 * every repository the task works on can be asked: access is checked before, never after (decided 19 Dec).
 */
class PlanReviewers
{
    public function __construct(
        private readonly RepositoryAccess $access,
        private readonly TaskCollaborators $collaborators,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Teammates who could be asked, each with whether they can be and why not.
     *
     * @return Collection<int, array{user: User, allowed: bool, note: string}>
     */
    public function candidates(Task $task, User $actor): Collection
    {
        $organisation = $task->project->organisation;
        $repositories = $task->repositories->isNotEmpty() ? $task->repositories : collect([$task->repository])->filter();

        return $organisation->members()->orderBy('name')->get()
            ->reject(fn (User $user) => $user->is($actor))
            ->filter(fn (User $user) => $organisation->canApprovePlans($user))
            ->map(function (User $user) use ($repositories) {
                $missing = $repositories->first(fn ($repository) => ! $this->access->can($user, $repository));

                return [
                    'user' => $user,
                    'allowed' => $missing === null,
                    'note' => $missing === null
                        ? 'May approve plans · can access '.($repositories->count() === 1 ? 'the repository' : 'all '.$repositories->count().' repositories')
                        : "No access to {$missing->full_name}. Its administrators can grant it. Pilot can't.",
                ];
            })
            ->values();
    }

    public function ask(TaskPlan $plan, User $actor, User $reviewer): void
    {
        $task = $plan->task;

        if ($plan->status !== TaskPlan::STATUS_PROPOSED || $task->plans()->max('version') !== $plan->version) {
            throw new InvalidArgumentException('That plan is no longer waiting for approval.');
        }

        $candidate = $this->candidates($task, $actor)->first(fn (array $c) => $c['user']->is($reviewer));

        // Someone outside the team gets the same answer as someone who may not approve, so ids can't be probed.
        if ($candidate === null) {
            throw new InvalidArgumentException('That person can\'t approve plans on this team.');
        }
        if (! $candidate['allowed']) {
            throw new InvalidArgumentException($candidate['note']);
        }

        DB::transaction(function () use ($task, $plan, $actor, $reviewer): void {
            $task->update(['plan_reviewer_id' => $reviewer->id]);
            if ($reviewer->id !== $task->created_by && ! $task->collaborators()->whereKey($reviewer->id)->exists()) {
                $task->collaborators()->attach($reviewer->id, ['added_by' => $actor->id]);
            }
            $this->audit->record($task->project->organisation, $actor, 'task.plan_review_requested', $plan, ['task_id' => $task->id, 'version' => $plan->version, 'reviewer_id' => $reviewer->id]);
        });

        if (! $reviewer->email_review_requests) {
            return;
        }

        try {
            $reviewer->notify(new PlanReviewRequestedNotification($plan, $actor));
        } catch (Throwable $e) {
            Log::warning('Could not email a plan reviewer', ['task_id' => $task->id, 'error' => $e->getMessage()]);
        }
    }
}
