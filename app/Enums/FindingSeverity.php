<?php

namespace App\Enums;

enum FindingSeverity: string
{
    case Critical = 'critical';
    case High = 'high';
    case Medium = 'medium';
    case Low = 'low';
    case Unknown = 'unknown';

    public function label(): string
    {
        return ucfirst($this->value);
    }

    public function tone(): string
    {
        return match ($this) {
            self::Critical, self::High => 'danger',
            self::Medium => 'warning',
            default => 'neutral',
        };
    }

    /** Lower is worse, for sorting. */
    public function rank(): int
    {
        return array_search($this, self::cases(), true);
    }

    public function isUrgent(): bool
    {
        return $this === self::Critical || $this === self::High;
    }
}
