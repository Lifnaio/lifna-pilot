<?php

namespace App\Services\Demo;

use App\Models\User;
use Illuminate\Support\Str;

/**
 * The made-up world behind a demonstration environment: the people, the repositories on the
 * simulated GitHub and GitLab, the simulated Jira site and its tickets, and the security alerts.
 * Names follow the approved mockups; customer projects are fictional.
 *
 * Everything here is data only. The seeder turns it into Pilot records, and the simulated
 * integrations answer from it, so the two always agree.
 */
final class DemoWorld
{
    /** The frames PIL-431 links to. Any other link in a demonstration opens the desktop one. */
    public const FIGMA_DESKTOP = '1:2';

    public const FIGMA_PHONE = '1:3';

    public const TEAM = 'Lifna';

    public const OTHER_TEAM = 'Westbrook Studio';

    public const GITHUB_INSTALLATION = 91_000_001;

    public const CLIENT_INSTALLATION = 91_000_002;

    /** Where someone with a new team or their own sign-up connects GitHub, so the whole first run can be done. */
    public const NEWCOMER_INSTALLATION = 91_000_003;

    public const GITLAB_HOST = 'gitlab.com';

    public const JIRA_CLOUD_ID = 'demo-cloud-0000-0000-0000-000000000001';

    public const JIRA_SITE_NAME = 'Lifna (simulated Jira)';

    /**
     * Test accounts. Role is the role in the main team; access lists the repositories each one can
     * read on the simulated Git hosts, which is what decides what they see (decision A49).
     *
     * @return array<string, array{name: string, role: ?string, github: ?string, github_id: ?int, about: string, access: array<string, string>, approves?: bool, super_admin?: bool, other_team?: string}>
     */
    public static function people(): array
    {
        $all = ['Lifnaio/lifna-pilot' => 'admin', 'Lifnaio/lifna-ui' => 'admin', 'Lifnaio/lifna-core' => 'admin', 'Lifnaio/lifna-energy' => 'admin', 'fernhill/fernhill-drupal' => 'admin', 'fernhill/saltmarsh-auctions' => 'admin', 'fernhill/harbour-lane-site' => 'admin', 'Lifnaio/billing-ledger' => 'admin', 'westbrook/brochure-site' => 'admin'];

        return [
            'chris' => ['name' => 'Chris Archer', 'role' => 'owner', 'github' => 'chris-archer', 'github_id' => 70_000_001, 'approves' => true, 'access' => $all, 'other_team' => 'developer',
                'about' => 'Owner. The main persona in the approved mockups: plans, approvals, CI fixes, testing handover and merging.'],
            'morgan' => ['name' => 'Morgan Ellis', 'role' => 'admin', 'github' => 'morgan-ellis', 'github_id' => 70_000_002, 'approves' => true, 'access' => $all,
                'about' => 'Admin. Members, integrations, workflows and repository settings.'],
            'sam' => ['name' => 'Sam Okafor', 'role' => 'developer', 'github' => 'sam-okafor', 'github_id' => 70_000_003, 'approves' => true,
                'access' => ['Lifnaio/lifna-pilot' => 'write', 'Lifnaio/lifna-ui' => 'write', 'Lifnaio/lifna-core' => 'write', 'Lifnaio/lifna-energy' => 'write', 'Lifnaio/billing-ledger' => 'write'],
                'about' => 'Developer and plan approver. Asks others to review plans.'],
            'priya' => ['name' => 'Priya Shah', 'role' => 'reviewer', 'github' => 'priya-shah', 'github_id' => 70_000_004, 'approves' => true,
                'access' => ['Lifnaio/lifna-pilot' => 'read', 'Lifnaio/lifna-ui' => 'read', 'fernhill/fernhill-drupal' => 'read', 'fernhill/saltmarsh-auctions' => 'read'],
                'about' => 'Reviewer and tester. Records UAT results and reviews plans she is asked to.'],
            'taylor' => ['name' => 'Taylor Brooks', 'role' => 'developer', 'github' => 'taylor-brooks', 'github_id' => 70_000_005,
                'access' => ['Lifnaio/lifna-pilot' => 'write', 'Lifnaio/lifna-ui' => 'write'],
                'about' => 'Developer without access to lifna-core or billing-ledger: sees the restricted-access screen for a review request.'],
            'jordan' => ['name' => 'Jordan Reyes', 'role' => 'viewer', 'github' => 'jordan-reyes', 'github_id' => 70_000_006,
                'access' => ['Lifnaio/lifna-pilot' => 'read', 'Lifnaio/lifna-ui' => 'read', 'Lifnaio/lifna-core' => 'read', 'Lifnaio/lifna-energy' => 'read', 'fernhill/fernhill-drupal' => 'read'],
                'about' => 'Viewer. Read only.'],
            'alex' => ['name' => 'Alex Kim', 'role' => null, 'github' => null, 'github_id' => null, 'access' => [],
                'about' => 'A brand-new account with only a personal team: the first-run experience.'],
            'riley' => ['name' => 'Riley Chen', 'role' => null, 'github' => 'riley-chen', 'github_id' => 70_000_008, 'access' => ['westbrook/brochure-site' => 'admin'],
                'about' => 'Owner of a second team, Westbrook Studio, which Chris also belongs to. Shows team switching and that teams never see each other\'s work.'],
            'blake' => ['name' => 'Blake Morgan', 'role' => null, 'github' => null, 'github_id' => null, 'access' => [],
                'about' => 'Owner of a brand-new team, Northfield Agency, with nothing connected yet: the first run for a team owner.'],
            'jamie' => ['name' => 'Jamie Lowe', 'role' => null, 'github' => 'jamie-lowe', 'github_id' => 70_000_009, 'access' => ['fernhill/fernhill-drupal' => 'admin'],
                'about' => 'Owner of Fernhill Digital, part way through setting up: GitHub is connected, but no repository, AI key or workflow yet. The first run resumes at "Add a repository".'],
            'avery' => ['name' => 'Avery Quinn', 'role' => null, 'github' => null, 'github_id' => null, 'access' => [], 'super_admin' => true,
                'about' => 'Platform super admin: the Super admin area across every team. Asks for the password again before it opens.'],
        ];
    }

