<?php

namespace App\Models;

use App\Services\Workflows\WorkflowSettings;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable(['organisation_id', 'name', 'template', 'is_default', 'draft_settings', 'draft_by', 'draft_at'])]
class Workflow extends Model
{
    public const DEFAULT_NAME = 'Standard';

    protected function casts(): array
    {
        return ['is_default' => 'boolean', 'draft_settings' => 'array', 'draft_at' => 'datetime'];
    }

    /** @return BelongsTo<Organisation, $this> */
    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }

    /** Unpublished changes, or null when the workflow is as published. */
    public function draft(): ?WorkflowSettings
    {
        return is_array($this->draft_settings) ? WorkflowSettings::fromArray($this->draft_settings) : null;
    }

    /** @return BelongsTo<User, $this> */
    public function draftAuthor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'draft_by');
    }

    /** @return HasMany<WorkflowVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(WorkflowVersion::class);
    }

    /** @return HasOne<WorkflowVersion, $this> */
    public function latestVersion(): HasOne
    {
        return $this->hasOne(WorkflowVersion::class)->latestOfMany('version');
    }

    /**
     * Repositories that chose this workflow. Those following the team default have none set.
     *
     * @return HasMany<ProjectRepository, $this>
     */
    public function repositories(): HasMany
    {
        return $this->hasMany(ProjectRepository::class);
    }
}
