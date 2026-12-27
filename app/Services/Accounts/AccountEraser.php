<?php

namespace App\Services\Accounts;

use App\Enums\OrganisationRole;
use App\Jobs\SyncBillingSeats;
use App\Models\FeatureRequest;
use App\Models\FeatureVote;
use App\Models\FigmaConnection;
use App\Models\GitLabConnection;
use App\Models\JiraAccountMatch;
use App\Models\JiraConnection;
use App\Models\Organisation;
use App\Models\OrganisationInvitation;
use App\Models\PushDevice;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Billing\Billing;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Erases a person for a GDPR request by anonymising the account rather than deleting the row, so the
 * append-only audit trail and their teams' tasks still point somewhere (A36). What they wrote in a
 * team's tasks stays with that team; who they are does not.
 */
class AccountEraser
{
    public const NAME = 'Erased user';

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly Billing $billing,
    ) {}

    /**
     * Teams that would be left without an owner, so the person can't be erased yet.
     *
     * @return Collection<int, Organisation>
     */
    public function blockingTeams(User $user): Collection
    {
        return $user->organisations()->where('personal', false)->withCount('members')->get()
            ->filter(fn (Organisation $team) => $team->membership->role === OrganisationRole::Owner
                && $team->members_count > 1
                && ! $team->members()->wherePivot('role', OrganisationRole::Owner->value)->whereKeyNot($user->id)->exists())
            ->values();
    }

    public function erase(User $admin, User $user): void
    {
        $blocking = $this->blockingTeams($user);

        if ($blocking->isNotEmpty()) {
            throw ValidationException::withMessages(['person' => 'They are the only owner of '.$blocking->pluck('name')->join(', ', ' and ').'. Make someone else an owner first.']);
        }

        $teams = $user->organisations()->withCount('members')->get();
        // Their personal workspace and any team with nobody else in it would be left with no one, so they go too.
        [$alone, $shared] = $teams->partition(fn (Organisation $team) => $team->personal || $team->members_count === 1);

        $paying = $alone->filter(fn (Organisation $team) => $this->billing->paying($team));
        if ($paying->isNotEmpty()) {
            throw ValidationException::withMessages(['person' => $paying->pluck('name')->join(', ', ' and ').' still has a paid plan. Cancel it in Stripe first.']);
        }

        DB::transaction(function () use ($admin, $user, $alone, $shared): void {
            foreach ($shared as $team) {
                $team->members()->detach($user->id);
                $this->audit->record($team, $admin, 'member.removed', $user, ['via' => 'erasure']);
            }

            foreach ($alone as $team) {
                $this->audit->record($team, $admin, 'organisation.deleted', $team, ['via' => 'erasure']);
                $team->delete();
            }

            // Credentials Pilot used to act as them must stop working with the account.
            JiraConnection::where('user_id', $user->id)->delete();
            GitLabConnection::where('user_id', $user->id)->delete();
            FigmaConnection::where('user_id', $user->id)->delete();
            PushDevice::where('user_id', $user->id)->delete();
            DB::table('notification_badges')->where('user_id', $user->id)->delete();
            JiraAccountMatch::where('user_id', $user->id)->delete();
            FeatureVote::where('user_id', $user->id)->delete();
            FeatureRequest::where('user_id', $user->id)->delete();
            DB::table('task_collaborators')->where('user_id', $user->id)->delete();
            OrganisationInvitation::where('email', $user->email)->whereNull('accepted_at')->delete();
            DB::table('password_reset_tokens')->where('email', $user->email)->delete();
            DB::table(config('session.table'))->where('user_id', $user->id)->delete();

            $user->forceFill([
                'name' => self::NAME,
                'email' => "erased-{$user->id}@erased.invalid",
                'email_verified_at' => null,
                'email_when_needed' => false,
                'email_review_requests' => false,
                'email_testing_requests' => false,
                'email_failures' => false,
                'password' => Str::random(64),
                'remember_token' => Str::random(60),
                'github_username' => null,
                'github_user_id' => null,
                'github_linked_at' => null,
                'two_factor_secret' => null,
                'two_factor_recovery_codes' => null,
                'two_factor_confirmed_at' => null,
                'last_seen_at' => null,
                'dashboard_layout' => null,
                'blocked_at' => now(),
                'erased_at' => now(),
            ])->save();

            $this->audit->recordPlatform($admin, 'platform.user_erased', $user);
        });

        $shared->each(fn (Organisation $team) => SyncBillingSeats::dispatchAfterResponse($team));
    }
}
