<?php

use App\Enums\OrganisationRole;
use App\Models\Organisation;
use App\Models\User;
use Symfony\Component\Finder\Finder;

test('signed-in pages set the theme before first paint, under the CSP nonce, and offer a theme switch', function () {
    $user = User::factory()->create();
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => OrganisationRole::Owner]);

    $response = $this->actingAs($user)->get(route('dashboard'))->assertOk();

    preg_match("/'nonce-([^']+)'/", $response->headers->get('Content-Security-Policy'), $nonce);

    expect($response->getContent())
        ->toContain('<script  nonce="'.$nonce[1].'" >')
        ->toContain("localStorage.getItem('lifna-theme')")
        ->toContain('data-theme-choice="dark"')
        ->toContain('data-theme-choice="system"');
});

test('guest pages follow the saved theme too', function () {
    expect($this->get(route('login'))->assertOk()->getContent())->toContain("localStorage.getItem('lifna-theme')");
});

test('views use theme tokens, not raw Tailwind palette colours that stay light in dark mode', function () {
    $raw = '/(?<![\w-])(?:[\w\[\]=\/.&:()!-]*:)?!?(?:bg|text|border|ring|divide|outline|fill|stroke|from|via|to|placeholder|shadow)-(?:slate|gray|zinc|neutral|stone|red|orange|amber|yellow|lime|green|emerald|teal|cyan|sky|blue|indigo|violet|purple|fuchsia|pink|rose)-\d{2,3}\b|(?<![\w-])(?:bg|text|border|ring)-white\b/';
    $offenders = [];

    $files = Finder::create()->files()->in([resource_path('views'), resource_path('js')])->exclude('vendor')->name(['*.blade.php', '*.js']);
    foreach ($files as $file) {
        if (preg_match_all($raw, $file->getContents(), $matches)) {
            $offenders[$file->getRelativePathname()] = array_values(array_unique($matches[0]));
        }
    }

    expect($offenders)->toBe([]);
});
