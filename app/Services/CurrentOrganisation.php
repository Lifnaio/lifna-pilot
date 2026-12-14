<?php

namespace App\Services;

use App\Models\Organisation;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Collection;

class CurrentOrganisation
{
    private const SESSION_KEY = 'current_organisation_id';

    public function __construct(private readonly Session $session) {}

    public function for(User $user): ?Organisation
    {
        $id = $this->session->get(self::SESSION_KEY);

        // Re-check membership on every request: the user may have been removed since they switched.
        $organisation = $id ? $user->organisations()->whereKey($id)->first() : null;

        return $organisation ?? $this->available($user)->first();
    }

    /**
     * The workspaces to offer, personal first. An empty personal workspace is left out once the person
     * is in a team, so invited members who got one before A5 changed land in their team instead.
     *
     * @return Collection<int, Organisation>
     */
    public function available(User $user): Collection
    {
        $organisations = $user->organisations()->withCount('projects')->orderByDesc('personal')->orderBy('name')->get();
        $inATeam = $organisations->contains(fn (Organisation $organisation) => ! $organisation->personal);

        return $organisations
            ->reject(fn (Organisation $organisation) => $inATeam && $organisation->personal && $organisation->projects_count === 0)
            ->values();
    }

    public function switch(User $user, Organisation $organisation): void
    {
        if (! $user->organisations()->whereKey($organisation->id)->exists()) {
            throw new AuthorizationException('You are not a member of that organisation.');
        }

        $this->session->put(self::SESSION_KEY, $organisation->id);
    }
}
