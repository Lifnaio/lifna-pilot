<?php

namespace App\Services\Workflows;

use App\Models\JiraProjectLink;

/**
 * Follows an example task through a workflow, from pickup to done: what Pilot does, what people decide and what changes in Jira.
 * It only describes settings. Nothing here starts a task or writes to Jira.
 */
final class WorkflowOverview
{
    public const PILOT = 'Pilot';

    public const PERSON = 'A person';

    public const JIRA = 'Jira';

    public const GIT = 'GitHub or GitLab';

    private const TRIGGERS = [
        JiraProjectLink::STAGE_PICKED_UP => 'When it is picked up',
        JiraProjectLink::STAGE_PLAN_APPROVED => 'Once the plan is approved',
        JiraProjectLink::STAGE_PR_OPENED => 'When the pull request opens',
        JiraProjectLink::STAGE_UAT => 'When someone presses Move to UAT',
        JiraProjectLink::STAGE_TESTED => 'When testing passes',
        JiraProjectLink::STAGE_MERGED => 'When it is merged',
    ];

    /** Which question in the wizard sets each Jira step. */
    public const STEPS = [
        JiraProjectLink::STAGE_PICKED_UP => 'plan', JiraProjectLink::STAGE_PLAN_APPROVED => 'plan', JiraProjectLink::STAGE_PR_OPENED => 'followups',
        JiraProjectLink::STAGE_UAT => 'uat', JiraProjectLink::STAGE_TESTED => 'uat', JiraProjectLink::STAGE_MERGED => 'merge',
    ];

    /**
     * @param  JiraProjectLink|null  $link  the Jira project the example ticket is from, or null for a task without a ticket
     * @param  list<array{id: string, name: string}>|null  $statuses  that project's own statuses, or null when Jira couldn't be read
     * @return list<array{title: string, rows: list<array{key: string, who: string, icon: string, text: string, how: ?string, step: ?string, off: bool, problem: bool}>}>
     */
    public static function lanes(WorkflowSettings $settings, ?JiraProjectLink $link = null, ?array $statuses = null): array
    {
        $jira = fn (string $event): array => self::jira($settings, $link, $statuses, $event);
        $approvals = [1 => 'One person approves the plan', 2 => 'Two people approve the plan', 3 => 'Three people approve the plan'][$settings->planApprovals];
        $daily = $settings->securityScan === 'daily';

        $plan = [
            ...($settings->build ? [self::row('scan', self::PILOT, 'lucide:shield-check', $daily ? 'Checks for vulnerable packages every day and starts a task for what it finds' : 'No daily security check. Someone can still start one by hand', 'scan',
                how: $daily ? ['suggest' => 'Asks before making a Jira ticket', 'create' => 'Makes a Jira ticket by itself', 'none' => 'Makes no Jira ticket'][$settings->securityTickets] : null, off: ! $daily)] : []),
            self::row('start', self::PERSON, 'lucide:user-round', $link ? "Picks up a {$link->jira_project_key} ticket, or describes the work" : 'Describes the work, or picks up a ticket'),
            ...$jira(JiraProjectLink::STAGE_PICKED_UP),
            self::row('plan', self::PILOT, 'lucide:clipboard-list', ($settings->liveSite ? 'Reads the code and the live site' : 'Reads the code').', asks what it needs to know and writes a plan', 'plan'),
            self::row('approval', self::PERSON, 'lucide:clipboard-check', $approvals, 'plan', how: 'No code is written before this'),
            ...$jira(JiraProjectLink::STAGE_PLAN_APPROVED),
        ];

        if (! $settings->build) {
            return [
                ['title' => 'Plan', 'rows' => $plan],
                ['title' => 'Done', 'rows' => [self::row('done', self::PILOT, 'lucide:circle-check', 'The task is done once the plan is approved. No code is written and no pull request opens', 'build')]],
            ];
        }

        $may = array_keys(array_filter([
            'answers reviews' => $settings->answerReviews,
            "fixes failed checks ({$settings->checkFixLimit} ".($settings->checkFixLimit === 1 ? 'try' : 'tries').')' => $settings->fixFailedChecks,
            'resolves conflicts' => $settings->resolveConflicts,
        ]));
        $testing = $settings->uat ? [
            self::row('uat', self::PERSON, 'lucide:flask-conical', $settings->uatBeforeMerge ? 'Tests a preview of the change and records a pass or a fail' : 'Tests the merged change and records a pass or a fail', 'uat',
                how: 'A fail goes back to Pilot to plan a fix'),
            ...$jira(JiraProjectLink::STAGE_UAT),
            ...$jira(JiraProjectLink::STAGE_TESTED),
        ] : [self::row('uat', self::PERSON, 'lucide:flask-conical', 'No testing step', 'uat', off: true)];

        return [
            ['title' => 'Plan', 'rows' => $plan],
            ['title' => 'Implement', 'rows' => [
                self::row('build', self::PILOT, 'lucide:hammer', 'Writes the change on its own branch and opens a pull request', 'build'),
                ...$jira(JiraProjectLink::STAGE_PR_OPENED),
                self::row('followups', self::PILOT, 'lucide:message-square-code', $may === [] ? 'Reports activity on the pull request, and acts only when asked'
                    : 'While it is open, '.collect($may)->join(', ', ' and '), 'followups', off: $may === []),
            ]],
            ['title' => 'Awaiting feedback', 'rows' => [
                self::row('checks', self::GIT, 'lucide:list-checks', 'Runs your own checks on the pull request'),
                self::row('review', self::PERSON, 'lucide:eye', 'Reviews the pull request'),
                ...($settings->uatBeforeMerge || ! $settings->uat ? $testing : []),
                self::row('merge', self::PERSON, 'lucide:git-merge', 'Merges it. Pilot never merges or deploys'),
                ...$jira(JiraProjectLink::STAGE_MERGED),
                ...($settings->uatBeforeMerge || ! $settings->uat ? [] : $testing),
            ]],
            ['title' => 'Done', 'rows' => [
                self::row('done', self::PILOT, 'lucide:circle-check', $settings->uat && ! $settings->uatBeforeMerge ? 'The task is done once it is merged and someone has recorded a pass' : 'The task is done once every pull request is merged'),
            ]],
        ];
    }

