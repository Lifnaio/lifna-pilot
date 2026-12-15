<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RecordLastSeen
{
    public const EVERY_MINUTES = 5;

    // Sessions can't say this on Laravel Cloud, where they live in Valkey, so the user row keeps it.
    // Written at most every few minutes, straight to the table so updated_at and model events stay untouched.
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && ($user->last_seen_at === null || $user->last_seen_at->lt(now()->subMinutes(self::EVERY_MINUTES)))) {
            $user->newQuery()->toBase()->where('id', $user->id)->update(['last_seen_at' => $now = now()]);
            $user->forceFill(['last_seen_at' => $now])->syncOriginalAttribute('last_seen_at');
        }

        return $next($request);
    }
}
