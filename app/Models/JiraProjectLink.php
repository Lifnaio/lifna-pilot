<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['project_id', 'jira_project_key', 'purpose', 'pickup_by', 'pickup_overnight'])]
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
        return ['pickup_overnight' => 'boolean'];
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

    public function picksUp(): bool
    {
        return $this->pickup_by !== null;
    }
}
