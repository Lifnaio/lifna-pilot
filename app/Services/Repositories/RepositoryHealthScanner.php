<?php

namespace App\Services\Repositories;

use App\Models\ProjectRepository;

/**
 * Checks a repository's file list against common good practice. It reads no file contents
 * and calls no AI model, so a scan is free and fast; it only runs when a repository is
 * added or someone asks for a rescan.
 */
class RepositoryHealthScanner
{
    public const STATUS_PASS = 'pass';

    public const STATUS_MISSING = 'missing';

    public const STATUS_RISK = 'risk';

    public function __construct(private readonly GitProviders $providers) {}

    public function scan(ProjectRepository $repository): ProjectRepository
    {
        $tree = $this->providers->for($repository)->tree($repository, $repository->default_branch);

        $repository->update([
            'health_report' => ['checks' => $this->evaluate($tree['paths']), 'file_count' => count($tree['paths'])],
            'scanned_at' => now(),
        ]);

        return $repository;
    }

    /**
     * @param  list<string>  $paths
     * @return list<array{key: string, status: string, label: string}>
     */
    public function evaluate(array $paths): array
    {
        $lower = array_map('strtolower', $paths);
        $has = fn (string $pattern) => (bool) preg_grep($pattern, $lower);
        $isApp = $has('#^(composer\.json|package\.json|pyproject\.toml|requirements\.txt|gemfile|go\.mod)$#');

        $checks = [
            'readme' => $has('#^readme(\.[a-z]+)?$#'),
            'agent_instructions' => $has('#^(claude\.md|agents\.md|\.claude/claude\.md|\.github/copilot-instructions\.md)$#'),
            'tests' => $has('#(^|/)(tests?|__tests__|spec)/#') || $has('#(test\.php|\.test\.[jt]sx?|\.spec\.[jt]sx?|_test\.go|_test\.py|^test_.*\.py)$#'),
            'ci' => $has('#^\.github/workflows/[^/]+\.ya?ml$#') || $has('#^(\.gitlab-ci\.yml|bitbucket-pipelines\.yml|\.circleci/config\.yml)$#'),
            'lint' => $has('#^(\.editorconfig|pint\.json|\.php-cs-fixer(\.dist)?\.php|phpcs\.xml(\.dist)?|phpstan\.neon(\.dist)?|\.eslintrc(\.[a-z]+)?|eslint\.config\.[cm]?[jt]s|\.prettierrc(\.[a-z]+)?|biome\.json|ruff\.toml|\.rubocop\.yml|\.golangci\.ya?ml)$#'),
            'contributing' => $has('#^(\.github/)?contributing(\.[a-z]+)?$#'),
            'licence' => $has('#^(licen[cs]e|copying)(\.[a-z]+)?$#'),
            'security_policy' => $has('#^(\.github/|docs/)?security(\.[a-z]+)?$#'),
            'dependency_updates' => $has('#^(\.github/dependabot\.ya?ml|renovate\.json5?|\.github/renovate\.json5?)$#'),
            'docs' => $has('#^docs?/#'),
        ];

        if ($isApp) {
            $checks['env_example'] = $has('#(^|/)\.env\.(example|dist|sample)$#');
        }

        $results = [];
        foreach ($checks as $key => $passed) {
            $results[] = ['key' => $key, 'status' => $passed ? self::STATUS_PASS : self::STATUS_MISSING, 'label' => self::SUGGESTIONS[$key]['label']];
        }

        // A committed .env usually means a leaked secret, so it leads the list.
        if ($has('#(^|/)\.env(\.(local|production|prod))?$#')) {
            array_unshift($results, ['key' => 'committed_env', 'status' => self::STATUS_RISK, 'label' => self::SUGGESTIONS['committed_env']['label']]);
        }

        return $results;
    }

    /** @return array{label: string, why: string, task_title: string, task_description: string}|null */
    public static function suggestion(string $key): ?array
    {
        return self::SUGGESTIONS[$key] ?? null;
    }

