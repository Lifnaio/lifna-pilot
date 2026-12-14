<?php

namespace App\Services;

use App\Enums\OrganisationRole;
use App\Jobs\SyncBillingSeats;
use App\Models\Organisation;
use App\Models\User;
use App\Services\Billing\Billing;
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

    public function setPlanApprover(Organisation $organisation, User $actor, User $member, bool $approves): void
    {
        DB::transaction(function () use ($organisation, $actor, $member, $approves): void {
            $current = $this->lockedRole($organisation, $member);
            $this->assertCanAssign($organisation, $actor, $current, $current);

            if ($approves && ! $current->canReview()) {
                throw new InvalidArgumentException('Viewers cannot approve plans. Change their role first.');
            }

            $organisation->members()->updateExistingPivot($member->id, ['approves_plans' => $approves]);
            $this->audit->record($organisation, $actor, 'member.plan_approver_changed', $member, ['approves_plans' => $approves]);
        });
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
