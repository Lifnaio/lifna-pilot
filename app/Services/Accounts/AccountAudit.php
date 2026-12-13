<?php

namespace App\Services\Accounts;

use App\Models\User;
use App\Services\AuditLogger;

/**
 * Account changes belong to the person, not to one team, and invited users may have no personal
 * organisation, so each team they belong to gets the event in its own trail.
 */
class AccountAudit
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** @param array<string, mixed> $metadata */
    public function record(User $user, string $action, array $metadata = []): void
    {
        foreach ($user->organisations()->get() as $organisation) {
            $this->audit->record($organisation, $user, $action, $user, $metadata);
        }
    }
}