    /**
     * The same rows with what the published version said, where it differs.
     *
     * @param  list<array{title: string, rows: list<array<string, mixed>>}>  $lanes
     * @param  list<array{title: string, rows: list<array<string, mixed>>}>  $published
     * @return list<array{title: string, rows: list<array<string, mixed>>}>
     */
    public static function compared(array $lanes, array $published): array
    {
        $line = fn (array $row) => $row['text'].($row['how'] ? '. '.$row['how'] : '');
        $before = collect($published)->flatMap(fn ($lane) => $lane['rows'])->mapWithKeys(fn ($row) => [$row['key'] => $line($row)]);

        return array_map(fn (array $lane) => [...$lane, 'rows' => array_map(fn (array $row) => [
            ...$row,
            'was' => $before->get($row['key']) === $line($row) ? null : ($before->has($row['key']) ? 'Changed. Was: '.$before[$row['key']] : 'Added'),
        ], $lane['rows'])], $lanes);
    }

    /**
     * @param  list<array{id: string, name: string}>|null  $statuses
     * @return list<array<string, mixed>>
     */
    private static function jira(WorkflowSettings $settings, ?JiraProjectLink $link, ?array $statuses, string $event): array
    {
        $rules = $link?->following($settings);
        $target = $rules?->statusFor($event);
        $names = array_column($statuses ?? [], 'name', 'id');
        $gone = $target !== null && $statuses !== null && ! isset($names[$target]);
        $move = $target === null ? null : ($gone ? "a status {$link->jira_project_key} no longer has" : ($names[$target] ?? 'the status you chose'));
        $asks = $rules && ! $rules->movesAutomatically($event) && ! in_array($event, JiraSteps::PRESSED, true);
        $rows = [];

        if ($move !== null || $rules?->assignsAt($event)) {
            $does = array_filter([$move !== null ? "moves the ticket to {$move}" : null, $rules->assignsAt($event) ? 'assigns it to whoever picked it up' : null]);
            $rows[] = self::row("jira-{$event}-move", self::JIRA, 'lucide:ticket', self::TRIGGERS[$event].', '.implode(' and ', $does), self::STEPS[$event],
                how: $gone ? 'Choose another status' : ($event === JiraProjectLink::STAGE_UAT ? null : ($asks ? 'Asks someone first' : 'Automatic, unless the ticket was moved somewhere unexpected')), problem: $gone);
        }

        if ($rules?->commentsAt($event)) {
            $rows[] = self::row("jira-{$event}-comment", self::JIRA, 'lucide:message-square', self::TRIGGERS[$event].', comments with '.JiraSteps::COMMENTS[$event], self::STEPS[$event],
                how: $event === JiraProjectLink::STAGE_UAT ? null : ($rules->commentsAutomatically($event) ? 'Automatic' : 'Asks someone first'));
        }

        return $rows;
    }

    /** @return array{key: string, who: string, icon: string, text: string, how: ?string, step: ?string, off: bool, problem: bool} */
    private static function row(string $key, string $who, string $icon, string $text, ?string $step = null, ?string $how = null, bool $off = false, bool $problem = false): array
    {
        return compact('key', 'who', 'icon', 'text', 'how', 'step', 'off', 'problem');
    }
}
