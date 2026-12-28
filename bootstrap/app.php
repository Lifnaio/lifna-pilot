<?php

use App\Http\Middleware\EnforceRepositoryAccess;
use App\Http\Middleware\EnsureNotBlocked;
use App\Http\Middleware\EnsureTermsAccepted;
use App\Http\Middleware\EnsureTwoFactorWhenRequired;
use App\Http\Middleware\RecordLastSeen;
use App\Http\Middleware\RememberTasksPage;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Changing a password signs out every other browser, so a stolen session ends with it.
        $middleware->authenticateSessions();
        // Global rather than web-only, so error pages and webhook replies get the headers too.
        $middleware->append(SecurityHeaders::class);
        $middleware->appendToGroup('web', EnsureNotBlocked::class);
        $middleware->appendToGroup('web', EnsureTermsAccepted::class);
        $middleware->appendToGroup('web', EnsureTwoFactorWhenRequired::class);
        $middleware->appendToGroup('web', RecordLastSeen::class);
        // Before route bindings, so a task hidden from someone can still answer "restricted" or "not found".
        $middleware->appendToGroup('web', EnforceRepositoryAccess::class);
        $middleware->appendToGroup('web', RememberTasksPage::class);
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: EnforceRepositoryAccess::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Keeps provider keys out of the session when a form fails validation.
        $exceptions->dontFlash(['api_key', 'credential', 'token']);

        // An old confirmation link would otherwise get the page about roles and repository access, with no way to a new one.
        $exceptions->render(fn (HttpExceptionInterface $e, Request $request) => $e->getStatusCode() === 403 && $request->routeIs('verification.verify') && $request->user()
            ? redirect()->route('verification.notice')->with('error', 'That link has expired or belongs to another account. Send a new one to this address below.')
            : null);

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
