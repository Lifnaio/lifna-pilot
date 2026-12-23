<?php

use App\Enums\OrganisationRole;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\TaskRepository;
use App\Models\User;

/** A task with an open pull request in acme/shop, and the Repositories panel its page shows. */
function panelTask(array $attributes = []): array
{
    // Without the GitHub App, opening the page can't refresh the pull request or its checks from GitHub.
    config()->set('services.github.app_id', null);
    $user = User::factory()->create();
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => OrganisationRole::Developer, 'approves_plans' => true]);
    $project = Project::factory()->for($organisation)->create();
    $repository = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop']);
    $task = Task::factory()->for($project)->create([
        'project_repository_id' => $repository->id, 'created_by' => $user->id, 'status' => Task::STATUS_PR_OPEN, 'branch' => 'pilot/task-1',
        'pull_request_number' => 7, 'pull_request_url' => 'https://github.com/acme/shop/pull/7', 'checks_sha' => 'head456', ...$attributes,
    ]);

    return [$user, $project, $task];
}

function panelHtml(User $user, Project $project, Task $task): string
{
    $html = test()->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertOk()->getContent();

    return preg_match('/<section[^>]*id="task-repositories".*?<\/section>/s', $html, $m) ? $m[0] : '';
}

/** The words of the panel, with runs of space folded. */
function panelText(string $html): string
{
    return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES)));
}

/** @return list<string> the one status each repository's row shows */
function panelStatuses(string $html): array
{
    preg_match_all('/<span[^>]*data-repository-status>(.*?)<\/span>/s', $html, $m);

    return array_map(panelText(...), $m[1]);
}

test('a repository says how it stands once', function (array $attributes, string $status, bool $open) {
    [$user, $project, $task] = panelTask($attributes);

    $html = panelHtml($user, $project, $task);

    expect(panelStatuses($html))->toBe([$status])
        ->and(panelText($html))->toStartWith('Repository ')->not->toContain('needs attention')
        ->and(substr_count(panelText($html), 'acme/shop'))->toBe(1)
        ->and((bool) preg_match('/<details class="group\/card"\s+open/', $html))->toBe($open);
})->with([
    'passing' => [['checks_state' => Task::CHECKS_PASSING], 'Checks passed', false],
    'running' => [['checks_state' => Task::CHECKS_PENDING], 'Checks running', false],
    'unreadable' => [['checks_state' => Task::CHECKS_UNREADABLE], "Checks can't be read", false],
    'nothing reported' => [['checks_state' => null], 'No checks yet', false],
    'failing' => [['checks_state' => Task::CHECKS_FAILING, 'checks_failing' => 'lint, tests'], '2 checks failed', true],
    'one failing' => [['checks_state' => Task::CHECKS_FAILING, 'checks_failing' => 'lint'], '1 check failed', true],
    'a matrix check is one check' => [['checks_state' => Task::CHECKS_FAILING, 'checks_failing' => 'tests (8.3, mysql), tests (8.4, mysql)'], '2 checks failed', true],
    'a list cut short is not counted' => [['checks_state' => Task::CHECKS_FAILING, 'checks_failing' => 'lint, tests, bui...'], 'Checks failed', true],
    'failing without names' => [['checks_state' => Task::CHECKS_FAILING, 'checks_failing' => null], 'Checks failed', true],
    'no pull request' => [['status' => Task::STATUS_PLANNING, 'branch' => null, 'pull_request_number' => null, 'pull_request_url' => null], 'No pull request yet', false],
    'merged' => [['status' => Task::STATUS_MERGED], 'Merged', false],
    'closed' => [['status' => Task::STATUS_PR_CLOSED], 'Closed without merging', false],
]);

test('failed checks are listed one per line, with the actions in view', function () {
    [$user, $project, $task] = panelTask(['checks_state' => Task::CHECKS_FAILING, 'checks_failing' => 'Drupal <standards>, tests (8.3, mysql)']);

    $html = panelHtml($user, $project, $task);
    preg_match('/<li data-failing-checks>.*?<\/ul>/s', $html, $list);

    expect(substr_count($list[0], '<li class='))->toBe(2)
        ->and($list[0])->toContain('Drupal &lt;standards&gt;')->toContain('tests (8.3, mysql)')
        ->and(panelText($html))->toContain('View logs')->toContain('pilot/task-1')
        ->and($html)->toContain('href="https://github.com/acme/shop/pull/7"')->toContain('href="https://github.com/acme/shop"');
});

test('merge conflicts show in the panel until they are resolved or a commit is pushed', function () {
    [$user, $project, $task] = panelTask(['checks_state' => Task::CHECKS_PASSING]);
    $task->messages()->create(['role' => TaskMessage::ROLE_USER, 'source' => TaskMessage::SOURCE_GITHUB, 'status' => TaskMessage::STATUS_COMPLETE, 'external_id' => 'conflicts:head456:main999', 'body' => 'Pull request #7 has merge conflicts.']);

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertSee('id="conflicts"', false)->assertSee('href="#conflicts"', false);
    $html = panelHtml($user, $project, $task);
    // The passing checks are still said, but not as the repository's status.
    expect(panelStatuses($html))->toBe(['Merge conflicts'])->and(panelText($html))->toContain('Checks passed')->not->toContain('Ready');

    $task->update(['checks_sha' => 'head457']);
    expect(panelStatuses(panelHtml($user, $project, $task)))->toBe(['Checks passed']);
});

test('checks that can\'t be read can be read again, and still link to the checks on GitHub', function () {
    [$user, $project, $task] = panelTask(['checks_state' => Task::CHECKS_UNREADABLE]);

    expect(panelHtml($user, $project, $task))->toContain('href="https://github.com/acme/shop/pull/7/checks"')->toContain('data-check-again');
});

test('with several repositories each row has its own status, and conflicts stay with the one that has them', function () {
    [$user, $project, $task] = panelTask(['checks_state' => Task::CHECKS_PASSING]);
    $api = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/api']);
    TaskRepository::query()->where('task_id', $task->id)->first()?->update(['status' => Task::STATUS_PR_OPEN]);
    TaskRepository::create(['task_id' => $task->id, 'project_repository_id' => $api->id, 'primary' => false, 'merge_order' => 2, 'status' => Task::STATUS_PR_OPEN, 'branch' => 'pilot/task-1',
        'pull_request_number' => 12, 'pull_request_url' => 'https://github.com/acme/api/pull/12', 'checks_state' => Task::CHECKS_PASSING, 'checks_sha' => 'apihead']);

    $html = panelHtml($user, $project, $task->fresh());
    expect(panelStatuses($html))->toBe(['Checks passed', 'Checks passed'])
        ->and(panelText($html))->toStartWith('Repositories 2 Checks passed on both');

    $task->messages()->create(['role' => TaskMessage::ROLE_USER, 'source' => TaskMessage::SOURCE_GITHUB, 'status' => TaskMessage::STATUS_COMPLETE, 'external_id' => 'conflicts:apihead:main999', 'body' => 'Conflicts.']);
    $html = panelHtml($user, $project, $task->fresh());
    expect(collect(panelStatuses($html))->countBy()->all())->toEqual(['Checks passed' => 1, 'Merge conflicts' => 1])
        ->and(panelText($html))->toContain('1 of 2 needs attention');
});