    public static function email(string $person): string
    {
        return $person.'@'.DemoMode::EMAIL_DOMAIN;
    }

    /**
     * A link to one of the simulated services. Pilot only accepts https links to issues, tickets and
     * pull requests, so they are https even when a local copy runs on plain http (decision A56).
     */
    public static function link(string $route, array $parameters = []): string
    {
        return preg_replace('#^http://#', 'https://', route($route, $parameters));
    }

    /** Which test account a user is, by the local part of their demonstration email address. */
    public static function personOf(?User $user): ?string
    {
        if (! $user || ! DemoMode::isDemoEmail($user->email)) {
            return null;
        }

        $person = strtolower(strstr($user->email, '@', true));

        return array_key_exists($person, self::people()) ? $person : null;
    }

    /** The access a test account has to a repository on the simulated hosts: admin, write, read or null. */
    public static function accessOf(?User $user, string $repository): ?string
    {
        if (! $user) {
            return null;
        }

        // The newcomers' repositories belong to whoever connects them; each team still sees only what it added.
        if (self::repositories()[$repository]['newcomers'] ?? false) {
            return 'admin';
        }

        return self::people()[self::personOf($user) ?? '']['access'][$repository] ?? null;
    }

    /**
     * The installations of the simulated GitHub App someone administers, which is what they can connect.
     *
     * @return array<int, array{login: string, type: string}>
     */
    public static function installationsOf(User $user): array
    {
        $own = array_filter(self::installations(), fn (int $id) => $id !== self::NEWCOMER_INSTALLATION
            && collect(self::repositories())->contains(fn (array $repo, string $name) => ($repo['installation'] ?? null) === $id && self::accessOf($user, $name) === 'admin'), ARRAY_FILTER_USE_KEY);

        return $own !== [] ? $own : [self::NEWCOMER_INSTALLATION => self::installations()[self::NEWCOMER_INSTALLATION]];
    }

