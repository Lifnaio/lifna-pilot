<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A team's read-only credential for one hosting provider, such as an Upsun API token. */
#[Fillable(['organisation_id', 'provider', 'credential', 'credential_hint', 'label', 'verified_at', 'created_by'])]
#[Hidden(['credential'])]
class HostingConnection extends Model
{
    protected function casts(): array
    {
        return [
            'credential' => 'encrypted',
            'verified_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Organisation, $this> */
    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }
}
