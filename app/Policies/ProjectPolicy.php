<?php

namespace App\Policies;

use App\Models\Project;
use App\Models\User;

class ProjectPolicy
{
    public function view(User $user, Project $project): bool
    {
        return $project->organisation->roleOf($user) !== null;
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

    public function review(User $user, Project $project): bool
    {
        return (bool) $project->organisation->roleOf($user)?->canReview();
    }
}