    private const SUGGESTIONS = [
        'committed_env' => [
            'label' => 'No .env file committed',
            'why' => 'A .env file is in the repository. It often holds passwords and API keys, which anyone with access can read.',
            'task_title' => 'Remove the committed .env file',
            'task_description' => 'A .env file is committed to this repository. Remove it from version control, add it to .gitignore, and add a .env.example with placeholder values instead. List any secrets that were in it so they can be rotated, because they stay in the git history.',
        ],
        'readme' => [
            'label' => 'README',
            'why' => 'Without a README, people and the agent have to guess what the project is and how to run it.',
            'task_title' => 'Add a README',
            'task_description' => 'Add a README.md that explains what this project does, how to install and run it locally, how to run the tests, and how it is deployed. Base it on what the code shows.',
        ],
        'agent_instructions' => [
            'label' => 'Agent instructions (CLAUDE.md or AGENTS.md)',
            'why' => 'Agent instructions tell Pilot and other coding agents how this repo is built, tested and reviewed, which gives better plans and fewer wasted tokens.',
            'task_title' => 'Add a CLAUDE.md so the agent understands this repo',
            'task_description' => 'Add a CLAUDE.md (and an AGENTS.md that points to it) covering: the stack, how to install and run the project, how to run tests and linters, the code layout, coding conventions, and anything an agent must not do. Keep it short and specific to this repo.',
        ],
        'tests' => [
            'label' => 'Automated tests',
            'why' => 'Tests let Pilot prove a change works before anyone reviews it.',
            'task_title' => 'Set up automated tests',
            'task_description' => 'There are no automated tests in this repository. Propose a test setup that fits the stack, and add a first set of tests for the most important behaviour.',
        ],
        'ci' => [
            'label' => 'CI workflow',
            'why' => 'CI runs the tests on every pull request, so problems are caught before merge.',
            'task_title' => 'Add a CI workflow',
            'task_description' => 'Add a CI workflow that installs dependencies and runs the linters and tests on every pull request (or merge request) and push to the default branch: GitHub Actions on GitHub, a .gitlab-ci.yml on GitLab (Drupal.org projects can include the Drupal Association\'s GitLab CI templates). Pin versions.',
        ],
        'lint' => [
            'label' => 'Lint and format config',
            'why' => 'A shared formatter and linter keeps changes small and reviews focused on behaviour.',
            'task_title' => 'Add lint and format config',
            'task_description' => 'Add a formatter and linter configuration that fits this stack (for example Pint for PHP, ESLint and Prettier for JavaScript), plus an .editorconfig, and document how to run them.',
        ],
        'contributing' => [
            'label' => 'Contributing guide',
            'why' => 'A contributing guide sets out branch names, commit style and review rules for people and agents.',
            'task_title' => 'Add a contributing guide',
            'task_description' => 'Add a CONTRIBUTING.md describing how to set up the project, branch and commit conventions, how to run checks before opening a pull request, and how reviews work.',
        ],
        'licence' => [
            'label' => 'Licence',
            'why' => 'Without a licence, others have no clear right to use the code. A private repo may not need one.',
            'task_title' => 'Add a licence file',
            'task_description' => 'This repository has no licence file. List suitable licence options with their trade-offs so the owner can choose. Do not pick one without their approval.',
        ],
        'security_policy' => [
            'label' => 'Security policy',
            'why' => 'A SECURITY.md tells people how to report a vulnerability privately.',
            'task_title' => 'Add a security policy',
            'task_description' => 'Add a SECURITY.md explaining how to report a vulnerability privately, which versions get fixes, and what reporters can expect.',
        ],
        'dependency_updates' => [
            'label' => 'Dependency updates',
            'why' => 'Dependabot or Renovate opens pull requests for outdated or vulnerable packages.',
            'task_title' => 'Turn on automated dependency updates',
            'task_description' => 'Add a Dependabot configuration for each package ecosystem in this repository, grouped weekly. Updates must open pull requests for review and never merge automatically.',
        ],
        'docs' => [
            'label' => 'Docs folder',
            'why' => 'A docs folder gives architecture notes and decisions a home outside the README.',
            'task_title' => 'Start a docs folder',
            'task_description' => 'Create a docs/ folder with a short architecture overview of this repository, based on the code, and a decisions log for recording important choices.',
        ],
        'env_example' => [
            'label' => '.env.example',
            'why' => 'An example environment file shows which settings the app needs without sharing secrets.',
            'task_title' => 'Add a .env.example',
            'task_description' => 'Find every environment variable the application reads and add a .env.example listing them with safe placeholder values and a short comment each.',
        ],
    ];
}
