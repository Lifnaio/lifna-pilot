<?php

namespace App\Services\Workflows;

/**
 * The options a team can choose for each step. Plan review and merging are not here on purpose:
 * a person always approves plans (A12, A13) and people always merge (A9), whatever the workflow says.
 */
final readonly class WorkflowSettings
{
    public const DEFAULT_CHECK_FIX_LIMIT = 3;

    public const MAX_CHECK_FIX_LIMIT = 10;

    public const MAX_PLAN_APPROVALS = 3;

    public const TICKETS_SUGGEST = 'suggest';

    public const TICKETS_AUTOMATIC = 'automatic';

    public const SECURITY_TICKETS = ['create' => 'Create automatically', 'suggest' => 'Suggest creation', 'none' => 'Do not create'];

    /** Scheduled scans are opt-in and at most daily, as agreed; anyone can still start one by hand. */
    public const SECURITY_SCANS = ['off' => 'Off: only when someone starts one', 'daily' => 'Every day'];

    public function __construct(
        public bool $answerReviews = true,
        public bool $fixFailedChecks = true,
        public bool $resolveConflicts = true,
        public bool $uat = true,
        public bool $uatBeforeMerge = true,
        public bool $liveSite = false,
        /** How many times Pilot fixes failed checks on its own before it stops and asks (A45). */
        public int $checkFixLimit = self::DEFAULT_CHECK_FIX_LIMIT,
        /** Whether updates to the task's ticket are suggested to a person or sent straight away (A46). */
        public string $ticketUpdates = self::TICKETS_SUGGEST,
        /** How many different approvers a plan needs before Pilot builds it. Never fewer than one (A47). */
        public int $planApprovals = 1,
        /** Off for investigation only: the approved plan is the outcome and no code is written (A47). */
        public bool $build = true,
        /** What a security workflow does about a ticket for each vulnerability it finds (A48). */
        public string $securityTickets = 'suggest',
        public string $securityScan = 'off',
        /** Where a security ticket goes: a Jira project key, and how the ticket is filed. Empty project means nowhere, so none is made. */
        public string $securityTicketProject = '',
        public string $securityTicketType = 'Task',
        /** Comma-separated, so every setting stays a single value in the audit trail. */
        public string $securityTicketLabels = 'security',
        public string $securityTicketPriority = '',
        public string $securityTicketAssignee = '',
        /** What happens to the Jira ticket at each step (JiraSteps). Null follows what each Jira project had saved before workflows held this (A99). */
        public ?array $jira = null,
    ) {}

    /** Unknown keys are dropped and missing ones take the behaviour workflows had before the option existed, so old versions keep working. */
    public static function fromArray(array $settings): self
    {
        $flag = fn (string $path, bool $default): bool => (bool) data_get($settings, $path, $default);
        $choice = fn (string $path, array $allowed, string $default): string => in_array($value = data_get($settings, $path), $allowed, true) ? $value : $default;
        $text = fn (string $path, int $max, string $default): string => is_string($value = data_get($settings, $path, $default)) ? mb_substr(trim($value), 0, $max) : $default;

        return new self(
            answerReviews: $flag('code_review.answer_reviews', true),
            fixFailedChecks: $flag('code_review.fix_failed_checks', true),
            resolveConflicts: $flag('code_review.resolve_conflicts', true),
            uat: $flag('uat.enabled', true),
            uatBeforeMerge: $flag('uat.before_merge', true),
            liveSite: $flag('plan.live_site', false),
            checkFixLimit: max(1, min(self::MAX_CHECK_FIX_LIMIT, (int) data_get($settings, 'code_review.check_fix_limit', self::DEFAULT_CHECK_FIX_LIMIT))),
            // Workflows saved before suggestions existed sent updates straight away, and tasks pinned to them still do.
            ticketUpdates: $choice('tickets.updates', [self::TICKETS_SUGGEST, self::TICKETS_AUTOMATIC], self::TICKETS_AUTOMATIC),
            planApprovals: max(1, min(self::MAX_PLAN_APPROVALS, (int) data_get($settings, 'plan.approvals', 1))),
            build: $flag('build.enabled', true),
            securityTickets: $choice('security.tickets', array_keys(self::SECURITY_TICKETS), 'suggest'),
            // Weekly scans were offered before daily opt-in was agreed; a team that chose one had opted in, so it scans daily.
            securityScan: data_get($settings, 'security.scan') === 'weekly' ? 'daily' : $choice('security.scan', array_keys(self::SECURITY_SCANS), 'off'),
            securityTicketProject: $text('security.ticket_project', 20, ''),
            securityTicketType: $text('security.ticket_type', 60, 'Task') ?: 'Task',
            securityTicketLabels: $text('security.ticket_labels', 190, 'security'),
            securityTicketPriority: $text('security.ticket_priority', 60, ''),
            securityTicketAssignee: $text('security.ticket_assignee', 128, ''),
            jira: JiraSteps::clean($settings['jira'] ?? null),
        );
    }

    /** @return array<string, array<string, mixed>> */
    public function toArray(): array
    {
        return [
            'plan' => ['live_site' => $this->liveSite, 'approvals' => $this->planApprovals],
            'build' => ['enabled' => $this->build],
            'code_review' => [
                'answer_reviews' => $this->answerReviews,
                'fix_failed_checks' => $this->fixFailedChecks,
                'resolve_conflicts' => $this->resolveConflicts,
                'check_fix_limit' => $this->checkFixLimit,
            ],
            'uat' => ['enabled' => $this->uat, 'before_merge' => $this->uatBeforeMerge],
            'tickets' => ['updates' => $this->ticketUpdates],
            'security' => [
                'tickets' => $this->securityTickets,
                'scan' => $this->securityScan,
                'ticket_project' => $this->securityTicketProject,
                'ticket_type' => $this->securityTicketType,
                'ticket_labels' => $this->securityTicketLabels,
                'ticket_priority' => $this->securityTicketPriority,
                'ticket_assignee' => $this->securityTicketAssignee,
            ],
            ...($this->jira === null ? [] : ['jira' => $this->jira]),
        ];
    }

    /** @return list<string> */
    public function securityTicketLabelList(): array
    {
        return array_values(array_filter(array_map(fn (string $label) => str_replace(' ', '-', trim($label)), explode(',', $this->securityTicketLabels))));
    }

    public function equals(self $other): bool
    {
        return $this->toArray() == $other->toArray();
    }

    /**
     * What stops a workflow being published, in words. Combinations that can't work are refused
     * here rather than quietly ignored when a task runs.
     *
     * @return list<string>
     */
    public function problems(): array
    {
        $problems = [];

        if (! $this->build && ($this->answerReviews || $this->fixFailedChecks || $this->resolveConflicts)) {
            $problems[] = 'An investigation-only workflow opens no pull request, so turn off the pull request follow-ups (reviews, failed checks and conflicts).';
        }

        if (! $this->build && $this->uat) {
            $problems[] = 'An investigation-only workflow has nothing to test, so turn off UAT.';
        }

        if ($this->build && $this->securityTickets === 'create' && $this->securityTicketProject === '') {
            $problems[] = 'Choose the Jira project security tickets are created in, or change the ticket setting to "Suggest creation" or "Do not create".';
        }

        if ($this->build && $this->securityTicketProject !== '' && ! preg_match('/^[A-Z][A-Z0-9_]{1,19}$/', $this->securityTicketProject)) {
            $problems[] = 'The Jira project for security tickets must be a project key, such as SEC.';
        }

        if ($this->securityScan !== 'off' && ! $this->build) {
            $problems[] = 'A scheduled security scan needs the build step, so Pilot can update the dependencies it finds.';
        }

        return $problems;
    }
}
