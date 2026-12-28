<?php

namespace App\Http\Middleware;

use App\Services\Monitoring\Monitoring;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Monitoring and Testing answer 404 until they are turned on (docs/monitoring.md), whatever links to them. */
class EnsureMonitoringEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(Monitoring::enabled(), 404);

        return $next($request);
    }
}
