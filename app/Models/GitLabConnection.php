<?php

namespace App\Models;

use App\Services\Repositories\RepositoryAccess;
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

    protected static function booted(): void
    {
        // Repository grants were checked as this GitLab account (A49), so they go when the token is
        // removed or now belongs to a different account.
        $forget = fn (GitLabConnection $connection) => app(RepositoryAccess::class)->forgetGitLab($connection);
        static::deleted($forget);
        static::updated(fn (GitLabConnection $connection) => $connection->wasChanged('gitlab_user_id') ? $forget($connection) : null);
    }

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

    /** A token GitLab says lacks the api scope only reads. Older GitLab doesn't say, so that is found out by trying. */
    public function onlyReads(): bool
    {
        return $this->scopes !== null && ! in_array('api', $this->scopes, true);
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
