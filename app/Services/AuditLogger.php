<?php

namespace App\Services;

use App\Models\AuditEvent;
use App\Models\Organisation;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class AuditLogger
{
    /** @param array<string, mixed> $metadata */
    public function record(Organisation $organisation, ?User $actor, string $action, ?Model $subject = null, array $metadata = []): AuditEvent
    {
        return $this->write($organisation, $actor, $action, $subject, $metadata);
    }

    /**
     * Events that belong to no team, such as granting super admin.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function recordPlatform(?User $actor, string $action, ?Model $subject = null, array $metadata = []): AuditEvent
    {
        return $this->write(null, $actor, $action, $subject, $metadata);
    }

    /** @param array<string, mixed> $metadata */
    private function write(?Organisation $organisation, ?User $actor, string $action, ?Model $subject, array $metadata): AuditEvent
    {
        return AuditEvent::create([
            'organisation_id' => $organisation?->id,
            'actor_id' => $actor?->id,
            'action' => $action,
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject?->getKey(),
            'metadata' => $metadata ?: null,
        ]);
    }
}
