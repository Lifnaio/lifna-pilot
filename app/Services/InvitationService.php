<?php

namespace App\Services;

use App\Actions\Fortify\CreateNewUser;
use App\Enums\OrganisationRole;
use App\Jobs\SyncBillingSeats;
use App\Models\Organisation;
use App\Models\OrganisationInvitation;
use App\Models\User;
use App\Notifications\OrganisationInvitationNotification;
use App\Services\Billing\Billing;
use App\Services\Legal\Terms;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use InvalidArgumentException;
use Throwable;

class InvitationService
{
    public const EXPIRES_IN_DAYS = 7;

    public function __construct(
        private readonly OrganisationService $organisations,
        private readonly AuditLogger $audit,
        private readonly Billing $billing,
        private readonly Terms $terms,
    ) {}

    public function invite(Organisation $organisation, User $actor, string $email, OrganisationRole $role): OrganisationInvitation
    {
        if ($organisation->personal) {
            throw new InvalidArgumentException('Personal workspaces cannot have other members. Create a team first.');
        }

        $this->organisations->assertCanAssign($organisation, $actor, null, $role);
        $email = mb_strtolower(trim($email));

        if ($organisation->members()->whereRaw('lower(email) = ?', [$email])->exists()) {
            throw new InvalidArgumentException('That person is already a member.');
        }

        // A new invitation replaces any live one to the same address, so don't count that one twice.
        $replacing = $organisation->invitations()->pending()->where('email', $email)->first();
        $this->billing->assertCanAddSeat($organisation, $role, $replacing?->role);

        [$invitation, $token] = DB::transaction(function () use ($organisation, $actor, $email, $role): array {
            // One live invitation per address, so an old link can't be used after a new one with a different role.
            $organisation->invitations()->where('email', $email)->whereNull('accepted_at')->delete();

            $token = $this->newToken();
            $invitation = $organisation->invitations()->create([
                'email' => $email,
                'role' => $role,
                'token_hash' => hash('sha256', $token),
                'invited_by' => $actor->id,
                'expires_at' => now()->addDays(self::EXPIRES_IN_DAYS),
            ]);

            $this->audit->record($organisation, $actor, 'member.invited', $invitation, ['role' => $role->value]);

            return [$invitation, $token];
        });

        $this->send($invitation, $token);

        return $invitation;
    }

    public function resend(OrganisationInvitation $invitation, User $actor): void
    {
        $this->organisations->assertCanAssign($invitation->organisation, $actor, null, $invitation->role);

        // An expired invitation gave its seat back, so sending it again needs a free one.
        if ($invitation->expires_at->isPast()) {
            $this->billing->assertCanAddSeat($invitation->organisation, $invitation->role);
        }

        $token = $this->newToken();
        $invitation->update([
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addDays(self::EXPIRES_IN_DAYS),
        ]);

        $this->audit->record($invitation->organisation, $actor, 'member.invitation_resent', $invitation);
        $this->send($invitation, $token);
    }

    public function revoke(OrganisationInvitation $invitation, User $actor): void
    {
        $this->organisations->assertCanAssign($invitation->organisation, $actor, null, $invitation->role);

        $invitation->delete();
        $this->audit->record($invitation->organisation, $actor, 'member.invitation_revoked', $invitation, ['role' => $invitation->role->value]);
    }

    public function accept(OrganisationInvitation $invitation, User $user): Organisation
    {
        if (mb_strtolower($user->email) !== $invitation->email) {
            throw new AuthorizationException('This invitation was sent to a different email address.');
        }

        $organisation = DB::transaction(function () use ($invitation, $user): Organisation {
            $fresh = OrganisationInvitation::pending()->whereKey($invitation->id)->lockForUpdate()->first();

            if (! $fresh) {
                throw new InvalidArgumentException('This invitation has expired or has already been used.');
            }

            $organisation = $fresh->organisation;

            if (! $organisation->members()->whereKey($user->id)->exists()) {
                $organisation->members()->attach($user->id, ['role' => $fresh->role]);
            }

            $fresh->update(['accepted_at' => now()]);
            $this->audit->record($organisation, $user, 'member.joined', $user, ['role' => $fresh->role->value, 'invitation_id' => $fresh->id]);

            return $organisation;
        });

        SyncBillingSeats::dispatchAfterResponse($organisation);

        return $organisation;
    }

    /**
     * Sign-up through an invitation works even when public registration is off,
     * because the emailed link proves the address and an admin chose to let them in.
     *
     * @param  array<string, string>  $input
     */
    public function registerAndAccept(OrganisationInvitation $invitation, array $input): User
    {
        return DB::transaction(function () use ($invitation, $input): User {
            $user = app(CreateNewUser::class)->create([...$input, 'email' => $invitation->email], withWorkspace: false);
            $user->forceFill(['email_verified_at' => now()])->save();
            $this->accept($invitation, $user);
            $this->terms->accept($user, $input['terms_version'] ?? null, 'sign_up');

            return $user;
        });
    }

    private function send(OrganisationInvitation $invitation, string $token): void
    {
        try {
            Notification::route('mail', $invitation->email)
                ->notify(new OrganisationInvitationNotification($invitation, $token));
        } catch (Throwable $e) {
            // The invitation is saved either way, so an admin can fix mail settings and resend
            // instead of seeing a server error. The token is never logged.
            Log::error('Invitation email could not be sent', [
                'invitation_id' => $invitation->id,
                'mailer' => config('mail.default'),
                'error' => $e::class.': '.$e->getMessage(),
            ]);

            throw new InvitationEmailFailed("The invitation to {$invitation->email} is saved, but the email could not be sent. Check the mail settings, then use Resend.", previous: $e);
        }
    }

    private function newToken(): string
    {
        return bin2hex(random_bytes(32));
    }
}
