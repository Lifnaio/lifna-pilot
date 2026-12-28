<?php

namespace App\Services\Notifications;

use Illuminate\Support\Facades\URL;

/**
 * Builds the links that go into emails from APP_URL, never from the request being handled. Behind a trusted proxy the
 * request's host can come from a header its sender wrote, and a password reset link pointing at their site hands
 * them the token.
 */
class EmailLinks
{
    /** @param  array<int|string, mixed>|mixed  $parameters */
    public static function route(string $name, mixed $parameters = []): string
    {
        return self::build(fn () => route($name, $parameters));
    }

    /** @param  callable(): string  $link */
    public static function build(callable $link): string
    {
        URL::forceRootUrl(config('app.url'));

        try {
            return $link();
        } finally {
            URL::forceRootUrl(null);
        }
    }
}
