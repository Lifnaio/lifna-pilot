<?php

use App\Services\Repositories\SitePhpVersion;

function sitePhp(array $files, array $manifest = [], string $dir = ''): ?array
{
    return app(SitePhpVersion::class)->detect($manifest, fn (string $path) => $files[$path] ?? null, $dir);
}

test('the site\'s PHP comes from its hosting and local development files', function (array $files, string $version, string $from) {
    expect(sitePhp($files, ['require' => ['php' => '>=8.1']]))->toBe(['version' => $version, 'from' => $from]);
})->with([
    'DDEV' => [['.ddev/config.yaml' => "name: shop\ntype: drupal11\nphp_version: \"8.3\"\n"], '8.3', '.ddev/config.yaml'],
    'Upsun' => [['.upsun/config.yaml' => "applications:\n  app:\n    type: 'php:8.4'\n"], '8.4', '.upsun/config.yaml'],
    'Platform.sh' => [['.platform.app.yaml' => "name: app\ntype: php:8.2\n"], '8.2', '.platform.app.yaml'],
    'Lando' => [['.lando.yml' => "recipe: drupal11\nconfig:\n  php: '8.3'\n"], '8.3', '.lando.yml'],
    'DDEV wins over Lando' => [['.ddev/config.yaml' => 'php_version: "8.4"', '.lando.yml' => "config:\n  php: '8.1'\n"], '8.4', '.ddev/config.yaml'],
]);

test('files beside a composer.json in a folder come before the repository root\'s', function () {
    $files = ['site/.ddev/config.yaml' => 'php_version: "8.2"', '.ddev/config.yaml' => 'php_version: "8.4"'];

    expect(sitePhp($files, [], 'site'))->toBe(['version' => '8.2', 'from' => 'site/.ddev/config.yaml'])
        ->and(sitePhp(['.ddev/config.yaml' => 'php_version: "8.4"'], [], 'site'))->toBe(['version' => '8.4', 'from' => '.ddev/config.yaml']);
});

test('without those files, the lowest PHP composer.json allows is used', function () {
    expect(sitePhp([], ['require' => ['php' => '^8.3']]))->toBe(['version' => '8.3', 'from' => 'the lowest PHP composer.json allows'])
        ->and(sitePhp([], ['require' => ['php' => '>=8.1 <8.5']])['version'])->toBe('8.1')
        ->and(sitePhp([], ['require' => ['php' => '*']]))->toBeNull()
        ->and(sitePhp([], ['require' => ['drupal/core' => '^11']]))->toBeNull();
});
