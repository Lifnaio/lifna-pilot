<?php

namespace App\Services\Legal;

use App\Models\TermsAcceptance;
use App\Models\User;
use App\Services\Accounts\AccountAudit;

/** Which version of the terms each person accepted (decision A94). Does nothing until the operator turns it on. */
class Terms
{
    public function __construct(private readonly AccountAudit $audit) {}

    public static function required(): bool
    {
        return (bool) config('pilot.terms.required');
    }

    public static function version(): string
    {
        return (string) config('pilot.terms.version');
    }

    public function mustAccept(User $user): bool
    {
        return self::required() && ! TermsAcceptance::where('user_id', $user->id)->where('version', self::version())->exists();
    }

    /**
     * Records acceptance of the version the person was shown. False when they were shown none (pilot:create-user), or when that is no longer the current one, as after a
     * release made while the page was open: they haven't seen the new wording, so it can't be recorded as accepted.
     */
    public function accept(User $user, ?string $shown, string $via): bool
    {
        if (! self::required() || $shown !== self::version()) {
            return false;
        }

        $acceptance = TermsAcceptance::firstOrCreate(['user_id' => $user->id, 'version' => $shown], ['accepted_at' => now()]);

        if ($acceptance->wasRecentlyCreated) {
            $this->audit->record($user, 'account.terms_accepted', ['version' => $shown, 'via' => $via]);
        }

        return true;
    }
}
