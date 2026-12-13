<?php

namespace App\Models;

use Database\Factories\ProjectFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable(['organisation_id', 'name', 'slug', 'description'])]
class Project extends Model
{
    /** @use HasFactory<ProjectFactory> */
    use HasFactory, SoftDeletes;

    /** @return BelongsTo<Organisation, $this> */
    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }

    /**
     * Work links first, so the first link is where imports start.
     *
     * @return HasMany<JiraProjectLink, $this>
     */
    public function jiraLinks(): HasMany
    {
        return $this->hasMany(JiraProjectLink::class)->orderByRaw("case when purpose = 'work' then 0 else 1 end")->orderBy('id');
    }

    /** @return HasMany<Task, $this> */
    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    /** @return HasMany<ProjectRepository, $this> */
    public function repositories(): HasMany
    {
        return $this->hasMany(ProjectRepository::class);
    }

    /** @param Builder<Project> $query */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $query->whereIn('organisation_id', $user->organisations()->select('organisations.id'));
    }
}
