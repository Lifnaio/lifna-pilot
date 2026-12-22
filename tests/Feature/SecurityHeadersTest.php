<?php

use App\Enums\OrganisationRole;
use App\Models\Organisation;
use App\Models\User;

function cspOf($response): string
{
    return (string) $response->headers->get('Content-Security-Policy');
}

test('pages send a policy that only runs Pilot\'s own scripts and can\'t be framed', function () {
    $response = $this->get('/privacy')->assertOk()
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
        ->assertHeader('Cross-Origin-Opener-Policy', 'same-origin');

    expect(cspOf($response))
        ->toContain("default-src 'self'")
        ->toContain("object-src 'none'")
        ->toContain("base-uri 'self'")
        ->toContain("frame-ancestors 'none'")
        ->toContain('frame-src blob:;')
        ->toMatch("/script-src 'self' 'nonce-[A-Za-z0-9]+'(;|$)/")
        ->not->toContain("'unsafe-eval'")
        ->and($response->headers->get('Permissions-Policy'))->toContain('camera=()');
});

test('inline scripts carry the nonce from the policy, and a new request gets a new one', function () {
    $user = User::factory()->create();
    Organisation::factory()->create()->members()->attach($user->id, ['role' => OrganisationRole::Owner]);

    $first = $this->actingAs($user)->get('/dashboard')->assertOk();
    preg_match("/'nonce-([A-Za-z0-9]+)'/", cspOf($first), $nonce);

    expect($nonce)->not->toBeEmpty()
        ->and($first->getContent())->toContain('<script type="speculationrules" nonce="'.$nonce[1].'">')
        ->and($first->getContent())->toMatch('/<script\s+nonce="'.$nonce[1].'"\s*>/');

    $second = $this->get('/dashboard');
    expect(cspOf($second))->not->toContain($nonce[1]);
});

test('pages have no inline event handlers, which the policy would block', function () {
    $offending = collect(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(resource_path('views'))))
        ->filter(fn (SplFileInfo $file) => str_ends_with($file->getFilename(), '.blade.php'))
        ->filter(fn (SplFileInfo $file) => preg_match('/\son[a-z]+\s*=\s*["\']/i', file_get_contents($file->getPathname())))
        ->map(fn (SplFileInfo $file) => str_replace(resource_path('views').'/', '', $file->getPathname()))
        ->values()
        ->all();

    expect($offending)->toBe([]);
});

test('HSTS is sent over HTTPS only, so a local install on plain HTTP keeps working', function () {
    $this->get('/privacy')->assertHeaderMissing('Strict-Transport-Security');

    $this->get('https://localhost/privacy')
        ->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
});

test('error pages and webhook replies get the headers too', function () {
    $this->get('/no-such-page')->assertNotFound()->assertHeader('X-Frame-Options', 'DENY');
    $this->post('/github/webhook')->assertHeader('X-Content-Type-Options', 'nosniff');
});

test('confirmations are data attributes that the bundled script reads', function () {
    $user = User::factory()->create();
    Organisation::factory()->create()->members()->attach($user->id, ['role' => OrganisationRole::Owner]);

    $this->actingAs($user)->get(route('members.index'))
        ->assertOk()
        ->assertSee('data-confirm="Leave this team?"', false);
});
