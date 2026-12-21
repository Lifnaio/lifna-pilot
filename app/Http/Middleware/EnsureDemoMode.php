<?php

namespace App\Http\Middleware;

use App\Services\Demo\DemoMode;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The simulated tools of a demonstration environment exist only while demo mode is on (decision A56). */
class EnsureDemoMode
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(DemoMode::active(), 404);

        return $next($request);
    }
}
