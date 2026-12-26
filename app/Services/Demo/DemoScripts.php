<?php

namespace App\Services\Demo;

use App\Models\Task;
use App\Models\TaskMessage;
use Illuminate\Support\Str;

/**
 * What the simulated agent says. Tasks from the approved mockups have their own plans; any other
 * task gets a plan written from its title, description and repositories, in the same shape a real
 * plan takes (summary, steps, one section per repository naming files, risks, testing), so the
 * plan card, the material-change rules and the implementer all read it as they would a real one.
 */
final class DemoScripts
{
    /** Said under every simulated reply, so nobody mistakes it for a model's work. */
    public const FOOTNOTE = '_Demo: simulated reply. No AI provider was called._';

    /**
     * Token counts shaped like a real reply's, so usage, spend and budgets have something to show in a
     * demonstration. Derived from the text, so a reseed gives the same numbers. Nothing is charged: the
     * spend page says the figures are simulated.
     *
     * @param  'reply'|'build'|'chat'  $kind
     * @return array{input_tokens: int, output_tokens: int, cache_read_input_tokens: int, cache_creation_input_tokens: int}
     */
    public static function usage(string $text, string $kind = 'reply'): array
    {
        $seed = crc32($kind.$text);
        [$input, $cache, $writes] = match ($kind) {
            'build' => [42_000, 160_000, 6],
            'chat' => [700, 0, 1],
            default => [11_000, 28_000, 1],
        };

        return [
            'input_tokens' => $input + $seed % intdiv($input, 2),
            'output_tokens' => max(150, intdiv(strlen($text), 4)) * $writes + $seed % 400,
            'cache_read_input_tokens' => $cache === 0 ? 0 : $cache + $seed % intdiv($cache, 3),
            'cache_creation_input_tokens' => $cache === 0 ? 0 : 1_500 + $seed % 3_000,
        ];
    }

