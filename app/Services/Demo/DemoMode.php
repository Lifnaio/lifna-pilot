<?php

namespace App\Services\Demo;

use App\Models\User;
use Illuminate\Support\Facades\Schema;

/**
 * Whether this installation is a demonstration environment (decision A56), and whether its database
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

        // Without a database there is nothing to check accounts in, and asking would only fail with a driver error.
        if ($database = self::databaseRefusal()) {
            return [...$refusals, $database];
        }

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

    /**
     * Extra validation for any address added to a demonstration environment. A real one would make the next
     * deployment refuse to seed (see refusals()), and nothing could be delivered to it anyway.
     *
     * @return list<string>
     */
    public static function emailRules(): array
    {
        return self::active() ? ['ends_with:@'.self::EMAIL_DOMAIN] : [];
    }

    public static function emailMessage(): string
    {
        return 'This is a demonstration, so use a made-up address ending @'.self::EMAIL_DOMAIN.'.';
    }

    /**
     * Why the demo commands can't use the database, or null when they can. A preview with no database attached falls
     * back to Laravel's default SQLite file, which doesn't exist on the server and wouldn't survive a deployment.
     */
    public static function databaseRefusal(): ?string
    {
        $attach = 'Attach a database to this environment (on Laravel Cloud: Infrastructure, Database, Laravel MySQL), redeploy, then run the command again.';

        if (! config('pilot.demo.database_configured')) {
            return 'No database is configured: DB_CONNECTION is not set, so Laravel would use a SQLite file inside the app. '.$attach;
        }

        $connection = (string) config('database.default');
        $path = (string) config("database.connections.{$connection}.database");

        if (config("database.connections.{$connection}.driver") === 'sqlite' && $path !== ':memory:' && ! is_file($path)) {
            return "The SQLite database file {$path} does not exist. ".$attach;
        }

        return null;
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
