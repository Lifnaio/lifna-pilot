<?php

namespace App\Http\Middleware;

use App\Services\Navigation\SettingsNavigation;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Notes the task page someone had open, so Settings can offer Back to tasks that lands there. */
class RememberTasksPage
{
    public function __construct(private readonly SettingsNavigation $navigation) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($request->user()) {
            $this->navigation->rememberTasksPage($request, $response->getStatusCode(), $response->headers->get('Content-Type'));
        }

        return $response;
    }
}
