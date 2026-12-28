<?php

namespace App\Enums;

/** What sort of problem it is, which decides whether a code change is the right answer. */
enum FindingKind: string
{
    case Code = 'code';
    case Content = 'content';
    case Infrastructure = 'infrastructure';
    case Configuration = 'configuration';
    case Business = 'business';
    case FalsePositive = 'false_positive';
    case Opportunity = 'opportunity';

    public function label(): string
    {
        return match ($this) {
            self::Code => 'Application code',
            self::Content => 'Content',
            self::Infrastructure => 'Infrastructure',
            self::Configuration => 'Configuration',
            self::Business => 'Business or operational',
            self::FalsePositive => 'False positive',
            self::Opportunity => 'Improvement',
        };
    }

    /** Only these are offered as a development task. The rest get an investigation, which never opens a pull request. */
    public function mayNeedCode(): bool
    {
        return in_array($this, [self::Code, self::Configuration, self::Opportunity], true);
    }

    public function advice(): string
    {
        return match ($this) {
            self::Code => 'This looks like a code problem, so a development task is the usual next step.',
            self::Configuration => 'This looks like configuration kept in the repository, so a small development task may fix it.',
            self::Opportunity => 'Nothing is broken. Create a task if the improvement is worth making.',
            self::Content => 'An editor can fix this on the site. It doesn\'t need a code change.',
            self::Infrastructure => 'This is for whoever runs the hosting. It probably doesn\'t need a code change.',
            self::Business => 'The figures alone don\'t say what caused this. Investigate before changing any code.',
            self::FalsePositive => 'This was expected, so nothing needs to change.',
        };
    }
}
