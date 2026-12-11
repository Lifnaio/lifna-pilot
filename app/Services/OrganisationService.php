<?php

namespace App\Services;

use App\Enums\OrganisationRole;
use App\Models\Organisation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class OrganisationService
{
    public function __construct(private readonly AuditLogger $audit) {}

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

        if ($organisation->members()->whereKey($member->id)->exists()) {
            throw new InvalidArgumentException('That user is already a member.');
        }

        $organisation->members()->attach($member->id, ['role' => $role]);
        $this->audit->record($organisation, $actor, 'member.added', $member, ['role' => $role->value]);
    }

    public function changeRole(Organisation $organisation, User $actor, User $member, OrganisationRole $role): void
    {
        DB::transaction(function () use ($organisation, $actor, $member, $role): void {
            $current = $this->lockedRole($organisation, $member);

            if ($current === OrganisationRole::Owner && $role !== OrganisationRole::Owner) {
                $this->assertAnotherOwner($organisation, $member);
            }

            $organisation->members()->updateExistingPivot($member->id, ['role' => $role]);
            $this->audit->record($organisation, $actor, 'member.role_changed', $member, ['from' => $current->value, 'to' => $role->value]);
        });
    }

    public function removeMember(Organisation $organisation, User $actor, User $member): void
    {
        DB::transaction(function () use ($organisation, $actor, $member): void {
            if ($this->lockedRole($organisation, $member) === OrganisationRole::Owner) {
                $this->assertAnotherOwner($organisation, $member);
            }

            $organisation->members()->detach($member->id);
            $this->audit->record($organisation, $actor, 'member.removed', $member);
        });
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
