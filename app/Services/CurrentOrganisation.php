<?php

namespace App\Services;

use App\Models\Organisation;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;

class CurrentOrganisation
{
    private const SESSION_KEY = 'current_organisation_id';

    public function __construct(private readonly Session $session) {}

    public function for(User $user): ?Organisation
    {
        $id = $this->session->get(self::SESSION_KEY);

        // Re-check membership on every request: the user may have been removed since they switched.
        $organisation = $id ? $user->organisations()->whereKey($id)->first() : null;

        return $organisation ?? $user->organisations()->orderByDesc('personal')->orderBy('organisations.id')->first();
    }

    public function switch(User $user, Organisation $organisation): void
    {
        if (! $user->organisations()->whereKey($organisation->id)->exists()) {
            throw new AuthorizationException('You are not a member of that organisation.');
        }

        $this->session->put(self::SESSION_KEY, $organisation->id);
    }
}
