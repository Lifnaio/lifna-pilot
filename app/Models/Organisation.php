<?php

namespace App\Models;

use App\Enums\OrganisationRole;
use App\Enums\PlanDetail;
use Database\Factories\OrganisationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Laravel\Cashier\Billable;

#[Fillable(['name', 'slug', 'personal', 'approver_role', 'plan_detail', 'monthly_ai_budget', 'pause_at_budget', 'jira_cloud_id', 'jira_site_url', 'jira_site_name', 'jira_app_enabled_by', 'jira_app_enabled_at'])]
class Organisation extends Model
{
    /** @use HasFactory<OrganisationFactory> */
    use Billable, HasFactory, SoftDeletes;

    protected function casts(): array
    {
        return ['personal' => 'boolean', 'monthly_ai_budget' => 'decimal:2', 'pause_at_budget' => 'boolean', 'trial_ends_at' => 'datetime', 'jira_app_enabled_at' => 'datetime'];
    }

    /** @return BelongsToMany<User, $this, Membership, 'membership'> */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class)
            ->using(Membership::class)
            ->as('membership')
            ->withPivot('role', 'approves_plans')
            ->withTimestamps();
    }

    /** @return HasMany<Project, $this> */
    public function projects(): HasMany
    {
        return $this->hasMany(Project::class);
    }

    /** @return HasMany<OrganisationInvitation, $this> */
    public function invitations(): HasMany
    {
        return $this->hasMany(OrganisationInvitation::class);
    }

    /** @return HasMany<JiraConnection, $this> */
    public function jiraConnections(): HasMany
    {
        return $this->hasMany(JiraConnection::class);
    }

    /** @return BelongsTo<User, $this> */
    public function jiraAppEnabler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'jira_app_enabled_by');
    }

    /** True when this team chose to have Pilot act in Jira as the Pilot app rather than as a person. */
    public function usesJiraApp(): bool
    {
        return $this->jira_app_enabled_at !== null && $this->jira_cloud_id !== null;
    }

    public function hasJiraSite(): bool
    {
        return $this->jira_cloud_id !== null;
    }

    /** @return HasMany<HostingConnection, $this> */
    public function hostingConnections(): HasMany
    {
        return $this->hasMany(HostingConnection::class);
    }

    /** @return HasMany<AiCredential, $this> */
    public function aiCredentials(): HasMany
    {
        return $this->hasMany(AiCredential::class);
    }

    /** @return HasMany<GitHubInstallation, $this> */
    public function githubInstallations(): HasMany
    {
        return $this->hasMany(GitHubInstallation::class);
    }

    /** @return HasMany<GitLabConnection, $this> */
    public function gitlabConnections(): HasMany
    {
        return $this->hasMany(GitLabConnection::class);
    }

    /** @return HasMany<AuditEvent, $this> */
    public function auditEvents(): HasMany
    {
        return $this->hasMany(AuditEvent::class);
    }

    public function approverRole(): OrganisationRole
    {
        return OrganisationRole::tryFrom((string) $this->approver_role) ?? OrganisationRole::Reviewer;
    }

    public function canApprovePlans(User $user): bool
    {
        $membership = $this->members()->whereKey($user->id)->first()?->membership;
        $role = $membership?->role;

        return $role !== null && $role->canReview()
            && ($role->isAtLeast($this->approverRole()) || $membership->approves_plans);
    }

    public function approversLabel(): string
    {
        $label = $this->approverRole()->approverChoiceLabel();
        $named = $this->members()
            ->wherePivot('approves_plans', true)
            ->wherePivotIn('role', array_map(fn ($r) => $r->value, array_filter(
                OrganisationRole::cases(),
                fn ($r) => $r->canReview() && ! $r->isAtLeast($this->approverRole()),
            )))
            ->exists();

        return $named ? "{$label}, plus plan approvers" : $label;
    }

    public function planDetail(): PlanDetail
    {
        return PlanDetail::tryFrom((string) $this->plan_detail) ?? PlanDetail::Standard;
    }

    /** Stripe sends receipts and invoices to the team's first owner. */
    public function stripeEmail(): ?string
    {
        return $this->members()->wherePivot('role', OrganisationRole::Owner->value)->orderBy('organisation_user.id')->value('email');
    }

    public function stripeName(): ?string
    {
        return $this->name;
    }

    public function roleOf(User $user): ?OrganisationRole
    {
        $member = $this->members()->whereKey($user->id)->first();

        return $member?->membership->role;
    }
}
