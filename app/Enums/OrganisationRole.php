<?php

namespace App\Enums;

enum OrganisationRole: string
{
    case Owner = 'owner';
    case Admin = 'admin';
    case Developer = 'developer';
    case Reviewer = 'reviewer';
    case Viewer = 'viewer';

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