    /**
     * Plans for the tasks in the approved mockups, by ticket key or issue reference.
     *
     * @return array<string, array{summary: string, steps: list<string>, files: array<string, list<string>>, risks: list<string>, testing: list<string>, test_steps: list<string>, changes?: array<int, string>, material?: string}>
     */
    public static function stories(): array
    {
        return [
            'PIL-431' => [
                'summary' => 'Add a UAT result to tasks. A tester passes or fails against the latest commit, a fail returns the task to Implement, and every result is audited.',
                'steps' => [
                    'Add a `task_test_runs` table: task, tester, tested commits, result, note and when it was recorded.',
                    'Let the task owner hand testing to a tester who can read every repository on the task.',
                    'Show the tester a Pass or Fail card with the testing instructions from the approved plan.',
                    'A fail returns the task to Implement with the tester\'s note as the next message.',
                    'Write an audit event for every result, pass or fail.',
                    'Show the tested commit beside each result in Task details.',
                ],
                'files' => [
                    'Lifnaio/lifna-pilot' => ['database/migrations/2026_12_19_000000_create_task_test_runs_table.php', 'app/Models/TaskTestRun.php', 'app/Services/Tasks/TaskTesting.php', 'app/Http/Controllers/TaskTestRunController.php', 'resources/views/tasks/partials/testing.blade.php', 'routes/web.php', 'tests/Feature/TaskTestingTest.php'],
                    'Lifnaio/lifna-ui' => ['resources/views/components/result-card.blade.php', 'tests/Feature/ComponentsTest.php'],
                ],
                'risks' => ['A new table: the migration only adds, so it is safe to roll back.', 'lifna-ui must be released first, so merge it before lifna-pilot.', 'Testers see testing instructions only, never the code or the conversation.'],
                'testing' => ['Feature tests for pass, fail, the audit event and the permission check.', 'A component test for the result card in light and dark.'],
                'test_steps' => ['Open the task as Priya Shah and record a fail with a note.', 'Check the task is back in Implement with the note in the chat.', 'Record a pass on the next commit and check the audit log has both results.'],
                'changes' => [2 => 'Every result writes an audit event, not only fails.', 3 => 'The tested commit is shown next to each result, as Sam asked.'],
            ],
            'PIL-412' => [
                'summary' => 'Bring every repository\'s CI checks into Task details, with a short summary for each failure and Fix with Pilot beside it.',
                'steps' => ['Read check runs for each repository\'s pull request head.', 'Group checks by repository in the Repositories card.', 'Summarise each failed check in one line with a link to the provider.', 'Offer Fix with Pilot beside a failed check, within the workflow\'s automatic attempt limit.'],
                'files' => [
                    'Lifnaio/lifna-pilot' => ['app/Services/Tasks/PullRequestChecks.php', 'resources/views/tasks/partials/details.blade.php', 'tests/Feature/PullRequestChecksTest.php'],
                    'Lifnaio/lifna-ui' => ['resources/views/components/check-list.blade.php', 'tests/Feature/ComponentsTest.php'],
                ],
                'risks' => ['GitHub rate limits: checks are read when the task is opened, at most every two minutes.', 'Merge lifna-ui first.'],
                'testing' => ['Feature tests with passing, running and failing checks in two repositories.'],
                'test_steps' => ['Open a task whose checks failed and check each repository lists its own checks.', 'Press Fix with Pilot and check a fix plan appears.'],
            ],
            'PIL-440' => [
                'summary' => 'Let admins download UAT results for a date range as a CSV file.',
                'steps' => ['Add an Export results action to the testing settings.', 'Stream the CSV so a large range doesn\'t use much memory.', 'Include task, tester, tested commit, result and note.'],
                'files' => ['Lifnaio/lifna-pilot' => ['app/Http/Controllers/TestResultExportController.php', 'app/Services/Tasks/TestResultExport.php', 'routes/web.php', 'tests/Feature/TestResultExportTest.php']],
                'risks' => ['Notes can hold personal data, so only owners and admins may export.'],
                'testing' => ['Feature tests for the CSV contents and the permission check.'],
                'test_steps' => ['As an admin, export last week\'s results and open the file.'],
                'material' => "This version adds a dependency and changes the database, which the approved plan didn't include:\n\n- New dependency: `league/csv` for streaming large exports.\n- Schema: an index on `task_test_runs.recorded_at` so date ranges stay fast.\n\nBoth go beyond the approved plan, so it needs approving again before I carry on.",
            ],
            'PIL-398' => [
                'summary' => 'Fix the overview spend card\'s text colour in dark mode.',
                'steps' => ['Use the theme\'s foreground token instead of a fixed white.', 'Add a dark-mode snapshot to the overview test.'],
                'files' => ['Lifnaio/lifna-pilot' => ['resources/views/dashboard/partials/spend.blade.php', 'tests/Feature/DashboardTest.php']],
                'risks' => ['None: a colour token only.'],
                'testing' => ['Overview test in light and dark.'],
                'test_steps' => ['Switch to dark mode and check the spend card is readable.'],
            ],
            'CORE-1290' => [
                'summary' => 'Add a previews endpoint to the Cloud API so Pilot can list a site\'s preview environments, and use it in Pilot\'s Lifna hosting provider.',
                'steps' => ['Add GET /api/v1/sites/{site}/previews with branch, URL and state.', 'Require the previews:read token scope.', 'Document it in docs/api/v1.md.', 'Read it from Pilot\'s Lifna provider to find a task\'s preview.'],
                'files' => [
                    'Lifnaio/lifna-core' => ['app/Http/Controllers/Api/V1/PreviewController.php', 'routes/api.php', 'docs/api/v1.md', 'tests/Feature/Api/PreviewTest.php'],
                    'Lifnaio/lifna-pilot' => ['app/Services/Hosting/Lifna/LifnaProvider.php', 'tests/Feature/LifnaPreviewTest.php'],
                ],
                'risks' => ['A new token scope: existing tokens keep working without it but can\'t read previews.', 'Merge lifna-core first, then lifna-pilot.'],
                'testing' => ['API tests for scopes and the response shape; Pilot provider test with a faked API.'],
                'test_steps' => ['Create a token with previews:read and list previews for a site with an open pull request.'],
            ],
            'FERN-71' => [
                'summary' => 'Add gift cards to Fernhill\'s checkout: buy in £10 steps up to £200, redeem a code once.',
                'steps' => ['Add a gift card product type and variation.', 'Add a checkout pane to redeem a code.', 'Mark a code as used when the order completes.', 'Email the code to the buyer.'],
                'files' => ['fernhill/fernhill-drupal' => ['web/modules/custom/fernhill_giftcard/fernhill_giftcard.info.yml', 'web/modules/custom/fernhill_giftcard/src/Form/GiftCardForm.php', 'web/modules/custom/fernhill_giftcard/src/Plugin/Commerce/CheckoutPane/RedeemGiftCard.php', 'config/sync/commerce_checkout.commerce_checkout_flow.default.yml']],
                'risks' => ['Config changes to the checkout flow: import on the preview before live.'],
                'testing' => ['Kernel tests for redeeming a code once.'],
                'test_steps' => ['Buy a £20 gift card on the preview.', 'Redeem its code at checkout.', 'Try the same code again and check it is refused.'],
            ],
            'FERN-88' => [
                'summary' => 'Update drupal/core to 11.3.2 to fix SA-CORE-2026-004 (critical access bypass in JSON:API).',
                'steps' => ['Update drupal/core-recommended and drupal/core-composer-scaffold to 11.3.2.', 'Regenerate composer.lock for those packages only.', 'Run database updates on the preview.'],
                'files' => ['fernhill/fernhill-drupal' => ['composer.json', 'composer.lock']],
                'risks' => ['Patch release: no API changes expected.', 'Database updates run on deploy.'],
                'testing' => ['CI runs the Drupal tests; check the shop on the preview.'],
                'test_steps' => ['Place a test order on the preview.', 'Check /admin/reports/status shows 11.3.2 with no warnings.'],
            ],
            'lifna-ui#38' => [
                'summary' => 'Add a side panel component that collapses to an icon rail and becomes a drawer on phones.',
                'steps' => ['Add `<x-lifna::side-panel>` with collapsed and expanded states.', 'Remember the state per page in local storage.', 'Make it a drawer below 640 px with a focus trap.'],
                'files' => ['Lifnaio/lifna-ui' => ['resources/views/components/side-panel.blade.php', 'resources/js/side-panel.js', 'tests/Feature/ComponentsTest.php']],
                'risks' => ['Pilot and Cloud adopt it in their own pull requests.'],
                'testing' => ['Component tests and an axe check in light and dark.'],
                'test_steps' => ['Collapse and expand the panel with the keyboard.', 'Open it on a phone and check focus stays inside.'],
            ],
            'lifna-energy#12' => [
                'summary' => 'Import tariffs in UTC so the clock change no longer drops a half-hour rate.',
                'steps' => ['Parse supplier timestamps as Europe/London and store them in UTC.', 'Add a test for the October and March clock changes.'],
                'files' => ['Lifnaio/lifna-energy' => ['app/Imports/TariffImport.php', 'tests/Feature/TariffImportTest.php']],
                'risks' => ['Existing rows are already wrong for 26 October: a one-off fix is listed separately.'],
                'testing' => ['Tests for both clock changes.'],
                'test_steps' => ['Import the 26 October file and check there are 50 half-hourly rates.'],
            ],
            'billing-ledger' => [
                'summary' => 'Round ledger totals per line before summing, as the auditors asked.',
                'steps' => ['Round each line to pence before summing.', 'Recalculate this year\'s totals in a one-off command.'],
                'files' => ['Lifnaio/billing-ledger' => ['app/Ledger/Totals.php', 'app/Console/Commands/RecalculateTotals.php', 'tests/Feature/TotalsTest.php']],
                'risks' => ['Totals change by up to a penny per invoice.'],
                'testing' => ['Unit tests for rounding.'],
                'test_steps' => ['Compare three invoices with the auditors\' figures.'],
            ],
        ];
    }

