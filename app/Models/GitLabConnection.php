<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One person's GitLab personal access token for one team and one GitLab host, so Pilot reads GitLab as that person. */
#[Fillable(['organisation_id', 'user_id', 'host', 'token', 'token_hint', 'gitlab_user_id', 'gitlab_username', 'scopes', 'expires_at', 'verified_at'])]
#[Hidden(['token'])]
class GitLabConnection extends Model
{
    protected $table = 'gitlab_connections';

    protected function casts(): array
    {
        return [
            'token' => 'encrypted',
            'gitlab_user_id' => 'integer',
            'scopes' => 'array',
            'expires_at' => 'date',
            'verified_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Organisation, $this> */
    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
