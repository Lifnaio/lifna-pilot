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

    public function canReview(): bool
    {
        return $this !== self::Viewer;
    }
}
