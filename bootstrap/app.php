<?php

use App\Http\Middleware\EnsureNotBlocked;
use App\Http\Middleware\EnsureTwoFactorWhenRequired;
use App\Http\Middleware\RecordLastSeen;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Changing a password signs out every other browser, so a stolen session ends with it.
        $middleware->authenticateSessions();
        $middleware->appendToGroup('web', EnsureNotBlocked::class);
        $middleware->appendToGroup('web', EnsureTwoFactorWhenRequired::class);
        $middleware->appendToGroup('web', RecordLastSeen::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Keeps provider keys out of the session when a form fails validation.
        $exceptions->dontFlash(['api_key', 'credential', 'token']);

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