    /** @return array{id: int, login: string} the account on the simulated GitHub and GitLab someone proves is theirs */
    public static function identityOf(User $user): array
    {
        $person = self::people()[self::personOf($user) ?? ''] ?? null;

        return ($person['github_id'] ?? null) !== null
            ? ['id' => $person['github_id'], 'login' => $person['github']]
            : ['id' => 70_100_000 + $user->id, 'login' => (Str::slug($user->name) ?: 'person').'-'.$user->id];
    }

    /** Someone invited who hasn't accepted yet, so the members page shows a pending invitation. */
    public const INVITED = ['email' => 'casey', 'role' => 'reviewer'];

    /**
     * Repositories on the simulated hosts. The id is the host's own repository id.
     * Projects are no longer part of the product, so the seeder keeps one internal project per Git organisation, the way repositories are grouped on screen.
     *
     * @return array<string, array{id: int, provider: string, installation?: int, default_branch: string, private: bool, description: string, stack: string, hosting?: array{site: string, name: string}, workflow?: string, newcomers?: bool}>
     */
    public static function repositories(): array
    {
        return [
            'Lifnaio/lifna-pilot' => ['id' => 81_000_001, 'provider' => 'github', 'installation' => self::GITHUB_INSTALLATION, 'default_branch' => 'main', 'private' => false, 'stack' => 'laravel',
                'description' => 'Lifna Pilot: AI-assisted development with human oversight.', 'hosting' => ['site' => 'site-pilot', 'name' => 'lifna-pilot']],
            'Lifnaio/lifna-ui' => ['id' => 81_000_002, 'provider' => 'github', 'installation' => self::GITHUB_INSTALLATION, 'default_branch' => 'main', 'private' => false, 'stack' => 'blade',
                'description' => 'Ink and Signal: Lifna\'s shared Blade components and Tailwind preset.'],
            'Lifnaio/lifna-core' => ['id' => 81_000_003, 'provider' => 'github', 'installation' => self::GITHUB_INSTALLATION, 'default_branch' => 'main', 'private' => true, 'stack' => 'laravel',
                'description' => 'Lifna Cloud: hosting for Drupal and Laravel sites.', 'hosting' => ['site' => 'site-cloud', 'name' => 'lifna-cloud']],
            'Lifnaio/lifna-energy' => ['id' => 81_000_004, 'provider' => 'github', 'installation' => self::GITHUB_INSTALLATION, 'default_branch' => 'main', 'private' => true, 'stack' => 'laravel',
                'description' => 'Energy tariff comparison tools.'],
            'Lifnaio/billing-ledger' => ['id' => 81_000_005, 'provider' => 'github', 'installation' => self::GITHUB_INSTALLATION, 'default_branch' => 'main', 'private' => true, 'stack' => 'laravel',
                'description' => 'Internal billing ledger. Only a few people can read it.'],
            'fernhill/fernhill-drupal' => ['id' => 82_000_001, 'provider' => 'github', 'installation' => self::CLIENT_INSTALLATION, 'default_branch' => 'main', 'private' => true, 'stack' => 'drupal',
                'description' => 'Fernhill Pottery\'s Drupal Commerce shop (a fictional client).', 'hosting' => ['site' => 'site-fernhill', 'name' => 'fernhill-pottery'], 'workflow' => 'security'],
            'fernhill/saltmarsh-auctions' => ['id' => 82_000_002, 'provider' => 'github', 'installation' => self::CLIENT_INSTALLATION, 'default_branch' => 'main', 'private' => true, 'stack' => 'drupal',
                'description' => 'Saltmarsh Auctions\' Drupal Commerce auction site (a fictional client).'],
            'fernhill/harbour-lane-site' => ['id' => 82_000_003, 'provider' => 'github', 'installation' => self::CLIENT_INSTALLATION, 'default_branch' => 'main', 'private' => true, 'stack' => 'drupal',
                'description' => 'Harbour Lane Dental\'s brochure site (a fictional client).'],
            'westbrook/brochure-site' => ['id' => 77_000_001, 'provider' => 'gitlab', 'default_branch' => 'main', 'private' => true, 'stack' => 'drupal',
                'description' => 'Westbrook Studio\'s brochure site on GitLab (a fictional client).'],
            // Nobody's until a new team connects them, for the first run of a new account.
            'northfield/storefront' => ['id' => 83_000_001, 'provider' => 'github', 'installation' => self::NEWCOMER_INSTALLATION, 'default_branch' => 'main', 'private' => true, 'stack' => 'laravel', 'newcomers' => true,
                'description' => 'A fictional online shop, for trying Pilot with a new team.'],
            'northfield/design-kit' => ['id' => 83_000_002, 'provider' => 'github', 'installation' => self::NEWCOMER_INSTALLATION, 'default_branch' => 'main', 'private' => false, 'stack' => 'blade', 'newcomers' => true,
                'description' => 'A fictional component library, for trying Pilot with a new team.'],
            'northfield/handbook' => ['id' => 78_000_001, 'provider' => 'gitlab', 'default_branch' => 'main', 'private' => true, 'stack' => 'laravel', 'newcomers' => true,
                'description' => 'A fictional staff handbook on GitLab, for trying Pilot with a new team.'],
        ];
    }

