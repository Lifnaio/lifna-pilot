<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A team that requires two-step sign-in requires it on every page, not only while it is the current team: its
 * projects and tasks open by URL from any team. Until it is on, only the account page and signing out work.
 */
class EnsureTwoFactorWhenRequired
{
    private const ALLOWED = [
        'settings.account',
        'two-factor.*',
        'password.confirm',
        'password.confirmation',
        'password.confirm.store',
        'user-password.update',
        'user-profile-information.update',
        'verification.*',
        'logout',
        'privacy',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || $user->hasEnabledTwoFactorAuthentication() || $request->routeIs(...self::ALLOWED)) {
            return $next($request);
        }

        $team = $user->organisations()->where('personal', false)->whereNotNull('two_factor_required_at')->orderBy('name')->first();

        if (! $team) {
            return $next($request);
        }

        $message = "{$team->name} asks everyone to use two-step sign-in. Turn it on below to carry on.";

        return $request->expectsJson()
            ? response()->json(['message' => $message], 403)
            : redirect()->to(route('settings.account').'#two-factor')->with('error', $message);
    }
}
