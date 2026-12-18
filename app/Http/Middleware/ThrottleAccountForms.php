<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Fortify throttles only sign-in, so scripted sign-ups and reset-email floods are limited here. Answers with a
 * form error rather than a bare 429 page, like the sign-in limit.
 */
class ThrottleAccountForms
{
    public function handle(Request $request, Closure $next): Response
    {
        $limits = $this->limitsFor($request);

        foreach ($limits as [$key, $max]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                $minutes = (int) ceil(RateLimiter::availableIn($key) / 60);

                throw ValidationException::withMessages([
                    'email' => 'Too many attempts. Try again in '.$minutes.' '.Str::plural('minute', $minutes).'.',
                ]);
            }
        }

        foreach ($limits as [$key, , $decay]) {
            RateLimiter::hit($key, $decay);
        }

        return $next($request);
    }

    /** @return list<array{string, int, int}> key, attempts allowed, window in seconds */
    private function limitsFor(Request $request): array
    {
        $ip = (string) $request->ip();
        $email = Str::lower(trim((string) $request->input('email')));

        return match ($request->isMethod('post') ? $request->route()?->getName() : null) {
            'register.store' => [['register:'.$ip, 10, 3600]],
            'password.email', 'password.update' => [
                ['password-reset:ip:'.$ip, 5, 60],
                ['password-reset:email:'.sha1($email), 10, 3600],
            ],
            default => [],
        };
    }
}
