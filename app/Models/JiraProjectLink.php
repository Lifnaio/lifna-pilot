<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['project_id', 'jira_project_key', 'purpose', 'pickup_by', 'pickup_overnight', 'filter_label', 'hidden_status_ids', 'pickup_trigger', 'pickup_status_ids'])]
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
        return ['pickup_overnight' => 'boolean', 'hidden_status_ids' => 'array', 'pickup_status_ids' => 'array'];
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
}
