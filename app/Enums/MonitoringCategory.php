<?php

namespace App\Enums;

/** What a finding is about. The first four are the sections of Monitoring; regressions come from Testing. */
enum MonitoringCategory: string
{
    case Security = 'security';
    case Operations = 'operations';
    case Website = 'website';
    case Business = 'business';
    case Testing = 'testing';

    public function label(): string
    {
        return ucfirst($this->value);
    }

    public function icon(): string
    {
        return match ($this) {
            self::Security => 'lucide:shield-check',
            self::Operations => 'lucide:server',
            self::Website => 'lucide:globe',
            self::Business => 'lucide:trending-up',
            self::Testing => 'lucide:flask-conical',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Security => 'Vulnerable packages, exposed credentials, security settings and unusual activity.',
            self::Operations => 'Queues, scheduled jobs, error logs, performance and availability.',
            self::Website => 'What visitors, search engines and assistive technology get from the site.',
            self::Business => 'Figures from the systems a business runs on. Optional, and only for sites that have them.',
            self::Testing => 'Regressions found by automated tests and browser journeys.',
        };
    }

    /** @return list<self> the sections of Monitoring */
    public static function sections(): array
    {
        return [self::Security, self::Operations, self::Website, self::Business];
    }
}
