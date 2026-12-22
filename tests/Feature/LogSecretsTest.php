<?php

use App\Services\Hosting\HostingDeployment;
use App\Services\Logs\LogRedactor;

test('credentials are masked in logs people read, and what they need to fix a build stays', function () {
    $log = implode("\n", [
        'export STRIPE_SECRET=sk_live_abcdefghijklmnop',
        'Authorization: Bearer abc.def.ghijklmnop',
        'DATABASE_URL=mysql://pilot:hunter2@db.internal/pilot',
        'Cloning https://x-access-token:ghs_abcdefghijklmnopqrst@github.com/acme/shop.git',
        'Artifact https://files.example.test/a.zip?X-Amz-Signature=0123456789abcdef&part=2',
        'HEAD is now at 9f86d081884c7d659a2feaa0c55ad015a3bf4f1b by dev@example.test from 10.0.0.4',
    ]);

    $shown = app(LogRedactor::class)->redactSecrets($log);

    expect($shown)->not->toContain('sk_live_')->not->toContain('ghijklmnop')->not->toContain('hunter2')->not->toContain('ghs_')->not->toContain('0123456789abcdef')
        ->toContain('9f86d081884c7d659a2feaa0c55ad015a3bf4f1b')
        ->toContain('dev@example.test')
        ->toContain('10.0.0.4')
        ->toContain('part=2')
        ->and(substr_count($shown, "\n"))->toBe(substr_count($log, "\n"));
});

test('a private key is masked across its lines without moving the lines after it', function () {
    $shown = app(LogRedactor::class)->redactSecrets("one\n-----BEGIN RSA PRIVATE KEY-----\nMIIabc\nxyz\n-----END RSA PRIVATE KEY-----\nsix");

    expect($shown)->not->toContain('MIIabc')->and(explode("\n", $shown)[5])->toBe('six');

    // A key whose end was never printed is masked to the end of the log.
    expect(app(LogRedactor::class)->redactSecrets("one\n-----BEGIN PRIVATE KEY-----\nMIIabc\nxyz"))->not->toContain('MIIabc')->not->toContain('xyz');
});

test('deploy logs are masked before they are cut, so a cut never leaves a bare secret', function () {
    [$tail] = HostingDeployment::tail(str_repeat("line\n", 400).'DB_PASSWORD='.str_repeat('s3cret', 20));

    expect($tail)->toContain('DB_PASSWORD=[secret]')->not->toContain('s3cret');
});

test('one very long line is shortened, and says so', function () {
    expect(app(LogRedactor::class)->redactSecrets(str_repeat('ab ', 3000)))->toContain('rest of a very long line left out');
});
