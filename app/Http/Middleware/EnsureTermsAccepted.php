<?php

namespace App\Http\Middleware;

use App\Services\Legal\Terms;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Where the operator requires it, someone who hasn't accepted the current terms is asked before they carry on. */
class EnsureTermsAccepted
{
    public const RETURN_TO = 'terms.return_to';

    private const ALLOWED = ['terms', 'terms.*', 'privacy', 'verification.*', 'logout'];

    public function __construct(private readonly Terms $terms) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || $request->routeIs(...self::ALLOWED) || ! $this->terms->mustAccept($user)) {
            return $next($request);
        }

        // Pages already open keep asking for updates in the background; those must not become the page to return to.
        if ($request->expectsJson() || $request->ajax()) {
            return response()->json(['message' => 'The terms of service have changed. Reload the page to read and accept them.'], 403);
        }

        if ($request->isMethod('GET')) {
            $request->session()->put(self::RETURN_TO, $request->fullUrl());
        }

        return redirect()->route('terms.accept');
    }
}
