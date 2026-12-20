<?php

namespace App\Services\Workflows;

/**
 * The options a team can choose for each stage. Plan review and merging are not here on purpose:
 * a person always approves plans (A12, A13) and people always merge (A9), whatever the workflow says.
 */
final readonly class WorkflowSettings
{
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
    ) {}

    public const TICKETS_SUGGEST = 'suggest';

    public const TICKETS_AUTOMATIC = 'automatic';

    public const DEFAULT_CHECK_FIX_LIMIT = 3;

    public const MAX_CHECK_FIX_LIMIT = 10;

    /** Unknown keys are dropped and missing ones take today's behaviour, so old versions keep working. */
    public static function fromArray(array $settings): self
    {
        $flag = fn (string $path, bool $default): bool => (bool) data_get($settings, $path, $default);

        return new self(
            answerReviews: $flag('code_review.answer_reviews', true),
            fixFailedChecks: $flag('code_review.fix_failed_checks', true),
            resolveConflicts: $flag('code_review.resolve_conflicts', true),
            uat: $flag('uat.enabled', true),
            uatBeforeMerge: $flag('uat.before_merge', true),
            liveSite: $flag('plan.live_site', false),
            // Workflows saved before suggestions existed sent updates straight away, and tasks pinned to them still do.
            ticketUpdates: data_get($settings, 'tickets.updates') === self::TICKETS_SUGGEST ? self::TICKETS_SUGGEST : self::TICKETS_AUTOMATIC,
            checkFixLimit: max(1, min(self::MAX_CHECK_FIX_LIMIT, (int) data_get($settings, 'code_review.check_fix_limit', self::DEFAULT_CHECK_FIX_LIMIT))),
        );
    }

    /** @return array{plan: array{live_site: bool}, code_review: array{answer_reviews: bool, fix_failed_checks: bool, resolve_conflicts: bool, check_fix_limit: int}, uat: array{enabled: bool, before_merge: bool}, tickets: array{updates: string}} */
    public function toArray(): array
    {
        return [
            'plan' => ['live_site' => $this->liveSite],
            'code_review' => [
                'answer_reviews' => $this->answerReviews,
                'fix_failed_checks' => $this->fixFailedChecks,
                'resolve_conflicts' => $this->resolveConflicts,
                'check_fix_limit' => $this->checkFixLimit,
            ],
            'uat' => ['enabled' => $this->uat, 'before_merge' => $this->uatBeforeMerge],
            'tickets' => ['updates' => $this->ticketUpdates],
        ];
    }

    public function equals(self $other): bool
    {
        return $this->toArray() == $other->toArray();
    }
}