    /** The mockup story a task follows, if it has one. */
    public static function storyKey(Task $task): ?string
    {
        if ($task->external_id && isset(self::stories()[$task->external_id])) {
            return $task->external_id;
        }

        if ($task->external_id && preg_match('#^[\w.-]+/([\w.-]+)\#(\d+)$#', $task->external_id, $m) && isset(self::stories()[$m[1].'#'.$m[2]])) {
            return $m[1].'#'.$m[2];
        }

        return $task->repository && isset(self::stories()[basename($task->repository->full_name)]) && str_contains(strtolower($task->title), 'ledger')
            ? basename($task->repository->full_name) : null;
    }

    /**
     * A reply holding plan version $version for the task.
     *
     * @param  string|null  $changed  what this version changes, for a revision
     */
    public static function planReply(Task $task, int $version, ?string $changed = null, bool $material = false): string
    {
        $story = self::stories()[self::storyKey($task) ?? ''] ?? self::generic($task);
        $repositories = $task->legs()->map(fn (Task $leg) => $leg->repository?->full_name)->filter()->values()->all();
        $changed ??= $story['changes'][$version] ?? null;

        $plan = $story['summary'];
        if ($version > 1 && $changed) {
            $plan .= "\n\nChanged: {$changed}";
        }

        if ($design = self::designSection($task)) {
            $plan .= "\n\n## Design\n\n{$design}";
        }

        $plan .= "\n\n## Implementation plan\n\n".collect($story['steps'])->map(fn ($step, $i) => ($i + 1).'. '.$step)->implode("\n");

        foreach ($repositories as $name) {
            $files = $story['files'][$name] ?? self::filesFor($task, $name);
            $plan .= "\n\n## {$name}\n\n".collect($files)->map(fn ($file) => "- `{$file}`")->implode("\n");
        }

        if ($material && isset($story['material'])) {
            $plan .= "\n\n## What changed beyond the approved plan\n\n".$story['material'];
        }

        $plan .= "\n\n## Risks and order\n\n".collect($story['risks'])->map(fn ($risk) => "- {$risk}")->implode("\n");
        $plan .= "\n\n## Testing strategy\n\n".collect($story['testing'])->map(fn ($line) => "- {$line}")->implode("\n");

        $intro = match (true) {
            $material => "While writing the change I found it needs more than the approved plan covers, so here is plan v{$version} for approval.",
            $version > 1 => "Here is plan v{$version}.".($changed ? '' : ' I folded in your feedback.'),
            count($repositories) > 1 => 'I\'ve read the ticket and the '.count($repositories).' repositories. Here is my plan, one pull request per repository.',
            default => 'I\'ve read the request and the repository. Here is my plan.',
        };

        $order = count($repositories) > 1 ? "\n<merge_order>\n".implode("\n", self::mergeOrder($repositories))."\n</merge_order>" : '';

        return "{$intro}\n\n<plan>\n{$plan}\n</plan>\n<test_steps>\n".collect($story['test_steps'])->map(fn ($step, $i) => ($i + 1).'. '.$step)->implode("\n")."\n</test_steps>{$order}\n\nApprove it, ask for changes, or ask someone else to review it.";
    }