    /** Installations of the simulated GitHub App. */
    public static function installations(): array
    {
        return [
            self::GITHUB_INSTALLATION => ['login' => 'Lifnaio', 'type' => 'Organization'],
            self::CLIENT_INSTALLATION => ['login' => 'fernhill', 'type' => 'Organization'],
            self::NEWCOMER_INSTALLATION => ['login' => 'northfield', 'type' => 'Organization'],
        ];
    }

    /** Files each simulated repository holds, so lookups and repository scans have something real-looking to read. */
    public static function files(string $repository): array
    {
        $stack = self::repositories()[$repository]['stack'] ?? 'laravel';

        return match ($stack) {
            'drupal' => ['README.md', 'composer.json', 'composer.lock', 'web/index.php', 'web/sites/default/settings.php', 'config/sync/core.extension.yml', 'config/sync/commerce_checkout.commerce_checkout_flow.default.yml',
                'web/modules/custom/fernhill_giftcard/fernhill_giftcard.info.yml', 'web/modules/custom/fernhill_giftcard/src/Form/GiftCardForm.php', 'web/themes/custom/fernhill/fernhill.info.yml', '.github/workflows/ci.yml'],
            'blade' => ['README.md', 'composer.json', 'package.json', 'tailwind-preset.js', 'resources/views/components/card.blade.php', 'resources/views/components/composer.blade.php',
                'resources/views/components/side-panel.blade.php', 'resources/views/components/steps.blade.php', 'resources/css/ink-and-signal.css', 'tests/Feature/ComponentsTest.php', '.github/workflows/ci.yml'],
            default => ['README.md', 'composer.json', 'composer.lock', 'package.json', 'artisan', 'app/Models/Task.php', 'app/Models/TaskTestRun.php', 'app/Services/Tasks/TaskTesting.php',
                'app/Http/Controllers/TaskController.php', 'database/migrations/2026_12_01_000000_create_tasks_table.php', 'resources/views/tasks/show.blade.php', 'routes/web.php',
                'tests/Feature/TaskTestingTest.php', '.github/workflows/ci.yml', 'phpunit.xml'],
        };
    }

    public static function readme(string $repository): string
    {
        $info = self::repositories()[$repository] ?? ['description' => ''];

        return "# {$repository}\n\n{$info['description']}\n\nThis repository lives on a simulated Git host in a Lifna Pilot demonstration environment. Nothing here is real code.\n";
    }

    /** Check runs each repository's CI reports on every commit. */
    public static function checks(string $repository): array
    {
        return match (self::repositories()[$repository]['stack'] ?? 'laravel') {
            'drupal' => ['PHPStan', 'Drupal tests', 'Coding standards'],
            'blade' => ['Pint', 'Pest', 'Build components'],
            default => ['Pint', 'Pest (SQLite)', 'Pest (MySQL 8)', 'Composer audit'],
        };
    }

