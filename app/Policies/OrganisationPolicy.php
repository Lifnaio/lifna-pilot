<?php

namespace App\Policies;

use App\Enums\OrganisationRole;
use App\Models\Organisation;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class OrganisationPolicy
{
    // Outsiders get a 404 rather than a 403 so ids can't be probed for existence.
    public function view(User $user, Organisation $organisation): Response
    {
        return $organisation->roleOf($user) !== null
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    public function manageMembers(User $user, Organisation $organisation): bool
    {
        return (bool) $organisation->roleOf($user)?->canManageMembers();
    }

    public function createProject(User $user, Organisation $organisation): bool
    {
        return (bool) $organisation->roleOf($user)?->canManageProjects();
    }

    public function manageIntegrations(User $user, Organisation $organisation): bool
    {
        return (bool) $organisation->roleOf($user)?->canManageProjects();
    }

    // Workflows decide what Pilot may do without asking, so they sit with the people who run the team.
    public function manageWorkflows(User $user, Organisation $organisation): bool
    {
        return (bool) $organisation->roleOf($user)?->canManageMembers();
    }

    // Spend and staff activity are for the people who run the team.
    public function viewReports(User $user, Organisation $organisation): bool
    {
        return (bool) $organisation->roleOf($user)?->canManageMembers();
    }

    // Revenue and customer figures are as sensitive as spend. Whether others may see them is an open decision (docs/decisions.md).
    public function viewBusinessMonitoring(User $user, Organisation $organisation): bool
    {
        return (bool) $organisation->roleOf($user)?->canManageMembers();
    }

    public function manageBilling(User $user, Organisation $organisation): bool
    {
        return $organisation->roleOf($user) === OrganisationRole::Owner;
    }

    public function delete(User $user, Organisation $organisation): bool
    {
        return $organisation->roleOf($user) === OrganisationRole::Owner;
    }
}
