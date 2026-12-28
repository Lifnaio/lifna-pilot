<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A team that requires two-factor authentication requires it on every page, not only while it is the current team: its
 * projects and tasks open by URL from any team. Until it is on, only setting it up, the account page and signing out work.
 */
class EnsureTwoFactorWhenRequired
{
    public const RETURN_TO = 'two_factor.return_to';

    private const ALLOWED = [
        'settings.account',
        'settings.security',
        'settings.two-factor.*',
        'two-factor.*',
        'password.confirm',
        'password.confirmation',
        'password.confirm.store',
        'user-password.update',
        'user-profile-information.update',
        'verification.*',
        'logout',
        'privacy',
        'terms',
        'terms.*',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || $user->hasEnabledTwoFactorAuthentication() || $request->routeIs(...self::ALLOWED)) {
            return $next($request);
        }

        $team = $user->teamRequiringTwoFactor();

        if (! $team) {
            return $next($request);
        }

        $message = "{$team->name} asks everyone to use two-factor authentication. Set it up to carry on.";

        if ($request->expectsJson()) {
            return response()->json(['message' => $message], 403);
        }

        // Back to the page they asked for once it is set up, as Lifna Cloud does. Not url.intended: confirming the
        // password on the way to setup uses that one up.
        if ($request->isMethod('GET')) {
            $request->session()->put(self::RETURN_TO, $request->fullUrl());
        }

        return redirect()->route('settings.two-factor.setup')->with('error', $message);
    }
}
