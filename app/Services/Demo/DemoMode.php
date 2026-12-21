<?php

namespace App\Services\Demo;

use App\Models\User;
use Illuminate\Support\Facades\Schema;

/**
 * Whether this installation is a demonstration environment (decision A55), and whether its database
 * may be seeded or reset.
 *
 * Demo mode is meant for disposable preview environments. It swaps every integration for a
 * simulation, so it only ever switches on where it can't touch a real installation: never with
 * APP_ENV=production and never on a host listed as forbidden. Seeding and resetting are refused
 * as well whenever the database holds anyone who isn't a test account.
 */
final class DemoMode
{
    /** Test accounts live on a reserved domain, so no message to them can reach a real inbox. */
    public const EMAIL_DOMAIN = 'demo.lifna.test';

    /** Whether the simulations are switched on for this request or command. */
    public static function active(): bool
    {
        return (bool) config('pilot.demo.enabled') && self::environmentRefusals() === [];
    }

    /** Asked for, but refused by the environment: shown in the seed command's output so the operator can fix it. */
    public static function requestedButRefused(): bool
    {
        return (bool) config('pilot.demo.enabled') && self::environmentRefusals() !== [];
    }

    /**
     * Why demo data must not be seeded or reset here. Empty when it is safe.
     *
     * @return list<string>
     */
    public static function refusals(): array
    {
        if (! config('pilot.demo.enabled')) {
            return ['Demo mode is off. Set PILOT_DEMO=true on the preview environment only.'];
        }

        $refusals = self::environmentRefusals();

        $others = ! Schema::hasTable('users') ? 0 : User::query()->where('email', 'not like', '%@'.self::EMAIL_DOMAIN)->count();
        if ($others > 0) {
            $refusals[] = "The database has {$others} account(s) that are not test accounts, so it is not a demonstration database. Nothing was changed.";
        }

        return $refusals;
    }

    public static function isDemoEmail(?string $email): bool
    {
        return $email !== null && str_ends_with(strtolower($email), '@'.self::EMAIL_DOMAIN);
    }

    /** @return list<string> */
    private static function environmentRefusals(): array
    {
        $refusals = [];

        if (app()->environment('production')) {
            $refusals[] = 'APP_ENV is production. Demo mode never runs there: set APP_ENV=preview on preview environments.';
        }

        $host = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
        $forbidden = array_map('strtolower', (array) config('pilot.demo.forbidden_hosts'));

        if ($host !== '' && in_array($host, $forbidden, true)) {
            $refusals[] = "APP_URL points at {$host}, which is listed in PILOT_DEMO_FORBIDDEN_HOSTS.";
        }

        return $refusals;
    }
}
