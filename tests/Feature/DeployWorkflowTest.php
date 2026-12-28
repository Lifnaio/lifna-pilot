<?php

use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

function deployWorkflow(): string
{
    return file_get_contents(base_path('.github/workflows/deploy.yml'));
}

test('only a published release or a hand-started run deploys', function () {
    $triggers = Str::betweenFirst(deployWorkflow(), "\non:\n", "\n\n");

    expect($triggers)->toBe("  release:\n    types: [published]\n  workflow_dispatch:");
});

test('the deploy waits for the release checks and the production environment', function () {
    $deploy = Str::after(deployWorkflow(), "\n  deploy:\n");

    expect($deploy)->toContain("    needs: check\n")
        ->toContain("    environment:\n      name: production\n");
});

test('only the deploy job reads the deploy hook', function () {
    $everywhere = collect(glob(base_path('.github/workflows/*')))->map(fn (string $path) => file_get_contents($path))->implode("\n");

    expect(substr_count($everywhere, 'secrets.LARAVEL_CLOUD_DEPLOY_HOOK'))->toBe(1)
        ->and(Str::after(deployWorkflow(), "\n  deploy:\n"))->toContain('secrets.LARAVEL_CLOUD_DEPLOY_HOOK');
});

/** Runs a named step's script the way GitHub does, and returns its exit code. */
function runDeployStep(string $name, array $env): int
{
    $step = Str::before(Str::after(deployWorkflow(), "- name: {$name}\n"), "\n      - ");

    return Process::env($env)->run(['bash', '-e', '-c', Str::after($step, "run: |\n")])->exitCode();
}

test('only the release manager can start a deploy', function (string $actors, int $exitCode) {
    expect(runDeployStep('Only the release manager deploys', ['ACTORS' => $actors]))->toBe($exitCode);
})->with([
    'the release manager' => ['c-archer c-archer', 0],
    'someone else' => ['mallory mallory', 1],
    'someone else re-running their run' => ['c-archer mallory', 1],
]);

test('only version tags can be deployed', function (string $ref, int $exitCode) {
    expect(runDeployStep('Only version tags are deployed', ['REF' => $ref]))->toBe($exitCode);
})->with([
    ['refs/tags/v1.2.3', 0],
    ['refs/heads/main', 1],
    ['refs/heads/v1.2.3', 1],
    ['refs/tags/v1.2', 1],
    ['refs/tags/v1.2.3-beta', 1],
]);
