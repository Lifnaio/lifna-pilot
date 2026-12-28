<?php

namespace App\Services;

use App\Enums\OrganisationRole;
use App\Jobs\SyncBillingSeats;
use App\Models\Organisation;
use App\Models\User;
use App\Services\Billing\Billing;
use App\Services\Repositories\RepositoryAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class OrganisationService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly Billing $billing,
    ) {}

    public function create(User $owner, string $name, bool $personal = false): Organisation
    {
        return DB::transaction(function () use ($owner, $name, $personal): Organisation {
            $organisation = Organisation::create([
                'name' => $name,
                'slug' => $this->uniqueSlug($name),
                'personal' => $personal,
            ]);
            // New teams follow GitHub and GitLab from the start (A49). Older teams keep what they
            // had until an owner or admin has looked at it, which this timestamp records.
            $organisation->forceFill(['repository_access' => RepositoryAccess::MODE_PROVIDER, 'repository_access_reviewed_at' => now()])->save();

            $organisation->members()->attach($owner->id, ['role' => OrganisationRole::Owner]);
            $this->audit->record($organisation, $owner, 'organisation.created', $organisation);

            return $organisation;
        });
    }

    public function addMember(Organisation $organisation, User $actor, User $member, OrganisationRole $role): void
    {
        if ($organisation->personal) {
            throw new InvalidArgumentException('Personal organisations cannot have other members.');
        }

        $this->assertCanAssign($organisation, $actor, null, $role);

        if ($organisation->members()->whereKey($member->id)->exists()) {
            throw new InvalidArgumentException('That user is already a member.');
        }

        $this->billing->assertCanAddSeat($organisation, $role);

        $organisation->members()->attach($member->id, ['role' => $role]);
        $this->audit->record($organisation, $actor, 'member.added', $member, ['role' => $role->value]);
        SyncBillingSeats::dispatchAfterResponse($organisation);
    }

    public function changeRole(Organisation $organisation, User $actor, User $member, OrganisationRole $role): void
    {
        DB::transaction(function () use ($organisation, $actor, $member, $role): void {
            $current = $this->lockedRole($organisation, $member);
            $this->assertCanAssign($organisation, $actor, $current, $role);

            if ($current === OrganisationRole::Owner && $role !== OrganisationRole::Owner) {
                $this->assertAnotherOwner($organisation, $member);
            }

            $this->billing->assertCanAddSeat($organisation, $role, $current);

            $organisation->members()->updateExistingPivot($member->id, ['role' => $role]);
            $this->audit->record($organisation, $actor, 'member.role_changed', $member, ['from' => $current->value, 'to' => $role->value]);
        });

        SyncBillingSeats::dispatchAfterResponse($organisation);
    }

    /**
     * Owners and admins always approve, so only developers and reviewers are chosen.
     *
     * @param  list<int>  $approverIds
     */
    public function setApprovers(Organisation $organisation, User $actor, array $approverIds): void
    {
        if (! $organisation->roleOf($actor)?->canManageMembers()) {
            throw new AuthorizationException('You cannot manage members of this organisation.');
        }

        DB::transaction(function () use ($organisation, $actor, $approverIds): void {
            $candidates = $organisation->approverCandidates();
            $unknown = array_diff($approverIds, $candidates->modelKeys());

            if ($unknown !== []) {
                throw new InvalidArgumentException('Only developers and reviewers in this team can be chosen as approvers.');
            }

            $before = $candidates->filter(fn (User $member) => $member->membership->approves_plans)->modelKeys();

            foreach ($candidates as $member) {
                $organisation->members()->updateExistingPivot($member->id, ['approves_plans' => in_array($member->id, $approverIds, true)]);
            }

            $added = array_values(array_diff($approverIds, $before));
            $removed = array_values(array_diff($before, $approverIds));

            if ($added !== [] || $removed !== []) {
                $this->audit->record($organisation, $actor, 'organisation.approvers_changed', $organisation, ['added' => $added, 'removed' => $removed]);
            }
        });
    }

    /**
     * People who sign off testing without approving plans. Approvers can test already, so their own setting is left alone.
     *
     * @param  list<int>  $testerIds
     */
    public function setTesters(Organisation $organisation, User $actor, array $testerIds): void
    {
        if (! $organisation->roleOf($actor)?->canManageMembers()) {
            throw new AuthorizationException('You cannot manage members of this organisation.');
        }

        DB::transaction(function () use ($organisation, $actor, $testerIds): void {
            $candidates = $organisation->approverCandidates();

            if (array_diff($testerIds, $candidates->modelKeys()) !== []) {
                throw new InvalidArgumentException('Only developers and reviewers in this team can be chosen as testers.');
            }

            $added = [];
            $removed = [];

            foreach ($candidates->reject(fn (User $member) => $member->membership->approves_plans) as $member) {
                $tests = in_array($member->id, $testerIds, true);
                if ($tests === $member->membership->signs_off_testing) {
                    continue;
                }

                $organisation->members()->updateExistingPivot($member->id, ['signs_off_testing' => $tests]);
                $tests ? $added[] = $member->id : $removed[] = $member->id;
            }

            if ($added !== [] || $removed !== []) {
                $this->audit->record($organisation, $actor, 'organisation.testers_changed', $organisation, ['added' => $added, 'removed' => $removed]);
            }
        });
    }

    /** Only an owner who uses two-factor authentication can require it, so turning it on never locks out the person doing it. */
    public function setTwoFactorRequired(Organisation $organisation, User $actor, bool $required): void
    {
        if ($organisation->personal || $organisation->roleOf($actor) !== OrganisationRole::Owner) {
            throw new AuthorizationException('Only owners can change this.');
        }

        if ($required && ! $actor->hasEnabledTwoFactorAuthentication()) {
            throw new InvalidArgumentException('Turn on two-factor authentication for your own account first, under Your account.');
        }

        if ($required === $organisation->requiresTwoFactor()) {
            return;
        }

        $organisation->forceFill(['two_factor_required_at' => $required ? now() : null])->save();
        $this->audit->record($organisation, $actor, $required ? 'organisation.two_factor_required' : 'organisation.two_factor_not_required', $organisation);
    }

    public function removeMember(Organisation $organisation, User $actor, User $member): void
    {
        DB::transaction(function () use ($organisation, $actor, $member): void {
            $current = $this->lockedRole($organisation, $member);

            // Anyone may leave; removing someone else follows the same rules as changing their role.
            if (! $actor->is($member)) {
                $this->assertCanAssign($organisation, $actor, $current, null);
            }

            if ($current === OrganisationRole::Owner) {
                $this->assertAnotherOwner($organisation, $member);
            }

            $organisation->members()->detach($member->id);
            // Pilot acts on GitLab as the person whose token it holds, so it must stop once they have left.
            $organisation->gitlabConnections()->where('user_id', $member->id)->delete();
            $organisation->jiraAccountMatches()->where('user_id', $member->id)->delete();
            $this->audit->record($organisation, $actor, 'member.removed', $member);
        });

        SyncBillingSeats::dispatchAfterResponse($organisation);
    }

    /**
     * Admins manage members, but only owners can create, demote or remove owners,
     * so an admin can never take over or lock out the people who own the team.
     */
    public function assertCanAssign(Organisation $organisation, User $actor, ?OrganisationRole $current, ?OrganisationRole $new): void
    {
        $actorRole = $organisation->roleOf($actor);

        if (! $actorRole?->canManageMembers()) {
            throw new AuthorizationException('You cannot manage members of this organisation.');
        }

        if (($current === OrganisationRole::Owner || $new === OrganisationRole::Owner) && $actorRole !== OrganisationRole::Owner) {
            throw new AuthorizationException('Only an owner can add, change or remove owners.');
        }
    }

    private function lockedRole(Organisation $organisation, User $member): OrganisationRole
    {
        // Lock every membership row so two concurrent demotions can't both pass the last-owner check.
        $rows = DB::table('organisation_user')->where('organisation_id', $organisation->id)->lockForUpdate()->get();
        $row = $rows->firstWhere('user_id', $member->id);

        if (! $row) {
            throw new InvalidArgumentException('That user is not a member.');
        }

        return OrganisationRole::from($row->role);
    }

    private function assertAnotherOwner(Organisation $organisation, User $member): void
    {
        $otherOwners = DB::table('organisation_user')
            ->where('organisation_id', $organisation->id)
            ->where('role', OrganisationRole::Owner->value)
            ->where('user_id', '!=', $member->id)
            ->exists();

        if (! $otherOwners) {
            throw new InvalidArgumentException('An organisation must keep at least one owner.');
        }
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'organisation';
        $slug = $base;

        for ($i = 2; Organisation::withTrashed()->where('slug', $slug)->exists(); $i++) {
            $slug = "{$base}-{$i}";
        }

        return $slug;
    }
}
