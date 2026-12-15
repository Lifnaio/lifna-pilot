<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A team's API token for a log search service, such as Logz.io, in one of its regions. */
#[Fillable(['organisation_id', 'provider', 'region', 'credential', 'credential_hint', 'verified_at', 'created_by'])]
#[Hidden(['credential'])]
class LogConnection extends Model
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
