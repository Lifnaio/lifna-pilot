<?php

namespace App\Models;

use Database\Factories\ProjectRepositoryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['project_id', 'github_installation_id', 'github_repository_id', 'full_name', 'default_branch', 'branch_pattern', 'base_branch', 'open_as_draft', 'pr_title_format', 'close_issue_on_merge', 'uat_before_merge', 'private', 'health_report', 'scanned_at', 'jira_labels', 'jira_default', 'hosting_provider', 'hosting_site_id', 'hosting_site_name'])]
class ProjectRepository extends Model
{
    /** @use HasFactory<ProjectRepositoryFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'github_repository_id' => 'integer',
            'private' => 'boolean',
            'open_as_draft' => 'boolean',
            'close_issue_on_merge' => 'boolean',
            'uat_before_merge' => 'boolean',
            'health_report' => 'array',
            'scanned_at' => 'datetime',
            'jira_labels' => 'array',
            'jira_default' => 'boolean',
        ];
    }

    /** @return list<string> */
    public function jiraLabels(): array
    {
        return array_values(array_map('strval', $this->jira_labels ?? []));
    }

    public function pullRequestBase(): string
    {
        return $this->base_branch ?: $this->default_branch;
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return BelongsTo<GitHubInstallation, $this> */
    public function installation(): BelongsTo
    {
        return $this->belongsTo(GitHubInstallation::class, 'github_installation_id');
    }
}
