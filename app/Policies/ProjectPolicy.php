<?php

namespace App\Policies;

use App\Models\Project;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class ProjectPolicy
{
    // Outsiders get a 404 rather than a 403 so ids can't be probed for existence.
    public function view(User $user, Project $project): Response
    {
        return $project->organisation->roleOf($user) !== null
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    public function update(User $user, Project $project): bool
    {
        return (bool) $project->organisation->roleOf($user)?->canManageProjects();
    }

    public function delete(User $user, Project $project): bool
    {
        return $this->update($user, $project);
    }

    public function createTask(User $user, Project $project): bool
    {
        return (bool) $project->organisation->roleOf($user)?->canCreateTasks();
    }

    public function approvePlan(User $user, Project $project): bool
    {
        $role = $project->organisation->roleOf($user);

        return $role !== null && $role->canReview() && $role->isAtLeast($project->organisation->approverRole());
    }

    public function review(User $user, Project $project): bool
    {
        return (bool) $project->organisation->roleOf($user)?->canReview();
    }
}