    /**
     * The simulated Jira site's workflow: statuses with their category, and where each may move.
     *
     * @return array<string, array{name: string, category: string, to: list<string>}>
     */
    public static function jiraStatuses(): array
    {
        return [
            '10000' => ['name' => 'To Do', 'category' => 'new', 'to' => ['10001', '10004']],
            '10001' => ['name' => 'In Progress', 'category' => 'indeterminate', 'to' => ['10000', '10002', '10003', '10004']],
            '10002' => ['name' => 'In Review', 'category' => 'indeterminate', 'to' => ['10001', '10003', '10004']],
            '10003' => ['name' => 'UAT', 'category' => 'indeterminate', 'to' => ['10001', '10005', '10004']],
            '10004' => ['name' => 'Blocked', 'category' => 'indeterminate', 'to' => ['10000', '10001']],
            '10005' => ['name' => 'Ready for release', 'category' => 'indeterminate', 'to' => ['10003', '10006']],
            '10006' => ['name' => 'Done', 'category' => 'done', 'to' => ['10001']],
        ];
    }

    public static function jiraStatusId(string $name): string
    {
        foreach (self::jiraStatuses() as $id => $status) {
            if (strcasecmp($status['name'], $name) === 0) {
                return (string) $id;
            }
        }

        return '10000';
    }

    /** @return array<string, string> */
    public static function jiraProjects(): array
    {
        return ['PIL' => 'Lifna Pilot', 'CORE' => 'Lifna Cloud', 'FERN' => 'Fernhill Pottery'];
    }

