<?php

namespace App\Models;

use App\Services\Demo\DemoMode;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\TwoFactorAuthenticatable;

#[Fillable(['name', 'email', 'password', 'github_username', 'email_when_needed', 'email_review_requests', 'email_testing_requests', 'email_failures', 'push_when_needed', 'push_review_requests', 'push_testing_requests', 'push_failures', 'push_task_names', 'app_badge'])]
#[Hidden(['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes'])]
class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, TwoFactorAuthenticatable;

    /**
     * The email switches on the Notifications settings page: tasks that need me, review requests (and
     * being added or mentioned), testing requests, and failures on tasks I picked up.
     */
    public const EMAIL_PREFERENCES = ['email_when_needed', 'email_review_requests', 'email_testing_requests', 'email_failures'];

    /** The same four for push notifications, on the devices the person turned them on for. */
    public const PUSH_PREFERENCES = ['push_when_needed', 'push_review_requests', 'push_testing_requests', 'push_failures'];

    protected static function booted(): void
    {
        // Repository grants belong to the GitHub account they were checked for (A49), so they go
        // the moment that account is unlinked or swapped, however that happens.
        static::updated(function (User $user) {
            if ($user->wasChanged('github_user_id')) {
                DB::table('repository_access')->where('user_id', $user->id)->delete();
            }
        });
    }

    /** @var array<string, mixed> */
    protected $attributes = ['email_when_needed' => true, 'email_review_requests' => true, 'email_testing_requests' => true, 'email_failures' => true,
        'push_when_needed' => true, 'push_review_requests' => true, 'push_testing_requests' => true, 'push_failures' => true, 'push_task_names' => false, 'app_badge' => true];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'two_factor_confirmed_at' => 'datetime',
            'password' => 'hashed',
            'github_user_id' => 'integer',
            'github_linked_at' => 'datetime',
            'super_admin_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'email_when_needed' => 'boolean',
            'email_review_requests' => 'boolean',
            'email_testing_requests' => 'boolean',
            'email_failures' => 'boolean',
            'push_when_needed' => 'boolean',
            'push_review_requests' => 'boolean',
            'push_testing_requests' => 'boolean',
            'push_failures' => 'boolean',
            'push_task_names' => 'boolean',
            'app_badge' => 'boolean',
            'blocked_at' => 'datetime',
            'erased_at' => 'datetime',
            'dashboard_layout' => 'array',
        ];
    }

    // One place for the operator's switch, so the verified middleware, the banner and the sign-up email all follow it.
    public function hasVerifiedEmail(): bool
    {
        return ! config('pilot.email_verification') || $this->email_verified_at !== null;
    }

    /** A username typed on the Tickets tab is a preference; only a linked account was proven through GitHub. */
    public function hasLinkedGitHub(): bool
    {
        return $this->github_user_id !== null;
    }

    /**
     * GitHub serves a public photo for every account by its numeric id, so nothing extra is stored and the photo
     * goes away as soon as the link is removed.
     */
    public function avatarUrl(int $size = 64): ?string
    {
        // Test accounts link made-up GitHub ids, which belong to real people (decision A56).
        if (! $this->hasLinkedGitHub() || DemoMode::isDemoEmail($this->email)) {
            return null;
        }

        return 'https://avatars.githubusercontent.com/u/'.$this->github_user_id.'?s='.$size.'&v=4';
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

    // Erased accounts are anonymised, not deleted, so the audit trail keeps pointing at a row.
    public function isErased(): bool
    {
        return $this->erased_at !== null;
    }

    /** @return BelongsToMany<Organisation, $this, Membership, 'membership'> */
    public function organisations(): BelongsToMany
    {
        return $this->belongsToMany(Organisation::class)
            ->using(Membership::class)
            ->as('membership')
            ->withPivot('role', 'push_muted')
            ->withTimestamps();
    }

    /** The first team, by name, that requires two-factor authentication of its members, if any. */
    public function teamRequiringTwoFactor(): ?Organisation
    {
        return $this->organisations()->where('personal', false)->whereNotNull('two_factor_required_at')->orderBy('name')->first();
    }

    /** @return HasOne<FigmaConnection, $this> */
    public function figmaConnection(): HasOne
    {
        return $this->hasOne(FigmaConnection::class);
    }
}
