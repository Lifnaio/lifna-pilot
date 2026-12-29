<?php

namespace App\Services\Workflows;

/**
 * The steps of a workflow inside Pilot's four states, as data, so the library's summary, the
 * builder and a task's progress draw the same thing. A step is "on", "off" (can be added) or
 * "always" (can't be removed).
 */
final class WorkflowSteps
{
    /** @return list<array{key: string, title: string, steps: list<array{key: string, title: string, icon: string, state: string, detail: string, gate?: bool}>}> */
    public static function lanes(WorkflowSettings $settings): array
    {
        $scan = $settings->securityScan !== 'off';
        $followUps = collect(['reviews' => $settings->answerReviews, 'failed checks' => $settings->fixFailedChecks, 'conflicts' => $settings->resolveConflicts])->filter()->keys();

        return [
            ['key' => 'plan', 'title' => 'Plan', 'steps' => [
                ['key' => 'scan', 'title' => 'Security scan', 'icon' => 'lucide:shield-check', 'state' => $scan ? 'on' : 'off',
                    'detail' => $scan ? 'Every day. Tickets: '.lcfirst(WorkflowSettings::SECURITY_TICKETS[$settings->securityTickets]) : 'Off until you turn on the daily scan'],
                ['key' => 'plan', 'title' => 'Plan', 'icon' => 'lucide:clipboard-list', 'state' => 'always',
                    'detail' => $settings->liveSite ? 'Reads the code and the live site' : 'Reads the code'],
                ['key' => 'review', 'title' => 'Plan review', 'icon' => 'lucide:clipboard-check', 'state' => 'always', 'gate' => true,
                    'detail' => $settings->planApprovals === 1 ? 'One approver' : $settings->planApprovals.' approvers'],
            ]],
            ['key' => 'implement', 'title' => 'Implement', 'steps' => [
                ['key' => 'build', 'title' => 'Build', 'icon' => 'lucide:hammer', 'state' => $settings->build ? 'on' : 'off',
                    'detail' => $settings->build ? 'Writes the change and opens a pull request' : 'Investigation only: no code is written'],
                ['key' => 'followups', 'title' => 'Pull request follow-ups', 'icon' => 'lucide:message-square-code', 'state' => $followUps->isNotEmpty() ? 'on' : 'off',
                    'detail' => $followUps->isNotEmpty() ? ucfirst($followUps->join(', ', ' and ')).($settings->fixFailedChecks ? '. Stops after '.$settings->checkFixLimit.' check fixes' : '') : 'Pilot only reports activity'],
            ]],
            ['key' => 'feedback', 'title' => 'Awaiting feedback', 'steps' => array_values(array_filter([
                ['key' => 'code-review', 'title' => 'Code review', 'icon' => 'lucide:eye', 'state' => 'always', 'detail' => 'People review the pull request'],
                $settings->uat && $settings->uatBeforeMerge ? ['key' => 'uat', 'title' => 'UAT', 'icon' => 'lucide:flask-conical', 'state' => 'on', 'gate' => true, 'detail' => 'Tested on a preview before merging'] : null,
                ! $settings->uat ? ['key' => 'uat', 'title' => 'UAT', 'icon' => 'lucide:flask-conical', 'state' => 'off', 'detail' => 'Nobody signs off testing'] : null,
                ['key' => 'merge', 'title' => 'Merge', 'icon' => 'lucide:git-merge', 'state' => 'always', 'gate' => true, 'detail' => 'People merge. Pilot never merges or deploys'],
            ]))],
            ['key' => 'done', 'title' => 'Done', 'steps' => array_values(array_filter([
                $settings->uat && ! $settings->uatBeforeMerge ? ['key' => 'uat', 'title' => 'UAT', 'icon' => 'lucide:flask-conical', 'state' => 'on', 'gate' => true, 'detail' => 'Tested after merging'] : null,
                ['key' => 'tickets', 'title' => 'Ticket updates', 'icon' => 'lucide:ticket', 'state' => 'on',
                    'detail' => $settings->jira !== null ? (JiraSteps::automatic($settings) ? 'Set for each Jira project. Some happen automatically' : 'Set for each Jira project. Each one is suggested for a person to accept') : ($settings->ticketUpdates === WorkflowSettings::TICKETS_SUGGEST ? 'Suggested for a person to accept, except approved plans' : 'Comments sent automatically, moves suggested for a person to accept')],
            ]))],
        ];
    }
}