    /**
     * Tickets on the simulated Jira site, as they stand when the demo is seeded. Tickets that a
     * seeded task already works on say so in `task`; the rest are free to start a task from.
     *
     * @return array<string, array{summary: string, type: string, status: string, assignee: ?string, reporter: string, priority: string, labels: list<string>, description: string, repositories: list<string>, task?: string}>
     */
    public static function jiraTickets(): array
    {
        return [
            'PIL-431' => ['summary' => 'Let testers record UAT results in Pilot', 'type' => 'Story', 'status' => 'In Progress', 'assignee' => 'chris', 'reporter' => 'sam', 'priority' => 'High', 'labels' => ['lifna-pilot', 'uat'],
                'repositories' => ['Lifnaio/lifna-pilot', 'Lifnaio/lifna-ui'], 'task' => 'uat',
                'description' => "As a tester I want to record a pass or fail against the latest commit, so the team knows whether a change works before it merges.\n\nAcceptance criteria\n1. A tester can pass or fail a task against its latest commit.\n2. A fail returns the task to Implement with the tester's note.\n3. Every result is recorded in the audit log.\n4. The tested commit is shown next to each result.\n\nDesigns\n".self::figmaUrl(self::FIGMA_DESKTOP)."\n".self::figmaUrl(self::FIGMA_PHONE)],
            'PIL-412' => ['summary' => 'Show CI checks for every repository on a task', 'type' => 'Story', 'status' => 'In Review', 'assignee' => 'chris', 'reporter' => 'morgan', 'priority' => 'High', 'labels' => ['lifna-pilot'],
                'repositories' => ['Lifnaio/lifna-pilot', 'Lifnaio/lifna-ui'], 'task' => 'ci',
                'description' => "As a developer I want to see every CI check for each repository on a task in one place.\n\nAcceptance criteria\n1. Task details list each repository's checks.\n2. A failed check shows a short summary and a link to the CI provider.\n3. Fix with Pilot is offered beside a failed check."],
            'PIL-440' => ['summary' => 'Export UAT results as CSV', 'type' => 'Story', 'status' => 'In Progress', 'assignee' => 'chris', 'reporter' => 'priya', 'priority' => 'Medium', 'labels' => ['lifna-pilot', 'uat'],
                'repositories' => ['Lifnaio/lifna-pilot'], 'task' => 'plan_change',
                'description' => "Testers want to download every UAT result for a release as a CSV file for their sign-off records.\n\nAcceptance criteria\n1. Admins can download results for a date range.\n2. The file includes the tested commit and the tester's note."],
            'PIL-398' => ['summary' => 'Fix the overview spend card in dark mode', 'type' => 'Bug', 'status' => 'Done', 'assignee' => 'chris', 'reporter' => 'jordan', 'priority' => 'Low', 'labels' => ['lifna-pilot'],
                'repositories' => ['Lifnaio/lifna-pilot'], 'task' => 'done',
                'description' => 'The spend card on the overview has white text on a white background in dark mode.'],
            'PIL-447' => ['summary' => 'Remember the last task filter for each person', 'type' => 'Story', 'status' => 'To Do', 'assignee' => 'chris', 'reporter' => 'chris', 'priority' => 'Medium', 'labels' => ['lifna-pilot'],
                'repositories' => ['Lifnaio/lifna-pilot'], 'task' => 'questions',
                'description' => "When I come back to Pilot the sidebar should show the filter I used last.\n\nAcceptance criteria\n1. The choice survives signing out.\n2. It is remembered per team."],
            'PIL-452' => ['summary' => 'Show who is testing a task in the sidebar', 'type' => 'Story', 'status' => 'To Do', 'assignee' => null, 'reporter' => 'priya', 'priority' => 'Medium', 'labels' => ['lifna-pilot'],
                'repositories' => ['Lifnaio/lifna-pilot'],
                'description' => "Rows in the sidebar should say who is testing a task while it waits on a tester.\n\nAcceptance criteria\n1. The tester's name appears on the row.\n2. Nothing changes for tasks without a tester."],
            'PIL-455' => ['summary' => 'Keyboard shortcut to open Task details', 'type' => 'Story', 'status' => 'To Do', 'assignee' => 'chris', 'reporter' => 'sam', 'priority' => 'Low', 'labels' => ['lifna-pilot', 'accessibility'],
                'repositories' => ['Lifnaio/lifna-pilot', 'Lifnaio/lifna-ui'],
                'description' => "Pressing the period key should open and close Task details, like the sidebar shortcut.\n\nAcceptance criteria\n1. Works with a screen reader running.\n2. Doesn't fire while typing in the composer."],
            'PIL-458' => ['summary' => 'Dark mode contrast on code blocks in plans', 'type' => 'Bug', 'status' => 'In Progress', 'assignee' => 'sam', 'reporter' => 'jordan', 'priority' => 'Medium', 'labels' => ['lifna-pilot'],
                'repositories' => ['Lifnaio/lifna-ui'],
                'description' => 'Inline code inside plans is below 4.5:1 contrast in dark mode.'],
            'CORE-1290' => ['summary' => 'Expose preview environments in the Cloud API', 'type' => 'Story', 'status' => 'In Progress', 'assignee' => 'chris', 'reporter' => 'morgan', 'priority' => 'High', 'labels' => [],
                'repositories' => ['Lifnaio/lifna-core', 'Lifnaio/lifna-pilot'], 'task' => 'cloud_api',
                'description' => "Pilot needs to list a site's preview environments and their URLs through the versioned Cloud API.\n\nAcceptance criteria\n1. GET /api/v1/sites/{site}/previews lists previews with branch, URL and state.\n2. Tokens without the previews scope are refused."],
            'CORE-1302' => ['summary' => 'Rotate deploy keys from the dashboard', 'type' => 'Story', 'status' => 'To Do', 'assignee' => null, 'reporter' => 'morgan', 'priority' => 'Medium', 'labels' => [],
                'repositories' => ['Lifnaio/lifna-core'],
                'description' => 'Admins want to rotate a site\'s deploy key without contacting support.'],
            'FERN-71' => ['summary' => 'Add gift card checkout', 'type' => 'Story', 'status' => 'UAT', 'assignee' => 'priya', 'reporter' => 'chris', 'priority' => 'High', 'labels' => ['lifna-pilot'],
                'repositories' => ['fernhill/fernhill-drupal'], 'task' => 'testing',
                'description' => "Customers can buy and redeem gift cards at checkout.\n\nAcceptance criteria\n1. A gift card can be bought in £10 steps up to £200.\n2. A code can be redeemed at checkout.\n3. A redeemed code can't be used twice."],
            'FERN-88' => ['summary' => 'Update Drupal core to 11.3.2 (security)', 'type' => 'Bug', 'status' => 'In Review', 'assignee' => 'chris', 'reporter' => 'chris', 'priority' => 'Highest', 'labels' => ['security'],
                'repositories' => ['fernhill/fernhill-drupal'], 'task' => 'security',
                'description' => 'Created by Lifna Pilot from the security scan: drupal/core 11.3.1 is affected by SA-CORE-2026-004. Update to 11.3.2.'],
            'FERN-93' => ['summary' => 'Product images look blurry on retina screens', 'type' => 'Bug', 'status' => 'To Do', 'assignee' => null, 'reporter' => 'priya', 'priority' => 'Medium', 'labels' => [],
                'repositories' => ['fernhill/fernhill-drupal'],
                'description' => 'Product images use the 1x image style even on high-density screens.'],
        ];
    }