    /** What a plan says about the task's Figma designs, or null when it has none. */
    private static function designSection(Task $task): ?string
    {
        $specs = $task->designs()->onTask()->with('latestSnapshot')->get()->pluck('latestSnapshot.spec')->filter();

        if ($specs->isEmpty()) {
            return null;
        }

        $different = [
            'The purple `#5B2BE0` isn\'t one of your colours, so Pilot uses the lifna-ui accent.',
            'There is no frame for a fail without a note. Pilot adds an error message under the box.',
        ];
        $built = 'The Pass and Fail choices, note box and Save button already exist in lifna-ui. Only the result card is new.';

        if ($specs->contains(fn (string $spec) => str_contains($spec, 'Add a screenshot'))) {
            $built .= ' Screenshots use the file picker from the message box.';
        }

        return "**Built from your components**\n\n{$built}\n\n**Different from the design**\n\n".collect($different)->map(fn ($line) => "- {$line}")->implode("\n");
    }

    /** A plan that only fixes the checks that failed. */
    public static function fixChecksReply(Task $task, string $checksMessage): string
    {
        $checks = preg_match_all('/\*\*([^*]+)\*\*/', $checksMessage, $m) ? array_values(array_filter($m[1], fn ($name) => ! str_contains($name, 'Checks failed'))) : [];
        $name = $checks !== [] ? implode(', ', array_unique($checks)) : 'the failed checks';
        $leg = preg_match('/in `?([\w.-]+\/[\w.-]+)`?/', $checksMessage, $repo) ? rtrim($repo[1], '.') : ($task->repository?->full_name ?? 'the repository');
        $file = preg_match('/([\w\/.-]+\.php)/', $checksMessage, $f) ? $f[1] : 'app/Services/Tasks/TaskTesting.php';

        $plan = "Fix {$name} on the pull request in {$leg}.\n\n## Implementation plan\n\n1. Correct the formatting and imports the check reported in `{$file}`.\n2. Re-run the checks on the new commit.\n\n## {$leg}\n\n- `{$file}`\n\n## Risks and order\n\n- None: formatting only, no behaviour changes.\n\n## Testing strategy\n\n- The same CI checks on the new commit.";

        return "The checks failed because of formatting in `{$file}`. This is a small fix within the approved plan.\n\n<plan>\n{$plan}\n</plan>";
    }

