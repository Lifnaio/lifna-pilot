<?php

namespace App\Enums;

/** How one check stands on one site. Only a check that ran and found nothing is ever healthy. */
enum MonitorState: string
{
    case Healthy = 'healthy';
    case Degraded = 'degraded';
    case Unknown = 'unknown';
    case Disconnected = 'disconnected';
    case Unsupported = 'unsupported';
    case Paused = 'paused';
    case NotConfigured = 'not_configured';

    public function label(): string
    {
        return match ($this) {
            self::NotConfigured => 'Not set up',
            self::Degraded => 'Needs attention',
            self::Unsupported => 'Not supported',
            default => ucfirst($this->value),
        };
    }

    public function tone(): string
    {
        return match ($this) {
            self::Healthy => 'success',
            self::Degraded => 'warning',
            self::Disconnected => 'danger',
            self::Unknown => 'neutral',
            default => 'pending',
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::Healthy => 'lucide:circle-check',
            self::Degraded => 'lucide:triangle-alert',
            self::Unknown => 'lucide:circle-help',
            self::Disconnected => 'lucide:unplug',
            self::Unsupported => 'lucide:ban',
            self::Paused => 'lucide:circle-pause',
            self::NotConfigured => 'lucide:circle-dashed',
        };
    }

    public function explanation(): string
    {
        return match ($this) {
            self::Healthy => 'The last check worked and found no problems.',
            self::Degraded => 'The last check worked and found something to look at.',
            self::Unknown => 'No successful check yet, so Pilot can\'t say how this stands.',
            self::Disconnected => 'The data source stopped answering. Earlier findings stay open until a check works again.',
            self::Unsupported => 'This site or its hosting doesn\'t provide what this check needs.',
            self::Paused => 'Someone paused this check. Nothing is being collected.',
            self::NotConfigured => 'Nobody has set this check up for this site.',
        };
    }

    /** Whether the check is bringing in data, which is what coverage counts. */
    public function isReporting(): bool
    {
        return $this === self::Healthy || $this === self::Degraded;
    }

    /**
     * The one word for several checks: the worst thing worth knowing first. Checks that aren't running never
     * hide behind a healthy one that is; the count beside it says how many report.
     *
     * @param  iterable<self>  $states
     */
    public static function overall(iterable $states): self
    {
        $states = collect($states);

        foreach ([self::Degraded, self::Disconnected, self::Unknown, self::Healthy, self::Paused, self::NotConfigured] as $state) {
            if ($states->contains($state)) {
                return $state;
            }
        }

        return $states->isEmpty() ? self::NotConfigured : self::Unsupported;
    }
}
