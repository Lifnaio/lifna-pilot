<?php

namespace App\Services\Workflows;

/**
 * The starting points the workflow library offers. A template is only a set of options: once a
 * workflow is made from one it is the team's own, and later changes to a template never reach it.
 */
final class WorkflowTemplates
{
    public const CUSTOM = 'custom';

    /** @return array<string, array{name: string, description: string, icon: string, settings: WorkflowSettings}> */
    public static function all(): array
    {
        return [
            'standard' => [
                'name' => 'Standard development',
                'description' => 'Plan, approve, build, review and test a preview before people merge.',
                'icon' => 'lucide:git-pull-request',
                'settings' => new WorkflowSettings,
            ],
            'security' => [
                'name' => 'Security updates',
                'description' => 'Find vulnerable dependencies, plan the remediation, update, test and hand over for human review.',
                'icon' => 'lucide:shield-check',
                'settings' => new WorkflowSettings(answerReviews: true, checkFixLimit: 3, securityTickets: 'suggest', securityScan: 'weekly'),
            ],
            'dependencies' => [
                'name' => 'Dependency maintenance',
                'description' => 'Routine package updates with more room to fix failing checks, tested after merging.',
                'icon' => 'lucide:package',
                'settings' => new WorkflowSettings(uatBeforeMerge: false, checkFixLimit: 5),
            ],
            'bugs' => [
                'name' => 'Bug fixes',
                'description' => 'Reads the live site while planning and is tested on a preview before merging.',
                'icon' => 'lucide:bug',
                'settings' => new WorkflowSettings(liveSite: true),
            ],
            'uat-before' => [
                'name' => 'UAT before merge',
                'description' => 'Someone tests a preview of the pull request before it can be merged.',
                'icon' => 'lucide:flask-conical',
                'settings' => new WorkflowSettings(uat: true, uatBeforeMerge: true),
            ],
            'uat-after' => [
                'name' => 'UAT after merge',
                'description' => 'People merge first, then test on a shared test site.',
                'icon' => 'lucide:flask-round',
                'settings' => new WorkflowSettings(uat: true, uatBeforeMerge: false),
            ],
            'investigation' => [
                'name' => 'Investigation only',
                'description' => 'Pilot reads the code and reports back. No code is written and no pull request is opened.',
                'icon' => 'lucide:search',
                'settings' => new WorkflowSettings(answerReviews: false, fixFailedChecks: false, resolveConflicts: false, uat: false, build: false),
            ],
            self::CUSTOM => [
                'name' => 'Custom',
                'description' => 'Start from your team default and change any step.',
                'icon' => 'lucide:sliders-horizontal',
                'settings' => new WorkflowSettings,
            ],
        ];
    }

    public static function has(string $key): bool
    {
        return isset(self::all()[$key]);
    }
}