    /**
     * The first reply on a short or vague request: questions as an answer card, the way the agent asks them.
     *
     * @return array{text: string, questions: list<array<string, mixed>>}
     */
    public static function questions(Task $task): array
    {
        $repository = $task->repository?->full_name ?? 'the repository';

        if (str_contains(strtolower($task->title.' '.$task->description), 'readme')) {
            return [
                'text' => "I've read the README in {$repository}. Before I write a plan I need two decisions from you.",
                'questions' => [
                    ['question' => 'Which way of installing should the README lead with?', 'context' => 'It currently starts with DDEV, then repeats most steps for a plain PHP setup.',
                        'options' => [['label' => 'DDEV first', 'description' => 'Plain PHP moves to its own short section'], ['label' => 'Plain PHP first', 'description' => 'DDEV becomes the optional extra']], 'recommended' => 0],
                    ['question' => 'Should the Laravel Cloud steps move to the deployment guide?',
                        'options' => [['label' => 'Move them', 'description' => 'The README links to docs/deploy-laravel-cloud.md'], ['label' => 'Keep them in the README']], 'recommended' => 0],
                ],
            ];
        }

        $request = strtolower($task->title.' '.$task->description);

        // The theme story asks about where a preference lives; any other short request gets questions that fit most features.
        if (preg_match('/\b(dark mode|theme|preference|setting)\b/', $request)) {
            return [
                'text' => "I've looked through {$repository}. Before I write a plan I need two decisions from you.",
                'questions' => [
                    ['question' => 'Where should the setting be remembered?', 'context' => 'People switch between phones and laptops, so the browser alone may surprise them.',
                        'options' => [['label' => 'On the account', 'description' => 'Follows the person to every device'], ['label' => 'In this browser only', 'description' => 'No database change']], 'recommended' => 0],
                    ['question' => 'Should this apply to every team the person belongs to?',
                        'options' => [['label' => 'Per team', 'description' => 'Each team remembers its own choice'], ['label' => 'One choice for all teams']], 'recommended' => 0],
                ],
            ];
        }

        return [
            'text' => "I've looked through {$repository}. The request is short, so before I write a plan I need two decisions from you.",
            'questions' => [
                ['question' => 'Who should be able to use this?', 'context' => 'The existing pages in this area are open to every member, apart from billing.',
                    'options' => [['label' => 'Every member of the team', 'description' => 'Follows the existing page permissions'], ['label' => 'Admins and owners only', 'description' => 'Adds a policy check']], 'recommended' => 0],
                ['question' => 'Should it be switched on for everyone straight away?',
                    'options' => [['label' => 'Yes, for everyone', 'description' => 'No new setting'], ['label' => 'Behind a team setting', 'description' => 'Off until an admin turns it on']], 'recommended' => 0],
            ],
        ];
    }

    /** An investigation-only workflow's findings, written as the plan it approves. */
    public static function investigationReply(Task $task, int $version = 1, ?string $changed = null): string
    {
        $intro = $version > 1
            ? "Here is version {$version} of the findings, with your feedback folded in. Approving it closes the investigation without changing any code."
            : "I've traced the slow page. Here is what I found; approving this closes the investigation without changing any code.";
        $changes = $version > 1 && $changed ? "\n\nChanged: {$changed}" : '';

        return "{$intro}\n\n<plan>\nThe All tasks page loads every task's repositories and latest message one task at a time, so 3,000 tasks run about 6,000 queries.{$changes}\n\n## Findings\n\n1. `TaskIndexController` eager loads `repositories` but not `latestMessage`, so each row queries again.\n2. The repository access check runs per task instead of once per repository.\n3. There is no index on `tasks.updated_at`, which the default sort uses.\n\n## Recommended next steps\n\n- Eager load the latest message with a subquery (expected under 20 queries).\n- Check repository access once per repository and reuse it for every task.\n- Add an index on `tasks (project_id, updated_at)`.\n\n## Risks and order\n\n- The index is safe to add online on MySQL 8.\n\n## Testing strategy\n\n- A query-count test for the All tasks page with 50 tasks.\n</plan>";
    }

