<?php

namespace App\Enums;

/** Where a finding itself stands. The task that fixes it has its own status, which is always shown separately. */
enum FindingStatus: string
{
    case Open = 'open';
    case Acknowledged = 'acknowledged';
    case Investigating = 'investigating';
    case TaskCreated = 'task_created';
    case AwaitingVerification = 'awaiting_verification';
    case Resolved = 'resolved';
    case Snoozed = 'snoozed';
    case Dismissed = 'dismissed';

    public function label(): string
    {
        return match ($this) {
            self::TaskCreated => 'Task created',
            self::AwaitingVerification => 'Awaiting verification',
            default => ucfirst($this->value),
        };
    }

    public function tone(): string
    {
        return match ($this) {
            self::Open => 'warning',
            self::Investigating, self::TaskCreated => 'running',
            self::Acknowledged, self::AwaitingVerification => 'info',
            self::Resolved => 'success',
            self::Snoozed, self::Dismissed => 'pending',
        };
    }

    public function explanation(): string
    {
        return match ($this) {
            self::Open => 'Nobody has picked this up yet.',
            self::Acknowledged => 'Someone has seen this and nothing is being done yet.',
            self::Investigating => 'Pilot is looking into the cause.',
            self::TaskCreated => 'A task is under way. The task has its own status.',
            self::AwaitingVerification => 'The fix is finished. The next successful check decides whether this is resolved.',
            self::Resolved => 'A successful check confirmed the problem has gone.',
            self::Snoozed => 'Hidden from the inbox until the date below.',
            self::Dismissed => 'Someone decided this needs no action.',
        };
    }

    /** Whether it still belongs in the inbox. */
    public function isActive(): bool
    {
        return ! in_array($this, [self::Resolved, self::Snoozed, self::Dismissed], true);
    }

    /** Whether nobody has started on it, so it is waiting for a person. */
    public function needsAttention(): bool
    {
        return $this === self::Open || $this === self::Acknowledged;
    }
}
