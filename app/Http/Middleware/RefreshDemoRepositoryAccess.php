<?php

namespace App\Http\Middleware;

use App\Services\Demo\DemoStore;
use App\Services\Repositories\RepositoryAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * In a demonstration environment nothing runs on a schedule, so the regular repository access
 * refresh (pilot:refresh-repository-access) never happens and grants would age out after a day.
 * Instead it runs here, at most once an hour per team, when someone signed in uses the app: the
 * work happens only when a person is there to see it (decision A56).
 */
class RefreshDemoRepositoryAccess
{
    public function __construct(private readonly RepositoryAccess $access, private readonly DemoStore $store) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($user = $request->user()) {
            foreach ($user->organisations()->get() as $organisation) {
                $key = 'access-refreshed:'.$organisation->id;

                if ($this->access->follows($organisation) && (int) $this->store->get($key, 0) < now()->subHour()->timestamp) {
                    $this->store->put($key, now()->timestamp);
                    RepositoryAccess::unrestricted(fn () => $this->access->refresh($organisation));
                }
            }
        }

        return $next($request);
    }
}
