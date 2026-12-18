<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $nonce = Vite::useCspNonce();

        $response = $next($request);

        $headers = [
            'Content-Security-Policy' => $this->policy($nonce),
            'X-Frame-Options' => 'DENY',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=(), usb=(), interest-cohort=()',
            'Cross-Origin-Opener-Policy' => 'same-origin',
        ];

        // Sent only over HTTPS: browsers ignore it on plain HTTP, and a local install on http:// must keep working.
        if ($request->isSecure()) {
            $headers['Strict-Transport-Security'] = 'max-age=31536000; includeSubDomains';
        }

        foreach ($headers as $name => $value) {
            // A controller that set its own, such as the stricter policy on chat screenshots, keeps it.
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        return $response;
    }

    private function policy(string $nonce): string
    {
        $dev = Vite::isRunningHot() ? ' '.rtrim(file_get_contents(Vite::hotFile()) ?: '', "/\n") : '';
        $devSocket = $dev !== '' ? ' '.preg_replace('#^http#', 'ws', trim($dev)) : '';

        return implode('; ', [
            "default-src 'self'",
            "script-src 'self' 'nonce-{$nonce}'{$dev}",
            // iconify-icon writes <style> into each icon's shadow root, which a nonce can't reach.
            "style-src 'self' 'unsafe-inline'{$dev}",
            "img-src 'self' data: blob: https://avatars.githubusercontent.com",
            "font-src 'self' data:{$dev}",
            "connect-src 'self'{$dev}{$devSocket}",
            // Ticket PDFs are fetched by Pilot's own script and shown from a blob: URL; nothing else is framed.
            'frame-src blob:',
            "object-src 'none'",
            "base-uri 'self'",
            "frame-ancestors 'none'",
            // No form-action: Chrome applies it to the redirect after a form posts, which would block
            // the GitHub, Atlassian and Stripe sign-in and checkout redirects.
        ]);
    }
}
