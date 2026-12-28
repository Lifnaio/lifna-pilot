<?php

namespace App\Models;

use App\Enums\OrganisationRole;
use App\Enums\PlanDetail;
use Database\Factories\OrganisationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Arr;
use Laravel\Cashier\Billable;

#[Fillable(['name', 'slug', 'personal', 'plan_detail', 'task_token_limit', 'monthly_ai_budget', 'pause_at_budget', 'jira_cloud_id', 'jira_site_url', 'jira_site_name', 'jira_app_enabled_by', 'jira_app_enabled_at'])]
class Organisation extends Model
{
    /** @use HasFactory<OrganisationFactory> */
    use Billable, HasFactory, SoftDeletes;

    protected function casts(): array
    {
        return ['personal' => 'boolean', 'task_token_limit' => 'integer', 'monthly_ai_budget' => 'decimal:2', 'pause_at_budget' => 'boolean', 'trial_ends_at' => 'datetime', 'jira_app_enabled_at' => 'datetime', 'free_plan_granted_at' => 'datetime', 'free_plan_ends_at' => 'datetime', 'discount_percent' => 'integer', 'discount_months' => 'integer', 'discount_granted_at' => 'datetime', 'two_factor_required_at' => 'datetime', 'repository_access_reviewed_at' => 'datetime', 'workflow_chosen_at' => 'datetime', 'starter_chosen_at' => 'datetime'];
    }

    // Set only through OrganisationService::setTwoFactorRequired(), which checks the owner has it on, so not fillable.
    public function requiresTwoFactor(): bool
    {
        return ! $this->personal && $this->two_factor_required_at !== null;
    }

    /** Granted by a super admin, with no payment. Not fillable, so only PlanGrants can set it. */
    public function hasFreePlan(): bool
    {
        return $this->free_plan_granted_at !== null && ($this->free_plan_ends_at === null || $this->free_plan_ends_at->isFuture());
    }

    public function hasDiscount(): bool
    {
        return $this->discount_percent !== null && $this->stripe_coupon_id !== null;
    }

    /** @return BelongsToMany<User, $this, Membership, 'membership'> */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class)
            ->using(Membership::class)
            ->as('membership')
            ->withPivot('role', 'approves_plans', 'signs_off_testing')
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
    public function jiraAccountMatches(): HasMany
    {
        return $this->hasMany(JiraAccountMatch::class);
    }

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

    /** @return HasMany<Workflow, $this> */
    public function workflows(): HasMany
    {
        return $this->hasMany(Workflow::class);
    }

    /** @return HasMany<HostingConnection, $this> */
    public function hostingConnections(): HasMany
    {
        return $this->hasMany(HostingConnection::class);
    }

    /** @return HasMany<LogConnection, $this> */
    public function logConnections(): HasMany
    {
        return $this->hasMany(LogConnection::class);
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

    /** Owners and admins always approve; developers and reviewers only when an owner or admin chose them. */
    public function canApprovePlans(User $user): bool
    {
        $membership = $this->members()->whereKey($user->id)->first()?->membership;
        $role = $membership?->role;

        return $role !== null && ($role->canManageMembers() || ($role->canReview() && $membership->approves_plans));
    }

    /** Anyone who approves plans, and developers and reviewers chosen only to test, which never lets them approve a plan. */
    public function canSignOffTesting(User $user): bool
    {
        $membership = $this->members()->whereKey($user->id)->first()?->membership;
        $role = $membership?->role;

        return $role !== null && ($role->canManageMembers() || ($role->canReview() && ($membership->approves_plans || $membership->signs_off_testing)));
    }

    /** @return Collection<int, User> Members an owner or admin can choose as approvers or testers. */
    public function approverCandidates(): Collection
    {
        return $this->members()
            ->wherePivotIn('role', [OrganisationRole::Developer->value, OrganisationRole::Reviewer->value])
            ->orderBy('name')
            ->get();
    }

    public function approversLabel(): string
    {
        $chosen = $this->approverCandidates()->filter(fn (User $member) => $member->membership->approves_plans)->pluck('name');

        return match (true) {
            $chosen->isEmpty() => 'Owners and admins',
            $chosen->count() > 3 => "Owners, admins and {$chosen->count()} chosen approvers",
            default => 'Owners, admins and '.Arr::join($chosen->all(), ', ', ' and '),
        };
    }

    public function planDetail(): PlanDetail
    {
        return PlanDetail::tryFrom((string) $this->plan_detail) ?? PlanDetail::Standard;
    }

    /** Tokens one task may use before the agent stops replying; 0 means no limit. */
    public function taskTokenLimit(): int
    {
        return $this->task_token_limit ?? (int) config('pilot.ai.task_token_limit');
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
