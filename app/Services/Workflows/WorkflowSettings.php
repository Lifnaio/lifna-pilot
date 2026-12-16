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
    ) {}

    /**
     * Unknown keys are dropped and missing ones take today's behaviour, so old versions keep working.
     * Versions saved before the live site option let the agent use whatever the repository had set up.
     */
    public static function fromArray(array $settings): self
    {
        $flag = fn (string $path, bool $default): bool => (bool) data_get($settings, $path, $default);

        return new self(
            answerReviews: $flag('code_review.answer_reviews', true),
            fixFailedChecks: $flag('code_review.fix_failed_checks', true),
            resolveConflicts: $flag('code_review.resolve_conflicts', true),
            uat: $flag('uat.enabled', true),
            uatBeforeMerge: $flag('uat.before_merge', true),
            liveSite: $flag('plan.live_site', true),
        );
    }

    /** @return array{plan: array{live_site: bool}, code_review: array{answer_reviews: bool, fix_failed_checks: bool, resolve_conflicts: bool}, uat: array{enabled: bool, before_merge: bool}} */
    public function toArray(): array
    {
        return [
            'plan' => ['live_site' => $this->liveSite],
            'code_review' => [
                'answer_reviews' => $this->answerReviews,
                'fix_failed_checks' => $this->fixFailedChecks,
                'resolve_conflicts' => $this->resolveConflicts,
            ],
            'uat' => ['enabled' => $this->uat, 'before_merge' => $this->uatBeforeMerge],
        ];
    }

    public function equals(self $other): bool
    {
        return $this->toArray() == $other->toArray();
    }
}
