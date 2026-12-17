<?php

namespace App\Policies;

use App\Enums\OrganisationRole;
use App\Models\Task;
use App\Models\User;

class TaskPolicy
{
    /**
     * Owners, admins and developers chat on any task in the team. A reviewer chats only on tasks
     * they were added to, so a client can answer the agent's questions without starting work.
     */
    public function chat(User $user, Task $task): bool
    {
        $role = $task->project->organisation->roleOf($user);

        return $role !== null && ($role->canCreateTasks() || ($role === OrganisationRole::Reviewer && $task->involves($user)));
    }

    /** Archiving only tidies a task away, so anyone who can start tasks may do it and undo it. */
    public function archive(User $user, Task $task): bool
    {
        return $task->project->organisation->roleOf($user)?->canCreateTasks() ?? false;
    }
}
