<?php

use App\Services\Repositories\ComposerLockFailed;
use App\Services\Repositories\ComposerLocks;

beforeEach(fn () => config()->set('pilot.composer.enabled', true));

test('Composer only resolves versions, with none of Pilot\'s environment or the repository\'s config', function () {
    $runs = fakeComposer();
    putenv('PILOT_TEST_SECRET=hunter2');

    $lock = app(ComposerLocks::class)->refresh(DRUPAL_MANIFEST, '{"content-hash": "old"}', ['drupal/core-*', 'guzzlehttp/guzzle']);

    expect($lock)->toContain('"new"');
    $run = $runs[0];
    expect($run['command'])->toContain('update', 'drupal/core-*', 'guzzlehttp/guzzle', '--with-all-dependencies', '--no-install', '--no-scripts', '--no-plugins', '--no-interaction')
        ->and($run['env']['PILOT_TEST_SECRET'])->toBeFalse()
        ->and($run['env']['COMPOSER_HOME'])->toEndWith('/home')
        ->and(array_key_exists('PATH', $run['env']))->toBeFalse();

    $manifest = json_decode($run['manifest'], true);
    expect($manifest['config'])->toBe(['platform' => ['php' => '8.3.0']])
        ->and($manifest)->not->toHaveKey('scripts')
        ->and($manifest['require'])->toHaveKey('drupal/core-recommended');
    putenv('PILOT_TEST_SECRET');
});

test('with no packages named, only the lock\'s hash is brought up to date', function () {
    $runs = fakeComposer();

    app(ComposerLocks::class)->refresh('{"require": {}}', '{}', []);

    expect($runs[0]['command'])->toContain('--lock')->not->toContain('--with-all-dependencies');
});

test('package sources other than the allowed public registries are refused before Composer runs', function (array $repositories) {
    $runs = fakeComposer();

    expect(fn () => app(ComposerLocks::class)->refresh(json_encode(['require' => [], 'repositories' => $repositories]), '{}', []))
        ->toThrow(ComposerLockFailed::class, 'a person needs to run composer update');
    expect($runs)->toHaveCount(0);
})->with([
    'a git repository' => [[['type' => 'vcs', 'url' => 'https://github.com/acme/private-module']]],
    'a local path' => [[['type' => 'path', 'url' => '/etc']]],
    'a private registry' => [[['type' => 'composer', 'url' => 'https://repo.acme.internal']]],
    'plain http' => [[['type' => 'composer', 'url' => 'http://packages.drupal.org/8']]],
    'a look-alike host' => [[['type' => 'composer', 'url' => 'https://evilpackagist.org']]],
]);

test('turning a registry off and registries the operator allows are fine', function () {
    fakeComposer();

    $lock = app(ComposerLocks::class)->refresh(json_encode(['require' => [], 'repositories' => [
        ['packagist.org' => false], ['type' => 'composer', 'url' => 'https://packages.drupal.org/8'], ['type' => 'composer', 'url' => 'https://asset-packagist.org'],
    ]]), '{}', []);

    expect($lock)->toContain('new');
});

test('the merge plugin and bad package names are refused', function () {
    fakeComposer();

    expect(fn () => app(ComposerLocks::class)->refresh('{"extra": {"merge-plugin": {"include": ["modules/*/composer.json"]}}}', '{}', []))
        ->toThrow(ComposerLockFailed::class, 'merge plugin');
    expect(fn () => app(ComposerLocks::class)->refresh('{}', '{}', ['--working-dir=/etc']))
        ->toThrow(ComposerLockFailed::class, 'isn\'t a package name');
});

test('nothing runs while the operator hasn\'t turned Composer on', function () {
    config()->set('pilot.composer.enabled', false);
    $runs = fakeComposer();

    expect(fn () => app(ComposerLocks::class)->refresh('{}', '{}', []))->toThrow(ComposerLockFailed::class, 'turned off');
    expect($runs)->toHaveCount(0);
});

test('the packages whose requirements changed are the ones updated', function () {
    $before = '{"require": {"drupal/core-recommended": "11.4.14", "php": ">=8.3", "drush/drush": "^13"}, "require-dev": {"drupal/devel": "^5"}}';
    $after = '{"require": {"drupal/core-recommended": "11.4.15", "php": ">=8.4", "guzzlehttp/guzzle": "^7.9"}, "require-dev": {"drupal/devel": "^5"}}';

    expect(app(ComposerLocks::class)->changedPackages($before, $after))->toEqualCanonicalizing(['drupal/core-recommended', 'guzzlehttp/guzzle', 'drush/drush']);
});

test('empty objects in composer.json stay objects, so the lock\'s content hash still matches', function () {
    $runs = fakeComposer();

    app(ComposerLocks::class)->refresh('{"require": {"drupal/core": "^11"}, "extra": {"patches": {}}, "config": {"sort-packages": true}}', '{}', []);

    expect($runs[0]['manifest'])->toContain('"patches": {}')->not->toContain('sort-packages');
});
