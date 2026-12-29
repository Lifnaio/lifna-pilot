<?php

namespace App\Services\Workflows;

use App\Models\JiraProjectLink;

/**
 * What a workflow does to a task's Jira ticket at each step, kept inside the workflow's settings so it is drafted, published
 * and pinned to tasks with everything else (A99). Statuses and comments are kept for each Jira project, because no two have to
 * share a workflow. A Jira project that isn't listed keeps the choices saved on its link before workflows held them.
 */
final class JiraSteps
{
    public const ASK = 'ask';

    public const AUTOMATIC = 'automatic';

    public const MODES = [self::ASK => 'Ask me first', self::AUTOMATIC => 'Do it automatically'];

    /** The steps a workflow can act at, before the order that testing before or after the merge gives them. */
    public const EVENTS = [
        JiraProjectLink::STAGE_PICKED_UP, JiraProjectLink::STAGE_PLAN_APPROVED, JiraProjectLink::STAGE_PR_OPENED,
        JiraProjectLink::STAGE_UAT, JiraProjectLink::STAGE_TESTED, JiraProjectLink::STAGE_MERGED,
    ];

    /** Steps with something for Pilot to say on the ticket. */
    public const COMMENTS = [
        JiraProjectLink::STAGE_PLAN_APPROVED => 'the approved plan',
        JiraProjectLink::STAGE_PR_OPENED => 'the pull request link',
        JiraProjectLink::STAGE_UAT => 'the test steps',
    ];

    /** Steps where a person's press on the task is itself the go-ahead, so there is nothing to ask first. */
    public const PRESSED = [JiraProjectLink::STAGE_UAT];

    private const MAX_PROJECTS = 50;

    /**
     * Drops anything that isn't a known step, a Jira project key or a status id. Null stays null: the workflow was saved before
     * it held these, or has never changed them.
     *
     * @return array<string, array{moves: string, comments: string, assign: bool, projects: array<string, array{status: string, comment: bool}>}>|null
     */
    public static function clean(mixed $steps): ?array
    {
        if (! is_array($steps)) {
            return null;
        }

        $clean = [];

        foreach (self::EVENTS as $event) {
            $step = is_array($steps[$event] ?? null) ? $steps[$event] : [];
            $projects = [];

            foreach (array_slice(is_array($step['projects'] ?? null) ? $step['projects'] : [], 0, self::MAX_PROJECTS, true) as $key => $choice) {
                if (preg_match('/^[A-Z][A-Z0-9_]{0,49}$/', (string) $key) === 1 && is_array($choice)) {
                    $status = (string) ($choice['status'] ?? '');
                    $projects[(string) $key] = [
                        'status' => preg_match('/^[1-9][0-9]{0,17}$/', $status) === 1 ? $status : '',
                        'comment' => isset(self::COMMENTS[$event]) && (bool) ($choice['comment'] ?? false),
                    ];
                }
            }

            $clean[$event] = [
                'moves' => ($step['moves'] ?? null) === self::AUTOMATIC && ! in_array($event, self::PRESSED, true) ? self::AUTOMATIC : self::ASK,
                'comments' => ($step['comments'] ?? null) === self::AUTOMATIC ? self::AUTOMATIC : self::ASK,
                'assign' => $event === JiraProjectLink::STAGE_PICKED_UP && (bool) ($step['assign'] ?? false),
                'projects' => $projects,
            ];
        }

        return $clean;
    }

    /**
     * What the workflow does today for these Jira projects, spelled out, whether it holds the choices itself or takes them from the
     * links. Saving this unchanged changes nothing for anybody.
     *
     * @param  iterable<JiraProjectLink>  $links
     * @return array<string, array{moves: string, comments: string, assign: bool, projects: array<string, array{status: string, comment: bool}>}>
     */
    public static function effective(WorkflowSettings $settings, iterable $links): array
    {
        $steps = $settings->jira ?? self::clean(array_fill_keys(self::EVENTS, [
            'comments' => $settings->ticketUpdates === WorkflowSettings::TICKETS_SUGGEST ? self::ASK : self::AUTOMATIC,
        ]));

        // Approving a plan is already a person's go-ahead for that exact text (A61).
        if ($settings->jira === null) {
            $steps[JiraProjectLink::STAGE_PLAN_APPROVED]['comments'] = self::AUTOMATIC;
        }

        foreach ($links as $link) {
            if ($link->purpose === JiraProjectLink::PURPOSE_SUPPORT) {
                continue;
            }

            $followed = $link->following($settings);

            foreach (self::EVENTS as $event) {
                $steps[$event]['projects'][$link->jira_project_key] ??= ['status' => $followed->statusFor($event) ?? '', 'comment' => $followed->commentsAt($event)];
            }
        }

        return $steps;
    }

    /** Whether anything in Jira happens without someone being asked at that moment. */
    public static function automatic(WorkflowSettings $settings): bool
    {
        return collect(self::order($settings))->contains(function (string $event) use ($settings): bool {
            $step = $settings->jira[$event] ?? null;
            $chosen = collect($step['projects'] ?? []);

            return $step !== null && (($step['moves'] === self::AUTOMATIC && ($step['assign'] || $chosen->contains(fn ($choice) => $choice['status'] !== '')))
                || ($step['comments'] === self::AUTOMATIC && $chosen->contains(fn ($choice) => $choice['comment'])));
        });
    }

    /**
     * The steps in the order a task following this workflow reaches them, leaving out the ones it never does.
     *
     * @return list<string>
     */
    public static function order(WorkflowSettings $settings): array
    {
        $testing = $settings->uat ? [JiraProjectLink::STAGE_UAT, JiraProjectLink::STAGE_TESTED] : [];

        return [
            JiraProjectLink::STAGE_PICKED_UP,
            JiraProjectLink::STAGE_PLAN_APPROVED,
            ...($settings->build ? [
                JiraProjectLink::STAGE_PR_OPENED,
                ...($settings->uatBeforeMerge ? $testing : []),
                JiraProjectLink::STAGE_MERGED,
                ...($settings->uatBeforeMerge ? [] : $testing),
            ] : []),
        ];
    }
}
