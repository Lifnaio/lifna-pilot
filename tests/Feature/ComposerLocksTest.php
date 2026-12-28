<?php

use App\Services\Repositories\ComposerLockFailed;
use App\Services\Repositories\ComposerLocks;
use App\Services\Repositories\ComposerMerge;
use Composer\Package\Locker;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;

beforeEach(fn () => config()->set('pilot.composer.enabled', true));

test('Composer only resolves versions, with none of Pilot\'s environment or the repository\'s config', function () {
    $runs = fakeComposer();
    putenv('PILOT_TEST_SECRET=hunter2');

    $lock = app(ComposerLocks::class)->refresh(DRUPAL_MANIFEST, '{"content-hash": "old"}', ['drupal/core-*', 'guzzlehttp/guzzle']);

    expect($lock)->toContain('"new"');
    $run = $runs[0];
    expect($run['command'])->toContain('update', 'drupal/core-*', 'guzzlehttp/guzzle', '--with-dependencies', '--minimal-changes', '--no-install', '--no-scripts', '--no-plugins', '--no-interaction')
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

    expect($runs[0]['command'])->toContain('--lock')->not->toContain('--with-dependencies')->not->toContain('--minimal-changes');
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

test('the merge plugin is refused without the repository\'s files, and bad package names always are', function () {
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

/** The merge plugin's view of a repository: its files by path. */
function mergeSource(array $files, bool $truncated = false): ComposerMerge
{
    return new ComposerMerge(fn (string $path) => $files[$path] ?? null, fn () => ['paths' => array_keys($files), 'truncated' => $truncated]);
}

const MERGING_MANIFEST = <<<'JSON'
    {
        "require": {"drupal/core": "^10", "wikimedia/composer-merge-plugin": "^2.1"},
        "extra": {"merge-plugin": {"include": ["web/modules/custom/*/composer.json"], "require": ["config/composer.extra.json"]}}
    }
    JSON;

test('files the merge plugin includes are merged in, and the lock still matches the real composer.json', function () {
    $runs = fakeComposer("{\n    \"content-hash\": \"0123456789abcdef0123456789abcdef\",\n    \"packages\": []\n}\n");

    $lock = app(ComposerLocks::class)->refresh(MERGING_MANIFEST, '{}', ['drupal/geofield'], 'composer.json', mergeSource([
        'web/modules/custom/maps/composer.json' => '{"require": {"drupal/geofield": "^1.60", "drupal/core": "^10.3"}, "require-dev": {"drupal/devel": "^5"}}',
        'web/modules/custom/bids/composer.json' => '{"require": {"drupal/core": "^10"}, "extra": {"merge-plugin": {"include": ["sub/composer.json"]}}}',
        'web/modules/custom/bids/sub/composer.json' => '{"require": {"drupal/token": "^1.15"}}',
        'web/modules/contrib/views_ui/composer.json' => '{"require": {"drupal/not-included": "*"}}',
        'config/composer.extra.json' => '{"conflict": {"drupal/drupal": "*"}}',
    ]));

    $manifest = json_decode($runs[0]['manifest'], true);
    expect($manifest['require'])->toBe([
        'drupal/core' => '^10, ^10.3',
        'wikimedia/composer-merge-plugin' => '^2.1',
        'drupal/token' => '^1.15',
        'drupal/geofield' => '^1.60',
    ])
        ->and($manifest['require-dev'])->toBe(['drupal/devel' => '^5'])
        ->and($manifest['conflict'])->toBe(['drupal/drupal' => '*'])
        ->and(json_decode($lock, true)['content-hash'])->toBe(Locker::getContentHash(MERGING_MANIFEST));
});

test('the merge plugin\'s replace and ignore-duplicates settings decide a package required twice', function (string $setting, string $expected) {
    $runs = fakeComposer();
    $root = json_encode(['require' => ['drupal/core' => '^10'], 'extra' => ['merge-plugin' => ['include' => ['a/composer.json'], $setting => true]]]);

    app(ComposerLocks::class)->refresh($root, '{}', [], 'composer.json', mergeSource(['a/composer.json' => '{"require": {"drupal/core": "^10.3"}}']));

    expect(json_decode($runs[0]['manifest'], true)['require']['drupal/core'])->toBe($expected);
})->with([
    'replace' => ['replace', '^10.3'],
    'ignore-duplicates' => ['ignore-duplicates', '^10'],
]);

test('included files can\'t bring in other package sources or reach outside the repository', function (array $files, string $root, string $message) {
    $runs = fakeComposer();

    expect(fn () => app(ComposerLocks::class)->refresh($root, '{}', [], 'composer.json', mergeSource($files)))
        ->toThrow(ComposerLockFailed::class, $message);
    expect($runs)->toHaveCount(0);
})->with([
    'a git repository' => [['m/composer.json' => '{"repositories": [{"type": "vcs", "url": "https://github.com/acme/private"}]}'], '{"extra": {"merge-plugin": {"include": ["m/composer.json"]}}}', 'package source'],
    'a parent folder' => [[], '{"extra": {"merge-plugin": {"include": ["../secrets/composer.json"]}}}', 'outside the repository'],
    'an absolute path' => [[], '{"extra": {"merge-plugin": {"include": ["/etc/composer.json"]}}}', 'outside the repository'],
    'a required file that is missing' => [[], '{"extra": {"merge-plugin": {"require": ["m/composer.json"]}}}', 'requires'],
    'invalid JSON' => [['m/composer.json' => '{'], '{"extra": {"merge-plugin": {"include": ["m/composer.json"]}}}', 'isn\'t valid JSON'],
]);

test('a repository too large to list is left to people when it uses the merge plugin', function () {
    fakeComposer();

    expect(fn () => app(ComposerLocks::class)->refresh(MERGING_MANIFEST, '{}', [], 'composer.json', mergeSource([], truncated: true)))
        ->toThrow(ComposerLockFailed::class, 'too large');
});

test('package definitions written into composer.json are fine, since their downloads are only for installing', function () {
    $runs = fakeComposer();

    app(ComposerLocks::class)->refresh(json_encode(['require' => ['acme/leaflet' => '1.9.4'], 'repositories' => [
        ['type' => 'package', 'package' => ['name' => 'acme/leaflet', 'version' => '1.9.4', 'dist' => ['url' => 'https://github.com/Leaflet/Leaflet/archive/v1.9.4.zip', 'type' => 'zip']]],
    ]]), '{}', ['acme/leaflet']);

    expect($runs)->toHaveCount(1)
        ->and($runs[0]['command'])->toContain('--no-install');
});

test('every package source Pilot can\'t use is named at once', function () {
    fakeComposer();

    expect(fn () => app(ComposerLocks::class)->refresh(json_encode(['require' => [], 'repositories' => [
        ['type' => 'vcs', 'url' => 'https://github.com/acme/fork'],
        ['type' => 'package', 'package' => ['name' => 'acme/lib', 'version' => '1.0.0']],
        ['type' => 'path', 'url' => '../shared/*'],
    ]]), '{}', []))->toThrow(ComposerLockFailed::class, "sources Pilot can't use:\n\n- vcs https://github.com/acme/fork\n- path ../shared/*");
});

test('Composer resolves for the site\'s PHP, and the lock records no platform the site didn\'t set', function () {
    $runs = fakeComposer("{\n    \"content-hash\": \"0123456789abcdef0123456789abcdef\",\n    \"platform-dev\": {},\n    \"platform-overrides\": {\n        \"php\": \"8.3.99\"\n    },\n    \"plugin-api-version\": \"2.6.0\"\n}\n");
    $manifest = '{"require": {"drupal/core": "^11"}}';

    $lock = app(ComposerLocks::class)->refresh($manifest, '{}', ['drupal/core'], php: '8.3');

    expect(json_decode($runs[0]['manifest'], true)['config'])->toBe(['platform' => ['php' => '8.3.99']])
        ->and($lock)->not->toContain('platform-overrides')
        ->and(json_decode($lock, true))->toBe(['content-hash' => Locker::getContentHash($manifest), 'platform-dev' => [], 'plugin-api-version' => '2.6.0']);
});

test('a platform set in composer.json wins over the site\'s PHP', function () {
    $runs = fakeComposer();

    app(ComposerLocks::class)->refresh(DRUPAL_MANIFEST, '{}', [], php: '8.4');

    expect(json_decode($runs[0]['manifest'], true)['config'])->toBe(['platform' => ['php' => '8.3.0']]);
});

test('packages the site requires itself are only updated when the named ones can\'t be resolved without them', function () {
    $runs = new ArrayObject;
    Process::fake(function (PendingProcess $process) use ($runs) {
        $runs[] = $process->command;
        if (in_array('--with-dependencies', $process->command, true)) {
            return Process::result(errorOutput: 'drupal/core-recommended is locked and an update was not requested.', exitCode: 2);
        }
        file_put_contents($process->path.'/composer.lock', '{"content-hash": "new"}');

        return Process::result();
    });

    expect(app(ComposerLocks::class)->refresh('{"require": {}}', '{}', ['drupal/core']))->toContain('new')
        ->and($runs)->toHaveCount(2)
        ->and($runs[1])->toContain('--with-all-dependencies', '--minimal-changes');
});

test('the packages whose locked version changed are listed', function () {
    $old = json_encode(['packages' => [['name' => 'drupal/core', 'version' => '11.4.14'], ['name' => 'psr/log', 'version' => '3.0.2'], ['name' => 'old/lib', 'version' => '1.0.0']], 'packages-dev' => [['name' => 'phpstan/phpstan', 'version' => '2.1.0']]]);
    $new = json_encode(['packages' => [['name' => 'drupal/core', 'version' => '11.4.15'], ['name' => 'psr/log', 'version' => '3.0.2'], ['name' => 'new/lib', 'version' => '2.0.0']], 'packages-dev' => [['name' => 'phpstan/phpstan', 'version' => '2.1.0']]]);

    expect(app(ComposerLocks::class)->changes($old, $new))->toBe([
        'drupal/core' => ['from' => '11.4.14', 'to' => '11.4.15'],
        'new/lib' => ['from' => null, 'to' => '2.0.0'],
        'old/lib' => ['from' => '1.0.0', 'to' => null],
    ]);
});

/** A root composer.json with no registries, so the real Composer can resolve it without a network. */
function pathManifest(array $require, array $repositories): string
{
    return json_encode(['name' => 'acme/site', 'require' => $require, 'repositories' => [...$repositories, ['packagist.org' => false]]]);
}

test('packages kept in the repository are locked by Composer from their composer.json alone', function () {
    $module = '{"name": "acme/shop_core", "type": "drupal-custom-module", "require": {"acme/shop_api": "*"}}';
    $files = [
        'web/modules/custom/shop_core/composer.json' => $module,
        'web/modules/custom/shop_core/shop_core.module' => '<?php',
        'packages/api/composer.json' => '{"name": "acme/shop_api", "version": "1.2.0"}',
    ];
    $manifest = pathManifest(['acme/shop_core' => '@dev'], [['type' => 'path', 'url' => 'web/modules/custom/shop_core'], ['type' => 'path', 'url' => 'packages/*', 'options' => ['symlink' => false]]]);

    $lock = json_decode(app(ComposerLocks::class)->refresh($manifest, '{"packages": [], "packages-dev": []}', ['acme/shop_core'], 'composer.json', mergeSource($files)), true);

    $packages = collect($lock['packages'])->keyBy('name');
    expect($packages->keys()->all())->toEqualCanonicalizing(['acme/shop_api', 'acme/shop_core'])
        ->and($packages['acme/shop_core']['version'])->toBe('dev-main')
        ->and($packages['acme/shop_core']['dist'])->toBe(['type' => 'path', 'url' => 'web/modules/custom/shop_core', 'reference' => sha1($module.serialize(['relative' => true]))])
        ->and($packages['acme/shop_api']['version'])->toBe('1.2.0')
        ->and($packages['acme/shop_api']['dist']['url'])->toBe('packages/api')
        ->and($lock['content-hash'])->toBe(Locker::getContentHash($manifest));
});

test('a package in the repository keeps its locked version, and its new requirements reach the lock', function (array $update) {
    $repositories = [['type' => 'path', 'url' => './modules/*']];
    $manifest = pathManifest(['acme/shop_core' => '@dev'], $repositories);
    $files = ['modules/core/composer.json' => '{"name": "acme/shop_core"}', 'modules/api/composer.json' => '{"name": "acme/shop_api", "version": "1.2.0"}'];
    $lock = str_replace('"dev-main"', '"dev-develop"', app(ComposerLocks::class)->refresh($manifest, '{"packages": [], "packages-dev": []}', ['acme/shop_core'], 'composer.json', mergeSource($files)));
    expect($lock)->toContain('dev-develop')->not->toContain('acme/shop_api');

    $files['modules/core/composer.json'] = '{"name": "acme/shop_core", "require": {"acme/shop_api": "^1.0"}}';
    $new = json_decode(app(ComposerLocks::class)->refresh($manifest, $lock, $update, 'composer.json', mergeSource($files)), true);

    expect(collect($new['packages'])->pluck('version', 'name')->all())->toEqual(['acme/shop_core' => 'dev-develop', 'acme/shop_api' => '1.2.0']);
})->with(['the new requirement named' => [['acme/shop_api']], 'nothing named' => [[]]]);

test('a composer.json in a subfolder can name packages elsewhere in the repository', function () {
    $files = ['packages/api/composer.json' => '{"name": "acme/shop_api", "version": "1.2.0"}'];

    $lock = json_decode(app(ComposerLocks::class)->refresh(pathManifest(['acme/shop_api' => '^1.0'], [['type' => 'path', 'url' => '../packages/*']]), '{"packages": [], "packages-dev": []}', ['acme/shop_api'], 'docroot/composer.json', mergeSource($files)), true);

    expect($lock['packages'][0]['dist']['url'])->toBe('../packages/api');
});

test('an included file\'s path repository is relative to that file, as in the merge plugin', function () {
    $runs = fakeComposer();

    app(ComposerLocks::class)->refresh('{"extra": {"merge-plugin": {"include": ["modules/*/composer.json"]}}}', '{}', [], 'composer.json', mergeSource([
        'modules/shop/composer.json' => '{"repositories": [{"type": "path", "url": "lib"}]}',
        'modules/shop/lib/composer.json' => '{"name": "acme/lib"}',
    ]));

    expect(json_decode($runs[0]['manifest'], true)['repositories'][0]['url'])->toBe('modules/shop/lib');
});

test('an included file can name packages beside its own folder', function () {
    $root = '{"require": {"acme/tiles": "^1.0"}, "repositories": [{"packagist.org": false}], "extra": {"merge-plugin": {"include": ["modules/shop/composer.json"]}}}';

    $lock = json_decode(app(ComposerLocks::class)->refresh($root, '{"packages": [], "packages-dev": []}', ['acme/tiles'], 'composer.json', mergeSource([
        'modules/shop/composer.json' => '{"repositories": [{"type": "path", "url": "../../packages/*"}]}',
        'packages/tiles/composer.json' => '{"name": "acme/tiles", "version": "1.4.0"}',
    ])), true);

    expect($lock['packages'][0]['version'])->toBe('1.4.0');
});

test('path sources Composer would read outside the repository are refused before it runs', function (string $url) {
    $runs = fakeComposer();

    expect(fn () => app(ComposerLocks::class)->refresh(json_encode(['repositories' => [['type' => 'path', 'url' => $url]]]), '{}', [], 'composer.json', mergeSource([])))
        ->toThrow(ComposerLockFailed::class, 'a person needs to run composer update');
    expect($runs)->toHaveCount(0);
})->with(['/etc', '../other-site', 'web/../../other', '~/secrets', '$HOME/secrets', '%HOME%/secrets', '{web,/etc}', 'web\\modules', 'file:///etc', '.', 'web/.git/x']);

test('a package folder that is empty or has broken JSON gives a clear reason', function () {
    $refresh = fn (array $files) => app(ComposerLocks::class)->refresh(pathManifest(['acme/shop_core' => '@dev'], [['type' => 'path', 'url' => 'modules/core']]), '{"packages": [], "packages-dev": []}', ['acme/shop_core'], 'composer.json', mergeSource($files));

    expect(fn () => $refresh([]))->toThrow(ComposerLockFailed::class, 'acme/shop_core');
    expect(fn () => $refresh(['modules/core/composer.json' => '{']))->toThrow(ComposerLockFailed::class, 'isn\'t valid JSON');
});

test('a changed composer.json belongs to the root lock only when a path source names it', function () {
    $root = pathManifest([], [['type' => 'path', 'url' => 'web/modules/custom/*']]);

    expect(ComposerLocks::isPathPackage($root, 'web/modules/custom/shop/composer.json'))->toBeTrue()
        ->and(ComposerLocks::isPathPackage($root, 'web/modules/custom/shop/sub/composer.json'))->toBeFalse()
        ->and(ComposerLocks::isPathPackage($root, 'web/themes/custom/shop/composer.json'))->toBeFalse()
        ->and(ComposerLocks::isPathPackage(null, 'web/modules/custom/shop/composer.json'))->toBeFalse();
});
