<?php

namespace App\Http\Middleware;

use App\Services\Demo\DemoMode;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureSuperAdmin
{
    // A 404, like other places outsiders can't see, so the area doesn't advertise itself.
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->user()?->isSuperAdmin(), 404);

        // One password must not be enough to open every team on the installation (A89). Test accounts in a demonstration share one, so there it is.
        if (! $request->user()->hasEnabledTwoFactorAuthentication() && ! DemoMode::active()) {
            if ($request->isMethod('GET')) {
                $request->session()->put(EnsureTwoFactorWhenRequired::RETURN_TO, $request->fullUrl());
            }

            // That page says why. A flashed message would be used up by the password page in between.
            return redirect()->route('settings.two-factor.setup');
        }

        return $next($request);
    }
}
