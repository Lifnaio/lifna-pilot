<?php

namespace App\Models;

use App\Models\Scopes\RepositoryAccessScope;
use Database\Factories\ProjectRepositoryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['project_id', 'provider', 'github_installation_id', 'github_repository_id', 'gitlab_connection_id', 'gitlab_host', 'gitlab_project_id', 'full_name', 'default_branch', 'branch_pattern', 'base_branch', 'open_as_draft', 'pr_title_format', 'close_issue_on_merge', 'show_issues', 'issue_labels', 'workflow_id', 'private', 'health_report', 'scanned_at', 'jira_labels', 'jira_default', 'hosting_provider', 'hosting_site_id', 'hosting_site_name', 'watch_site', 'watch_log_level', 'watch_sensitivity', 'watch_checked_at', 'watch_error', 'log_provider', 'log_scope', 'log_errors', 'security_scanned_at', 'security_scan_error'])]
class ProjectRepository extends Model
{
    /** @use HasFactory<ProjectRepositoryFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        static::addGlobalScope(new RepositoryAccessScope);
    }

    public const PROVIDER_GITHUB = 'github';

    public const PROVIDER_GITLAB = 'gitlab';

    protected function casts(): array
    {
        return [
            'github_repository_id' => 'integer',
            'gitlab_project_id' => 'integer',
            'private' => 'boolean',
            'open_as_draft' => 'boolean',
            'close_issue_on_merge' => 'boolean',
            'show_issues' => 'boolean',
            'issue_labels' => 'array',
            'health_report' => 'array',
            'scanned_at' => 'datetime',
            'jira_labels' => 'array',
            'jira_default' => 'boolean',
            'watch_site' => 'boolean',
            'watch_checked_at' => 'datetime',
            'security_scanned_at' => 'datetime',
        ];
    }

    /** @return list<string> Only issues with all of these labels are offered on the Tickets tab. */
    public function issueLabels(): array
    {
        return array_values(array_map('strval', $this->issue_labels ?? []));
    }

    /** @return list<string> */
    public function jiraLabels(): array
    {
        return array_values(array_map('strval', $this->jira_labels ?? []));
    }

    /** @param Builder<ProjectRepository> $query */
    public function scopeOnGitHub(Builder $query): void
    {
        $query->where('provider', self::PROVIDER_GITHUB);
    }

    public function isGitLab(): bool
    {
        return $this->provider === self::PROVIDER_GITLAB;
    }

    /** Security scans read Dependabot alerts through the GitHub App (A48). */
    public function canBeScanned(): bool
    {
        return ! $this->isGitLab() && $this->installation !== null;
    }

    /** The GitHub or GitLab organisation, user or group the repository lives under: "acme" in "acme/shop". */
    public function owner(): string
    {
        return str_contains($this->full_name, '/') ? substr($this->full_name, 0, (int) strrpos($this->full_name, '/')) : $this->full_name;
    }

    /** The repository's own name without its owner: "shop" in "acme/shop". */
    public function shortName(): string
    {
        return str_contains($this->full_name, '/') ? substr($this->full_name, (int) strrpos($this->full_name, '/') + 1) : $this->full_name;
    }

    public function providerName(): string
    {
        return $this->isGitLab() ? 'GitLab' : 'GitHub';
    }

    public function webUrl(): string
    {
        return 'https://'.($this->isGitLab() ? $this->gitlab_host : 'github.com').'/'.$this->full_name;
    }

    public function branchUrl(string $branch): string
    {
        // Branch names keep their slashes in the address, so each part is encoded on its own.
        $path = implode('/', array_map('rawurlencode', explode('/', $branch)));

        return $this->webUrl().($this->isGitLab() ? '/-/tree/' : '/tree/').$path;
    }

    public function pullRequestBase(): string
    {
        return $this->base_branch ?: $this->default_branch;
    }

    /** @return HasMany<SiteFinding, $this> */
    public function siteFindings(): HasMany
    {
        return $this->hasMany(SiteFinding::class);
    }

    /** @return HasMany<RepositoryVulnerability, $this> */
    public function vulnerabilities(): HasMany
    {
        return $this->hasMany(RepositoryVulnerability::class);
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return BelongsTo<GitLabConnection, $this> */
    public function gitlabConnection(): BelongsTo
    {
        return $this->belongsTo(GitLabConnection::class);
    }

    /** @return BelongsTo<Workflow, $this> */
    public function workflow(): BelongsTo
    {
        return $this->belongsTo(Workflow::class);
    }

    /** @return BelongsTo<GitHubInstallation, $this> */
    public function installation(): BelongsTo
    {
        return $this->belongsTo(GitHubInstallation::class, 'github_installation_id');
    }

    /** @return HasMany<RepositoryNote, $this> Every version, newest last. */
    public function notes(): HasMany
    {
        return $this->hasMany(RepositoryNote::class)->orderBy('id');
    }
}
