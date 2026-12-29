<?php

use App\Enums\OrganisationRole;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\TaskPlan;
use App\Models\TaskRepository;
use App\Models\User;
use App\Services\Tasks\TaskNextAction;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Http::fake();
});

/** A developer, their repository and a task of theirs in the given state. */
function nextActionTask(string $status, array $extra = []): array
{
    $user = User::factory()->create(['name' => 'Sam']);
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => OrganisationRole::Owner]);
    $project = Project::factory()->for($organisation)->create();
    $repository = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop', 'github_repository_id' => 555]);
    $task = Task::factory()->for($project)->create(['project_repository_id' => $repository->id, 'created_by' => $user->id, 'title' => 'Docs', 'status' => $status, ...$extra]);

    return [$user, $project, $task];
}

function nextActionPlan(Task $task, int $version = 1): void
{
    $message = $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_COMPLETE, 'body' => 'Here is the plan.']);
    $task->plans()->create(['version' => $version, 'body' => 'Add docs', 'status' => TaskPlan::STATUS_PROPOSED, 'task_message_id' => $message->id]);
}

/** The header's action as this person sees it, or null; and that a link inside the page leads to something on it. */
function nextActionSeen(User $user, Task $task): ?array
{
    $html = test()->actingAs($user)->get(route('projects.tasks.show', [$task->project_id, $task]))->assertOk()->getContent();
    // The poller's copy sits in a template, which a browser doesn't count as part of the page.
    $html = preg_replace('#<template.*?</template>#s', '', $html);
    $page = new DOMXPath(tap(new DOMDocument)->loadHTML('<?xml encoding="utf-8"?>'.$html, LIBXML_NOERROR));
    $link = $page->query('//*[@data-next-action]//a')->item(0);
    if (! $link) {
        return null;
    }
    $href = $link->getAttribute('href');
    if (str_starts_with($href, '#')) {
        expect($page->query('//*[@id="'.substr($href, 1).'"]')->length)->toBe(1);
    }
    $after = $page->query('//*[@data-what-happens-next]')->item(0);

    return [trim(preg_replace('/\s+/u', ' ', $link->textContent)), $href, $after?->textContent];
}

test('a plan to review is the next action, and says what approving it does', function () {
    [$user, , $task] = nextActionTask(Task::STATUS_PLAN_READY);
    nextActionPlan($task);

    expect(nextActionSeen($user, $task))->toBe(['Go to plan', '#plan-v1', "Once it's approved, Pilot writes the change and opens a pull request."]);
});

test('a follow-up plan adds to the pull request that is already open', function () {
    [$user, , $task] = nextActionTask(Task::STATUS_PLAN_READY, ['branch' => 'pilot/docs', 'pull_request_number' => 7, 'pull_request_url' => 'https://github.com/acme/shop/pull/7']);
    nextActionPlan($task);

    expect(nextActionSeen($user, $task))->toBe(['Go to plan', '#plan-v1', "Once it's approved, Pilot adds the change to the pull request."]);
});

test('someone who can only follow the task is offered nothing to do', function () {
    [, $project, $task] = nextActionTask(Task::STATUS_PLAN_READY);
    nextActionPlan($task);
    $viewer = User::factory()->create();
    $project->organisation->members()->attach($viewer->id, ['role' => OrganisationRole::Viewer]);

    expect(nextActionSeen($viewer, $task))->toBeNull();
});

test('nothing is offered while Pilot is working, or once the task is finished', function (string $status, array $extra) {
    [$user, , $task] = nextActionTask($status, $extra);
    if ($status === Task::STATUS_IMPLEMENTING) {
        $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_PENDING]);
    }

    expect(nextActionSeen($user, $task))->toBeNull();
})->with([
    'building' => [Task::STATUS_IMPLEMENTING, []],
    'merged and archived' => fn () => [Task::STATUS_MERGED, ['merged_at' => now(), 'archived_at' => now()]],
]);

test('a failed build leads to what went wrong, and can be tried again from Task details', function () {
    [$user, , $task] = nextActionTask(Task::STATUS_APPROVED);
    nextActionPlan($task);
    $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_FAILED, 'error' => 'The tests did not run.']);

    expect(nextActionSeen($user, $task))->toBe(['See what failed', '#latest', 'Try again, or tell Pilot what to do differently.']);
    $this->get(route('projects.tasks.show', [$task->project_id, $task]))->assertSee('data-retry-step', false);
});

/** The action for a reason that is this person's, on a page that shows none of the cards. */
function nextActionWithoutCards(Task $task, string $reason): ?array
{
    $shown = array_fill_keys(['questions', 'testing', 'review', 'part_built', 'conflicts', 'check', 'jira_comment', 'jira_unreadable'], false) + ['comment' => null];

    return app(TaskNextAction::class)->for($task, ['state' => ['group' => 'needs_you', 'reason' => $reason, 'label' => '', 'icon' => '', 'key' => null], 'mine' => true], $shown);
}

test('an approved pull request opens where a person merges it', function () {
    [, , $task] = nextActionTask(Task::STATUS_PR_OPEN, ['branch' => 'pilot/docs', 'pull_request_number' => 7, 'pull_request_url' => 'https://github.com/acme/shop/pull/7']);

    expect(nextActionWithoutCards($task->fresh(), 'merge'))->toBe(['label' => 'Open #7', 'href' => 'https://github.com/acme/shop/pull/7', 'after' => 'It waits for a person to merge it.', 'external' => true]);
});

test('with several repositories, the pull request still open is the one to merge', function () {
    [, $project, $task] = nextActionTask(Task::STATUS_PR_OPEN, ['branch' => 'pilot/docs', 'pull_request_number' => 7, 'pull_request_url' => 'https://github.com/acme/shop/pull/7', 'open_pull_requests' => 1]);
    TaskRepository::where('task_id', $task->id)->delete();
    TaskRepository::create(['task_id' => $task->id, 'project_repository_id' => $task->project_repository_id, 'primary' => true, 'status' => Task::STATUS_MERGED, 'branch' => 'pilot/docs', 'pull_request_number' => 7, 'pull_request_url' => 'https://github.com/acme/shop/pull/7', 'merged_at' => now()]);
    $other = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/api', 'github_repository_id' => 556]);
    TaskRepository::create(['task_id' => $task->id, 'project_repository_id' => $other->id, 'primary' => false, 'status' => Task::STATUS_PR_OPEN, 'branch' => 'pilot/docs', 'pull_request_number' => 9, 'pull_request_url' => 'https://github.com/acme/api/pull/9']);

    expect(nextActionWithoutCards($task->fresh(), 'merge'))->toMatchArray(['label' => 'Open #9', 'href' => 'https://github.com/acme/api/pull/9']);
});

test('without its card, an action leads to the latest message', function (string $reason) {
    [, , $task] = nextActionTask(Task::STATUS_PR_OPEN);

    expect(nextActionWithoutCards($task, $reason)['href'])->toBe('#latest');
})->with(['questions', 'comment', 'failed', 'rest', 'checks', 'conflicts', 'changes', 'testing', 'test_ready', 'jira_comment', 'jira_unreadable', 'something new']);

test('the conversation\'s refresh carries the next action', function () {
    [$user, , $task] = nextActionTask(Task::STATUS_PLAN_READY);
    nextActionPlan($task);

    $this->actingAs($user)->get(route('projects.tasks.messages', [$task->project_id, $task]), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()
        ->assertSee('<template data-next>', false)->assertSee('Go to plan');
});
