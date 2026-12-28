<?php

namespace App\Services\Testing;

/** The kinds of automated test Pilot knows about, and honestly how far each one works in this version. */
final class Suites
{
    /** 'connected' reads real results today. 'ci' runs in the repository's own CI and Pilot reads its check. 'planned' doesn't exist yet. */
    public const SUPPORT = ['connected' => ['Connected', 'success'], 'ci' => ['Through CI', 'neutral'], 'planned' => ['Planned', 'pending']];

    public const TRIGGERS = ['pull_request' => 'On pull requests', 'push' => 'On every push', 'nightly' => 'Every night', 'manual' => 'Only when someone runs it'];

    /** @return array<string, array{label: string, what: string, support: string, how: string}> */
    public static function all(): array
    {
        return [
            'checks' => ['label' => 'CI checks', 'what' => 'Every check GitHub Actions or GitLab CI reports on a pull request.', 'support' => 'connected', 'how' => 'Pilot reads each check\'s result and never runs it.'],
            'pest' => ['label' => 'Pest', 'what' => 'PHP feature and unit tests.', 'support' => 'ci', 'how' => 'Runs in the repository\'s own CI. Pilot reads the check.'],
            'phpunit' => ['label' => 'PHPUnit', 'what' => 'PHP unit, kernel and functional tests, including Drupal\'s.', 'support' => 'ci', 'how' => 'Runs in the repository\'s own CI. Pilot reads the check.'],
            'javascript' => ['label' => 'JavaScript', 'what' => 'Vitest, Jest or Node\'s own test runner.', 'support' => 'ci', 'how' => 'Runs in the repository\'s own CI. Pilot reads the check.'],
            'phpstan' => ['label' => 'PHPStan', 'what' => 'Finds type errors without running the code.', 'support' => 'ci', 'how' => 'Runs in the repository\'s own CI. Pilot reads the check.'],
            'api' => ['label' => 'API and integration', 'what' => 'Requests to the application\'s own endpoints.', 'support' => 'ci', 'how' => 'Runs in the repository\'s own CI. Pilot reads the check.'],
            'playwright' => ['label' => 'Browser journeys', 'what' => 'What a person does on the site, in a real browser.', 'support' => 'planned', 'how' => 'Will run in an isolated worker or your CI, never in the Pilot web application.'],
            'accessibility' => ['label' => 'Accessibility', 'what' => 'Problems a tool can detect on each page of a journey.', 'support' => 'planned', 'how' => 'Will run with the browser journeys.'],
            'visual' => ['label' => 'Visual comparison', 'what' => 'Each page against its approved picture.', 'support' => 'planned', 'how' => 'Will run with the browser journeys. A person accepts every new picture.'],
        ];
    }

    public static function label(string $key): string
    {
        return self::all()[$key]['label'] ?? $key;
    }
}
