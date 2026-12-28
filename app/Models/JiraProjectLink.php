<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['project_id', 'jira_project_key', 'default_repository_id', 'purpose', 'pickup_by', 'pickup_overnight', 'filter_label', 'hidden_status_ids', 'pickup_trigger', 'pickup_status_ids', 'status_moves', 'comment_on_pull_request', 'comment_on_plan_approved', 'comment_test_steps', 'plan_ahead_by', 'plan_ahead_per_night', 'plan_ahead_comment'])]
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
    /** @return BelongsTo<ProjectRepository, $this> */
    public function defaultRepository(): BelongsTo
    {
        return $this->belongsTo(ProjectRepository::class, 'default_repository_id');
    }

    /**
     * Where this Jira project's tickets go unless their labels send them elsewhere: its own default
     * repository when it has one (kept from the group it came from), otherwise the team's.
     */
    public function repositoryForTickets(): ?ProjectRepository
    {
        return $this->defaultRepository ?? $this->project->repositories()->orderByDesc('jira_default')->orderBy('id')->first();
    }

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

    /** A person pressed Reviewed on the pull request. It never moves the ticket, so it isn't one of stages(). */
    public const STAGE_REVIEWED = 'reviewed';

    /** A person asked someone to test and chose to pass the ticket on without moving it. Like STAGE_REVIEWED, not one of stages(). */
    public const STAGE_TESTER_ASKED = 'tester_asked';

    /** A tester recorded a result and chose to post it. Like STAGE_REVIEWED, not one of stages(). */
    public const STAGE_TESTED = 'tested';

    /** Reached only when a person presses Move to UAT on the task: testers decide when a change is ready for them, not a pull request event. */
    public const STAGE_UAT = 'uat';

    /** In the order a task reaches them, which is also the order Pilot refuses to move a ticket backwards in. */
    public const STAGES = [
        self::STAGE_PICKED_UP => 'Picked up',
        self::STAGE_PLAN_APPROVED => 'Plan approved',
        self::STAGE_PR_OPENED => 'Pull request opened',
        self::STAGE_REVIEWED => 'Pull request reviewed',
        self::STAGE_MERGED => 'Pull request merged',
        self::STAGE_UAT => 'Moved to UAT',
        self::STAGE_TESTER_ASKED => 'Asked someone to test',
        self::STAGE_TESTED => 'Testing result recorded',
        self::STAGE_COMMENT_POSTED => 'Reply posted to Jira',
    ];

    /**
     * The only stages a ticket's status can follow. Plan approval, pull requests and merges no longer move tickets on
     * their own: picking up is the one automatic move for changes, and UAT waits for a person's click. Statuses saved
     * for other stages before this are ignored.
     */
    public const MOVE_STAGES = [self::STAGE_PICKED_UP, self::STAGE_UAT, self::STAGE_COMMENT_POSTED];

    /**
     * The stages a ticket from this Jira project can reach: triage tasks never get a plan or a pull request.
     *
     * @return list<string>
     */
    public function stages(): array
    {
        return $this->purpose === self::PURPOSE_SUPPORT
            ? [self::STAGE_PICKED_UP, self::STAGE_COMMENT_POSTED]
            : [self::STAGE_PICKED_UP, self::STAGE_PLAN_APPROVED, self::STAGE_PR_OPENED, self::STAGE_MERGED, self::STAGE_UAT];
    }

    /**
     * The stages whose status can be chosen for this Jira project.
     *
     * @return list<string>
     */
    public function moveStages(): array
    {
        return array_values(array_intersect($this->stages(), self::MOVE_STAGES));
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

        foreach (self::MOVE_STAGES as $stage) {
            if (isset($saved[$stage]) && preg_match('/^[1-9][0-9]{0,17}$/', (string) $saved[$stage])) {
                $moves[$stage] = (string) $saved[$stage];
            }
        }

        return $moves;
    }

    /** The Jira status for a stage, or null when this Jira project leaves tickets alone at that stage. */
    public function statusFor(string $stage): ?string
    {
        return in_array($stage, $this->moveStages(), true) ? ($this->statusMoves()[$stage] ?? null) : null;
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