    /** @return array<string, list<array{number: int, title: string, body: string, author: string, labels: list<string>, assignees: list<string>, comments: int, task?: string}>> */
    public static function githubIssues(): array
    {
        return [
            'Lifnaio/lifna-ui' => [
                ['number' => 38, 'title' => 'Add a collapsible side panel pattern', 'author' => 'sam-okafor', 'labels' => ['component'], 'assignees' => ['sam-okafor'], 'comments' => 3, 'task' => 'side_panel',
                    'body' => "Pilot and Cloud both need a side panel that collapses to an icon rail. Add it to the shared components.\n\n- Remembers its state per page\n- Keyboard and screen reader accessible\n- Works at 390 px as a drawer"],
                ['number' => 41, 'title' => 'Focus ring is hidden behind sticky footers', 'author' => 'jordan-reyes', 'labels' => ['bug', 'accessibility'], 'assignees' => [], 'comments' => 1,
                    'body' => 'Tabbing to the last button in a card with a sticky footer hides the focus ring under the footer.'],
            ],
            'Lifnaio/lifna-energy' => [
                ['number' => 12, 'title' => 'Tariff import fails when the clocks change', 'author' => 'sam-okafor', 'labels' => ['bug'], 'assignees' => ['sam-okafor'], 'comments' => 2, 'task' => 'review_request',
                    'body' => "The nightly tariff import skips an hour on the last Sunday of October, so one half-hourly rate is missing.\n\nSeen in the logs on 26 October."],
                ['number' => 15, 'title' => 'Show the cheapest tariff first', 'author' => 'chris-archer', 'labels' => ['enhancement'], 'assignees' => [], 'comments' => 0,
                    'body' => 'Sort the comparison table by annual cost, cheapest first.'],
            ],
            'Lifnaio/lifna-pilot' => [
                ['number' => 171, 'title' => 'Tidy the README install steps', 'author' => 'morgan-ellis', 'labels' => ['docs'], 'assignees' => ['chris-archer'], 'comments' => 0,
                    'body' => 'The install steps mention Projects, which no longer exist. Update them for repositories.'],
                ['number' => 174, 'title' => 'Investigate slow task list on large teams', 'author' => 'sam-okafor', 'labels' => ['performance'], 'assignees' => [], 'comments' => 4, 'task' => 'investigation',
                    'body' => 'The All tasks page takes over two seconds for a team with 3,000 tasks. Find out why before changing anything.'],
            ],
        ];
    }

    /** @return list<array{iid: int, title: string, description: string, author: string, labels: list<string>, assignees: list<string>}> */
    public static function gitlabIssues(): array
    {
        return [
            ['iid' => 7, 'title' => 'Contact form sends to the old inbox', 'author' => 'riley-chen', 'labels' => ['bug'], 'assignees' => [],
                'description' => 'The contact form still sends to hello@ instead of studio@.'],
            ['iid' => 9, 'title' => 'Add a cookie banner that respects Do Not Track', 'author' => 'riley-chen', 'labels' => ['enhancement'], 'assignees' => [],
                'description' => 'Show the cookie banner only when needed and honour the browser setting.'],
        ];
    }

