<?php

namespace App\Enums;

enum OrganisationRole: string
{
    case Owner = 'owner';
    case Admin = 'admin';
    case Developer = 'developer';
    case Reviewer = 'reviewer';
    case Viewer = 'viewer';

    public function label(): string
    {
        return ucfirst($this->value);
    }

    public function description(): string
    {
        return match ($this) {
            self::Owner => 'Everything, including owners and billing',
            self::Admin => 'Members, projects and integrations',
            self::Developer => 'Create tasks, chat with the agent, approve plans and sign off UAT',
            self::Reviewer => 'Comment, approve plans and sign off UAT',
            self::Viewer => 'Read only',
        };
    }

    public function canManageMembers(): bool
    {
        return in_array($this, [self::Owner, self::Admin], true);
    }

    public function canManageProjects(): bool
    {
        return in_array($this, [self::Owner, self::Admin], true);
    }

    public function canCreateTasks(): bool
    {
        return in_array($this, [self::Owner, self::Admin, self::Developer], true);
    }

    /** Owners, admins and developers are paid seats on the Team plan; reviewers and viewers are free, so clients can sign off work. */
    public function isPaidSeat(): bool
    {
        return in_array($this, self::paidSeats(), true);
    }

    /** @return list<self> */
    public static function paidSeats(): array
    {
        return [self::Owner, self::Admin, self::Developer];
    }

    /** Lower is more senior. */
    public function rank(): int
    {
        return array_search($this, self::cases(), true);
    }

    public function isAtLeast(self $role): bool
    {
        return $this->rank() <= $role->rank();
    }

    /** @return list<self> The settings a team can choose for who approves plans and signs off UAT. */
    public static function approverChoices(): array
    {
        return [self::Admin, self::Developer, self::Reviewer];
    }

    public function approverChoiceLabel(): string
    {
        return match ($this) {
            self::Admin => 'Owners and admins',
            self::Developer => 'Owners, admins and developers',
            default => 'Everyone except viewers',
        };
    }

    public function canReview(): bool
    {
        return $this !== self::Viewer;
    }
}
