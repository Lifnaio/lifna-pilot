<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['project_id', 'jira_project_key', 'purpose', 'pickup_by', 'pickup_overnight', 'filter_label', 'hidden_status_ids', 'pickup_trigger', 'pickup_status_ids', 'status_moves', 'comment_on_pull_request', 'comment_on_plan_approved', 'comment_test_steps', 'plan_ahead_by', 'plan_ahead_per_night', 'plan_ahead_comment'])]
class JiraProjectLink extends Model
{
    public const PURPOSE_WORK = 'work';

    public const PURPOSE_SUPPORT = 'support';

    public const PURPOSES = [self::PURPOSE_WORK => 'Build changes', self::PURPOSE_SUPPORT => 'Triage support'];

    public const PURPOSE_HINTS = [
        self::PURPOSE_WORK => 'Plans and makes a code change for each ticket.',
        self::PURPOSE_SUPPORT => 'Investigates each ticket and drafts a reply for the reporter.',
    ];

    protected function casts(): array
    {
        return ['pickup_overnight' => 'boolean', 'hidden_status_ids' => 'array', 'pickup_status_ids' => 'array', 'status_moves' => 'array', 'comment_on_pull_request' => 'boolean', 'comment_on_plan_approved' => 'boolean', 'comment_test_steps' => 'boolean', 'plan_ahead_per_night' => 'integer', 'plan_ahead_comment' => 'boolean'];
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return BelongsTo<User, $this> */
    public function pickupUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'pickup_by');
    }

    /** @return BelongsTo<User, $this> */
    public function planAheadUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'plan_ahead_by');
    }

    public const MAX_PLAN_AHEAD_PER_NIGHT = 50;

    /** Planning ahead writes code plans, so triage projects never do it. */
    public function plansAhead(): bool
    {
        return $this->plan_ahead_by !== null && $this->purpose !== self::PURPOSE_SUPPORT;
    }

    public function planAheadPerNight(): int
    {
        return max(1, min(self::MAX_PLAN_AHEAD_PER_NIGHT, (int) ($this->plan_ahead_per_night ?: 10)));
    }

    public const TRIGGER_LABEL = 'label';

    public const TRIGGER_STATUS = 'status';

    public const TRIGGER_EITHER = 'either';

    public const TRIGGERS = [self::TRIGGER_LABEL, self::TRIGGER_STATUS, self::TRIGGER_EITHER];

    public const MAX_HIDDEN_STATUSES = 50;

    /** @return list<string> */
    public function pickupStatusIds(): array
    {
        return array_values(array_map('strval', $this->pickup_status_ids ?? []));
    }

    public function pickupTrigger(): string
    {
        return in_array($this->pickup_trigger, self::TRIGGERS, true) ? $this->pickup_trigger : self::TRIGGER_LABEL;
    }

    public function triggersOnLabel(): bool
    {
        return $this->pickupTrigger() !== self::TRIGGER_STATUS;
    }

    public function triggersOnStatus(): bool
    {
        return $this->pickupTrigger() !== self::TRIGGER_LABEL;
    }

    /** @return list<string> */
    public function hiddenStatusIds(): array
    {
        return array_values(array_map('strval', $this->hidden_status_ids ?? []));
    }

    public function hasSavedFilters(): bool
    {
        return ($this->filter_label ?? '') !== '' || $this->hiddenStatusIds() !== [];
    }

    /**
     * The saved filters in the shape JiraIssueImporter::jql() takes.
     *
     * @return array{label: string, hidden_status_ids: list<string>}
     */
    public function savedFilters(): array
    {
        return ['label' => (string) $this->filter_label, 'hidden_status_ids' => $this->hiddenStatusIds()];
    }

    public function picksUp(): bool
    {
        return $this->pickup_by !== null;
    }

    public const STAGE_PICKED_UP = 'picked_up';

    public const STAGE_PLAN_APPROVED = 'plan_approved';

    public const STAGE_PR_OPENED = 'pr_opened';

    public const STAGE_MERGED = 'merged';

    public const STAGE_COMMENT_POSTED = 'comment_posted';

    /** In the order a task reaches them, which is also the order Pilot refuses to move a ticket backwards in. */
    public const STAGES = [
        self::STAGE_PICKED_UP => 'Picked up',
        self::STAGE_PLAN_APPROVED => 'Plan approved',
        self::STAGE_PR_OPENED => 'Pull request opened',
        self::STAGE_MERGED => 'Pull request merged',
        self::STAGE_COMMENT_POSTED => 'Reply posted to Jira',
    ];

    /**
     * The stages a ticket from this Jira project can reach: triage tasks never get a plan or a pull request.
     *
     * @return list<string>
     */
    public function stages(): array
    {
        return $this->purpose === self::PURPOSE_SUPPORT
            ? [self::STAGE_PICKED_UP, self::STAGE_COMMENT_POSTED]
            : [self::STAGE_PICKED_UP, self::STAGE_PLAN_APPROVED, self::STAGE_PR_OPENED, self::STAGE_MERGED];
    }

    /**
     * Read in stage order, never the stored order: MySQL doesn't keep JSON key order.
     *
     * @return array<string, string> status id by stage
     */
    public function statusMoves(): array
    {
        $saved = is_array($this->status_moves) ? $this->status_moves : [];
        $moves = [];

        foreach (array_keys(self::STAGES) as $stage) {
            if (isset($saved[$stage]) && preg_match('/^[1-9][0-9]{0,17}$/', (string) $saved[$stage])) {
                $moves[$stage] = (string) $saved[$stage];
            }
        }

        return $moves;
    }

    /** The Jira status for a stage, or null when this Jira project leaves tickets alone at that stage. */
    public function statusFor(string $stage): ?string
    {
        return in_array($stage, $this->stages(), true) ? ($this->statusMoves()[$stage] ?? null) : null;
    }

    public function commentsOnPullRequest(): bool
    {
        return $this->comment_on_pull_request && $this->purpose !== self::PURPOSE_SUPPORT;
    }

    public function commentsOnPlanApproved(): bool
    {
        return $this->comment_on_plan_approved && $this->purpose !== self::PURPOSE_SUPPORT;
    }

    public function commentsTestSteps(): bool
    {
        return $this->comment_test_steps && $this->purpose !== self::PURPOSE_SUPPORT;
    }

    public function followsThrough(): bool
    {
        return $this->commentsOnPullRequest() || $this->commentsOnPlanApproved() || $this->commentsTestSteps() || array_filter(array_map(fn ($stage) => $this->statusFor($stage), $this->stages())) !== [];
    }
}
