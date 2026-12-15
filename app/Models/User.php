<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'password', 'github_username', 'email_when_needed'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /** @var array<string, mixed> */
    protected $attributes = ['email_when_needed' => true];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'github_user_id' => 'integer',
            'github_linked_at' => 'datetime',
            'super_admin_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'email_when_needed' => 'boolean',
            'blocked_at' => 'datetime',
        ];
    }

    /** A username typed on the Tickets tab is a preference; only a linked account was proven through GitHub. */
    public function hasLinkedGitHub(): bool
    {
        return $this->github_user_id !== null;
    }

    // Granted only with `pilot:super-admin`, never through a web form, so the column stays out of Fillable.
    public function isSuperAdmin(): bool
    {
        return $this->super_admin_at !== null;
    }

    // Set only by a super admin, so like super_admin_at it stays out of Fillable.
    public function isBlocked(): bool
    {
        return $this->blocked_at !== null;
    }

    /** @return BelongsToMany<Organisation, $this, Membership, 'membership'> */
    public function organisations(): BelongsToMany
    {
        return $this->belongsToMany(Organisation::class)
            ->using(Membership::class)
            ->as('membership')
            ->withPivot('role')
            ->withTimestamps();
    }
}
