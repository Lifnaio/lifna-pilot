<?php

namespace App\Models;

use App\Enums\OrganisationRole;
use Illuminate\Database\Eloquent\Relations\Pivot;

class Membership extends Pivot
{
    protected $table = 'organisation_user';

    public $incrementing = true;

    protected function casts(): array
    {
        return ['role' => OrganisationRole::class, 'approves_plans' => 'boolean', 'signs_off_testing' => 'boolean', 'push_muted' => 'boolean'];
    }
}
