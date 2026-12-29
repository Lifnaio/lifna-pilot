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

    /** What has to happen before a row does. Null where Pilot or a service simply carries on. */
    public const AUTOMATIC = 'automatic';

    public const ASKS = 'asks';

    public const DECIDES = 'person';

    public const MODES = [self::AUTOMATIC => 'Automatic', self::ASKS => 'Asks someone first', self::DECIDES => 'A person does this'];

    /** The moments a workflow can act on a ticket at, in words. */
    public const TRIGGERS = [
        JiraProjectLink::STAGE_PICKED_UP => 'When it is picked up',
        JiraProjectLink::STAGE_PLAN_APPROVED => 'Once the plan is approved',
        JiraProjectLink::STAGE_PR_OPENED => 'When the pull request opens',
        JiraProjectLink::STAGE_UAT => 'When someone presses Move to UAT',
        JiraProjectLink::STAGE_TESTED => 'When testing passes',
        JiraProjectLink::STAGE_MERGED => 'When it is merged',
    ];

    /**
     * @param  JiraProjectLink|null  $link  the Jira project the example ticket is from, or null for a task without a ticket
     * @param  list<array{id: string, name: string}>|null  $statuses  that project's own statuses, or null when Jira couldn't be read
     * @return list<array{title: string, rows: list<array{key: string, who: string, icon: string, text: string, how: ?string, step: ?string, off: bool, problem: bool, mode: ?string}>}>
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
     * The rules people ask about first: who approves, what is tested, what a merge waits for and when a task counts as done.
     * "step" is the stage in the wizard that sets it, where one does.
     *
     * @return list<array{title: string, icon: string, text: string, step: ?string}>
     */
    public static function glance(WorkflowSettings $settings): array
    {
        $approvals = [1 => 'One person approves', 2 => 'Two different people approve', 3 => 'Three different people approve'][$settings->planApprovals];
        $tickets = ['suggest' => 'asks before making a Jira ticket', 'create' => 'makes a Jira ticket by itself', 'none' => 'makes no Jira ticket'][$settings->securityTickets];

        $follows = array_keys(array_filter(['answers reviews' => $settings->answerReviews, 'fixes failed checks' => $settings->fixFailedChecks, 'resolves conflicts' => $settings->resolveConflicts]));

        return [
            ['title' => 'Plan approval', 'step' => 'plan', 'icon' => 'lucide:clipboard-check', 'text' => "{$approvals} every plan. Pilot writes no code before that."],
            ['title' => 'Build', 'step' => 'build', 'icon' => 'lucide:hammer', 'text' => $settings->build ? 'Pilot writes the change and opens a pull request.' : 'Stops at the plan. No code is written.'],
            ...($settings->build ? [
                ['title' => 'Pull request', 'step' => 'followups', 'icon' => 'lucide:message-square-code', 'text' => $follows === [] ? 'Pilot only reports activity on it.' : 'While it is open, Pilot '.collect($follows)->join(', ', ' and ').'.'],
                ['title' => 'Testing', 'step' => 'uat', 'icon' => 'lucide:flask-conical', 'text' => match (true) {
                    ! $settings->uat => 'No testing step.',
                    $settings->uatBeforeMerge => 'A person tests a preview and records a pass before the merge. A new commit needs a new test.',
                    default => 'A person tests after the merge and records a pass or a fail.',
                }],
                ['title' => 'Merging', 'step' => null, 'icon' => 'lucide:git-merge', 'text' => 'Ready once checks aren\'t failing, there are no conflicts and every pull request is approved'.($settings->uat && $settings->uatBeforeMerge ? ', with testing passed' : '').'. A person merges.'],
                ['title' => 'Security checks', 'step' => 'scan', 'icon' => 'lucide:shield-check', 'text' => $settings->securityScan === 'daily' ? "Every day. Starts a task for what it finds and {$tickets}." : 'Only when someone starts one.'],
            ] : []),
            ['title' => 'Done when', 'step' => null, 'icon' => 'lucide:circle-check', 'text' => match (true) {
                ! $settings->build => 'The plan is approved. No code is written.',
                $settings->uat && ! $settings->uatBeforeMerge => 'Every pull request is merged and someone has recorded a pass.',
                default => 'Every pull request is merged.',
            }],
        ];
    }

    /**
     * What happens to each Jira project's tickets, with projects that are treated the same told about together.
     *
     * @param  iterable<JiraProjectLink>  $links
     * @param  array<string, list<array{id: string, name: string}>>  $statuses
     * @return list<array{keys: list<string>, steps: list<array{when: string, does: string, mode: string}>}>
     */
    public static function projects(WorkflowSettings $settings, iterable $links, array $statuses): array
    {
        $groups = [];

        foreach ($links as $link) {
            $steps = [];
            foreach (JiraSteps::order($settings) as $event) {
                foreach (self::jira($settings, $link, $statuses[$link->jira_project_key] ?? null, $event) as $row) {
                    [$when, $does] = explode(', ', $row['text'], 2);
                    // Said about several projects at once, so none is named.
                    $steps[] = ['when' => $when, 'does' => ucfirst(str_replace("a status {$link->jira_project_key} no longer has", 'a status Jira no longer has', $does)), 'mode' => $row['mode']];
                }
            }
            $groups[json_encode($steps)] ??= ['keys' => [], 'steps' => $steps];
            $groups[json_encode($steps)]['keys'][] = $link->jira_project_key;
        }

        return collect($groups)->sortByDesc(fn (array $group) => count($group['keys']))->values()->all();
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
        $line = fn (array $row) => collect([$row['text'], self::MODES[$row['mode']] ?? null, $row['how']])->filter()->join('. ');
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
            $rows[] = self::row("jira-{$event}-move", self::JIRA, 'lucide:ticket', self::TRIGGERS[$event].', '.implode(' and ', $does), 'jira',
                how: $gone ? 'Choose another status' : ($asks || $event === JiraProjectLink::STAGE_UAT ? null : 'Asks first if the ticket was moved somewhere unexpected'), problem: $gone, mode: $asks ? self::ASKS : self::AUTOMATIC);
        }

        if ($rules?->commentsAt($event)) {
            $rows[] = self::row("jira-{$event}-comment", self::JIRA, 'lucide:message-square', self::TRIGGERS[$event].', comments with '.JiraSteps::COMMENTS[$event], 'jira',
                mode: $event === JiraProjectLink::STAGE_UAT || $rules->commentsAutomatically($event) ? self::AUTOMATIC : self::ASKS);
        }

        return $rows;
    }

    /** @return array{key: string, who: string, icon: string, text: string, how: ?string, step: ?string, off: bool, problem: bool, mode: ?string} */
    private static function row(string $key, string $who, string $icon, string $text, ?string $step = null, ?string $how = null, bool $off = false, bool $problem = false, ?string $mode = null): array
    {
        // A step that is switched off happens to nobody.
        $mode = $off ? null : $mode ?? ($who === self::PERSON ? self::DECIDES : self::AUTOMATIC);

        return compact('key', 'who', 'icon', 'text', 'how', 'step', 'off', 'problem', 'mode');
    }
}