    /**
     * Open Dependabot alerts on the simulated GitHub. The first Fernhill alert already has a task.
     *
     * @return array<string, list<array{number: int, advisory_id: string, cve_id: ?string, package: string, ecosystem: string, manifest_path: string, severity: string, summary: string, patched_version: string, vulnerable_range: string}>>
     */
    public static function alerts(): array
    {
        return [
            'fernhill/fernhill-drupal' => [
                ['number' => 14, 'advisory_id' => 'GHSA-demo-core-0004', 'cve_id' => 'CVE-2026-31404', 'package' => 'drupal/core', 'ecosystem' => 'composer', 'manifest_path' => 'composer.lock', 'severity' => 'critical',
                    'summary' => 'Drupal core: access bypass in the JSON:API module (SA-CORE-2026-004)', 'patched_version' => '11.3.2', 'vulnerable_range' => '>= 11.0.0, < 11.3.2'],
                ['number' => 15, 'advisory_id' => 'GHSA-demo-guzz-0115', 'cve_id' => 'CVE-2026-28811', 'package' => 'guzzlehttp/guzzle', 'ecosystem' => 'composer', 'manifest_path' => 'composer.lock', 'severity' => 'high',
                    'summary' => 'Guzzle: cookie leak to a third-party host on redirect', 'patched_version' => '7.10.1', 'vulnerable_range' => '< 7.10.1'],
                ['number' => 16, 'advisory_id' => 'GHSA-demo-twig-0201', 'cve_id' => null, 'package' => 'twig/twig', 'ecosystem' => 'composer', 'manifest_path' => 'composer.lock', 'severity' => 'medium',
                    'summary' => 'Twig: sandbox bypass through the sort filter', 'patched_version' => '3.21.2', 'vulnerable_range' => '< 3.21.2'],
            ],
            // Several at once, so the Security page has a repository that needs a plan rather than one update.
            'fernhill/saltmarsh-auctions' => [
                ['number' => 2, 'advisory_id' => 'GHSA-demo-core-0004', 'cve_id' => 'CVE-2026-31404', 'package' => 'drupal/core', 'ecosystem' => 'composer', 'manifest_path' => 'composer.lock', 'severity' => 'critical',
                    'summary' => 'Drupal core: access bypass in the JSON:API module (SA-CORE-2026-004)', 'patched_version' => '11.3.2', 'vulnerable_range' => '>= 11.0.0, < 11.3.2'],
                ['number' => 3, 'advisory_id' => 'GHSA-demo-comm-0061', 'cve_id' => 'CVE-2026-29950', 'package' => 'drupal/commerce', 'ecosystem' => 'composer', 'manifest_path' => 'composer.lock', 'severity' => 'critical',
                    'summary' => 'Drupal Commerce: order access bypass (SA-CONTRIB-2026-061)', 'patched_version' => '3.2.1', 'vulnerable_range' => '< 3.2.1'],
                ['number' => 4, 'advisory_id' => 'GHSA-demo-sapi-0044', 'cve_id' => null, 'package' => 'drupal/search_api', 'ecosystem' => 'composer', 'manifest_path' => 'composer.lock', 'severity' => 'high',
                    'summary' => 'Search API: unpublished items can appear in results (SA-CONTRIB-2026-044)', 'patched_version' => '1.39.0', 'vulnerable_range' => '< 1.39.0'],
                ['number' => 5, 'advisory_id' => 'GHSA-demo-imgp-0009', 'cve_id' => 'CVE-2026-27118', 'package' => 'sharp', 'ecosystem' => 'npm', 'manifest_path' => 'package-lock.json', 'severity' => 'medium',
                    'summary' => 'sharp: crash on a malformed image', 'patched_version' => '', 'vulnerable_range' => '< 0.36.0'],
            ],
            'Lifnaio/lifna-pilot' => [
                ['number' => 3, 'advisory_id' => 'GHSA-demo-vite-0033', 'cve_id' => 'CVE-2026-30012', 'package' => 'vite', 'ecosystem' => 'npm', 'manifest_path' => 'package-lock.json', 'severity' => 'low',
                    'summary' => 'Vite: dev server can serve files outside the project root', 'patched_version' => '8.0.9', 'vulnerable_range' => '< 8.0.9'],
            ],
        ];
    }

    public static function figmaUrl(string $node): string
    {
        return 'https://www.figma.com/design/DemoPilotUatResults0001/Pilot-UAT-results?node-id='.str_replace(':', '-', $node);
    }
}