    /** A conversational answer when no plan is due, such as a question about an open pull request. */
    public static function answer(Task $task, string $question): string
    {
        $question = Str::lower($question);
        $version = (int) $task->plans()->max('version');

        return match (true) {
            str_contains($question, 'test') => 'The plan\'s testing steps are in the Testing strategy section. Once the pull request is ready you can hand testing to a tester from Task details.',
            str_contains($question, 'merge') => 'Merging stays with people. When the checks pass and the review is approved, merge the pull request on the Git host; Pilot notices and moves the task to Done.',
            str_contains($question, 'why') => 'I chose that approach because it keeps the change inside the files the plan names and needs no new dependencies.',
            str_ends_with(trim($question), '?') && $version > 0 => "Not as plan v{$version} stands: it only covers what its Implementation plan section lists. If you want that included, choose Request changes on the plan and say so, and I'll write plan v".($version + 1).' for you to approve.',
            str_ends_with(trim($question), '?') => 'I\'ll cover that in the plan. Once it\'s written you can approve it or ask for changes.',
            default => 'Noted. If you want me to change the work, tell me what to change and I\'ll write a new plan version for you to approve.',
        };
    }

    /** Whether a message asks for changes to work, rather than asking a question. */
    public static function asksForChange(TaskMessage $message): bool
    {
        $body = Str::lower(trim((string) $message->body));

        return $body !== '' && ! str_ends_with($body, '?');
    }

    /** Files a generic plan names in one repository, from the task's title. */
    public static function filesFor(Task $task, string $repository): array
    {
        $slug = Str::studly(Str::limit(Str::slug($task->title, ' '), 40, ''));
        $stack = DemoWorld::repositories()[$repository]['stack'] ?? 'laravel';

        return match ($stack) {
            'drupal' => ['web/modules/custom/'.Str::snake($slug).'/'.Str::snake($slug).'.module', 'config/sync/system.site.yml'],
            'blade' => ['resources/views/components/'.Str::kebab($slug).'.blade.php', 'tests/Feature/ComponentsTest.php'],
            default => ['app/Services/'.$slug.'.php', 'resources/views/tasks/show.blade.php', 'tests/Feature/'.$slug.'Test.php'],
        };
    }

    /** @return array{summary: string, steps: list<string>, files: array<string, list<string>>, risks: list<string>, testing: list<string>, test_steps: list<string>} */
    private static function generic(Task $task): array
    {
        $title = Str::finish(trim($task->title), '.');
        $criteria = collect(preg_split('/\R/', (string) $task->description))->map(fn ($line) => trim($line))
            ->filter(fn ($line) => preg_match('/^(\d+[.)]|[-*])\s+/', $line))->map(fn ($line) => preg_replace('/^(\d+[.)]|[-*])\s+/', '', $line))->values();

        $steps = $criteria->isNotEmpty()
            ? $criteria->take(5)->map(fn ($line) => Str::ucfirst(Str::finish($line, '.')))->all()
            : ['Find where this behaviour lives and how it is tested today.', 'Make the change in the smallest set of files.', 'Add or update feature tests for the new behaviour.'];

        return [
            'summary' => $title.' '.($criteria->isNotEmpty() ? 'The plan covers each acceptance criterion in turn.' : 'The change stays small and follows the existing patterns.'),
            'steps' => $steps,
            'files' => [],
            'risks' => ['No schema or dependency changes.', 'Behaviour changes only where the request asks for it.'],
            'testing' => ['Feature tests for the new behaviour, run in CI on SQLite and MySQL.'],
            'test_steps' => ['Open the changed screen.', 'Check it behaves as the request describes.'],
        ];
    }

    /** UI libraries before the apps that use them, Cloud before Pilot. */
    private static function mergeOrder(array $repositories): array
    {
        $rank = fn (string $name) => match (true) {
            str_contains($name, 'lifna-ui') => 0,
            str_contains($name, 'lifna-core') => 1,
            default => 2,
        };

        usort($repositories, fn ($a, $b) => $rank($a) <=> $rank($b));

        return $repositories;
    }
}
