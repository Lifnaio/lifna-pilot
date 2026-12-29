<?php

use App\Enums\OrganisationRole;
use App\Models\AuditEvent;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\User;
use App\Notifications\TaskNeedsYouNotification;
use App\Services\Tasks\AttentionEmails;
use App\Services\Tasks\PullRequestSync;
use App\Services\Tasks\TaskTesting;
use App\Services\Workflows\WorkflowService;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

function archiveTeam(OrganisationRole $role = OrganisationRole::Developer): array
{
    $user = User::factory()->create();
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => $role]);
    $project = Project::factory()->for($organisation)->create(['name' => 'Shop']);
    ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop']);

    return [$user, $project];
}

function archiveTask(Project $project, User $user, string $title, string $status = Task::STATUS_PLAN_READY, array $extra = []): Task
{
    return Task::factory()->for($project)->create([
        'project_repository_id' => $project->repositories()->first()->id,
        'created_by' => $user->id,
        'title' => $title,
        'status' => $status,
        ...$extra,
    ]);
}

test('a developer archives a task: it leaves the task list and is kept, with an audit record', function () {
    [$user, $project] = archiveTeam();
    $task = archiveTask($project, $user, 'Old idea');
    archiveTask($project, $user, 'Still going');

    $this->actingAs($user)->post(route('projects.tasks.archive', [$project, $task]))
        ->assertRedirect(route('tasks.index', ['scope' => 'all']))
        ->assertSessionHas('status', 'Archived "Old idea". You\'ll find it under Archived on this page.');

    expect($task->fresh()->archived_at)->not->toBeNull()
        ->and($task->fresh()->trashed())->toBeFalse()
        ->and(AuditEvent::where('action', 'task.archived')->where('subject_id', $task->id)->where('actor_id', $user->id)->exists())->toBeTrue();

    $this->actingAs($user)->get(route('tasks.index', ['scope' => 'all']))
        ->assertSee('Still going')
        ->assertDontSee('hover:underline">Old idea</a>', false);

    $this->actingAs($user)->get(route('tasks.index', ['scope' => 'archived']))
        ->assertSee('Archived tasks')
        ->assertSee('hover:underline">Old idea</a>', false)
        ->assertDontSee('hover:underline">Still going</a>', false);
});

test('an archived task can still be opened and restored from its page', function () {
    [$user, $project] = archiveTeam();
    $task = archiveTask($project, $user, 'Old idea', Task::STATUS_PLAN_READY, ['archived_at' => now()]);

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))
        ->assertOk()
        ->assertSee('data-archived', false)
        ->assertSee('Restore')
        ->assertDontSee('data-archive-task', false);

    $this->actingAs($user)->delete(route('projects.tasks.restore', [$project, $task]))
        ->assertSessionHas('status', 'Task restored.');

    expect($task->fresh()->archived_at)->toBeNull()
        ->and(AuditEvent::where('action', 'task.restored')->where('subject_id', $task->id)->exists())->toBeTrue();

    $this->actingAs($user)->get(route('dashboard'))->assertSee('Old idea')->assertDontSee('data-archived-link', false);
    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertDontSee('data-archived', false)->assertSee('Archive task');
});

test('a task can\'t be archived while Pilot is writing its change', function () {
    [$user, $project] = archiveTeam();
    $task = archiveTask($project, $user, 'Busy', Task::STATUS_IMPLEMENTING);

    $this->actingAs($user)->from(route('projects.tasks.show', [$project, $task]))
        ->post(route('projects.tasks.archive', [$project, $task]))
        ->assertRedirect(route('projects.tasks.show', [$project, $task]))
        ->assertSessionHasErrors(['archive' => 'Pilot is writing a change for this task. Archive it once that has finished.']);

    expect($task->fresh()->archived_at)->toBeNull();
});

test('reviewers and viewers can\'t archive or restore tasks', function (OrganisationRole $role) {
    [$owner, $project] = archiveTeam(OrganisationRole::Owner);
    $person = User::factory()->create();
    $project->organisation->members()->attach($person->id, ['role' => $role]);
    $task = archiveTask($project, $owner, 'Old idea');
    $archived = archiveTask($project, $owner, 'Gone', Task::STATUS_MERGED, ['archived_at' => now()]);

    $this->actingAs($person)->get(route('projects.tasks.show', [$project, $task]))->assertOk()->assertDontSee('Archive task');
    $this->actingAs($person)->post(route('projects.tasks.archive', [$project, $task]))->assertForbidden();
    $this->actingAs($person)->delete(route('projects.tasks.restore', [$project, $archived]))->assertForbidden();

    expect($task->fresh()->archived_at)->toBeNull()->and($archived->fresh()->archived_at)->not->toBeNull();
})->with([OrganisationRole::Reviewer, OrganisationRole::Viewer]);

test('another team can\'t archive, restore or see my archived tasks', function () {
    [$user, $project] = archiveTeam(OrganisationRole::Owner);
    $task = archiveTask($project, $user, 'Mine');
    $archived = archiveTask($project, $user, 'My archived', Task::STATUS_MERGED, ['archived_at' => now()]);
    [$other, $otherProject] = archiveTeam(OrganisationRole::Owner);

    $this->actingAs($other)->post(route('projects.tasks.archive', [$project, $task]))->assertNotFound();
    $this->actingAs($other)->delete(route('projects.tasks.restore', [$project, $archived]))->assertNotFound();
    // A task from my project can't be reached through theirs either.
    $this->actingAs($other)->post(route('projects.tasks.archive', [$otherProject, $task]))->assertNotFound();
    $this->actingAs($other)->get(route('tasks.index', ['scope' => 'archived']))->assertDontSee('My archived');

    expect($task->fresh()->archived_at)->toBeNull()->and($archived->fresh()->archived_at)->not->toBeNull();
});

test('archived tasks leave the sidebar and the Overview', function () {
    [$user, $project] = archiveTeam(OrganisationRole::Owner);
    $open = archiveTask($project, $user, 'Add VAT');
    archiveTask($project, $user, 'Archived plan', Task::STATUS_PLAN_READY, ['archived_at' => now()]);
    archiveTask($project, $user, 'Archived merge', Task::STATUS_MERGED, ['merged_at' => now(), 'archived_at' => now()]);

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $open]))
        ->assertSee('Add VAT')
        ->assertDontSee('Archived plan');

    $this->actingAs($user)->get(route('dashboard'))
        ->assertSee('Add VAT')
        ->assertDontSee('Archived plan')
        ->assertSeeInOrder(['data-stat="needs-you">1<', 'data-stat="working">0<', 'data-stat="with-others">0<'], false)
        // Merged tasks archive themselves, so recent activity still lists them.
        ->assertSeeInOrder(['Recent activity', 'Archived merge']);
});

test('nobody is emailed about an archived task', function () {
    Notification::fake();
    [$user, $project] = archiveTeam();
    $task = archiveTask($project, $user, 'Archived plan', Task::STATUS_PLAN_READY, ['archived_at' => now()]);
    $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_COMPLETE, 'body' => 'Plan ready']);
    $emails = app(AttentionEmails::class);

    $emails->run();
    $this->travel(AttentionEmails::DELAY_MINUTES + 1)->minutes();
    $emails->run();

    Notification::assertNotSentTo($user, TaskNeedsYouNotification::class);
});

function archivePullRequest(Project $project, User $user, string $title = 'Gift wrap'): Task
{
    $project->repositories()->first()->update(['github_repository_id' => 555]);

    return archiveTask($project, $user, $title, Task::STATUS_PR_OPEN, ['branch' => 'pilot/task-gift-wrap', 'pull_request_number' => 7]);
}

test('a task archives itself once its pull request is merged, and says so in the chat', function () {
    [$user, $project] = archiveTeam();
    $task = archivePullRequest($project, $user);

    app(PullRequestSync::class)->closed(555, 7, true, now()->toIso8601String(), 'chris');

    $task->refresh();
    expect($task->status)->toBe(Task::STATUS_MERGED)
        ->and($task->archived_at)->not->toBeNull()
        ->and($task->messages()->latest('id')->first()->body)->toBe('Pull request #7 was merged by @chris. This task is done, so Pilot has archived it. You can restore it from this page.')
        ->and(AuditEvent::where('action', 'task.archived')->where('subject_id', $task->id)->whereNull('actor_id')->exists())->toBeTrue();

    $this->actingAs($user)->get(route('tasks.index', ['scope' => 'all']))->assertDontSee('Gift wrap');
    $this->get(route('tasks.index', ['scope' => 'completed']))->assertSee('Gift wrap');
    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertSee('data-archived', false)->assertSee('Restore');
});

test('a workflow that tests after merging keeps the merged task open, in the lists and unarchivable, until a pass', function () {
    [$user, $project] = archiveTeam(OrganisationRole::Owner);
    $workflow = app(WorkflowService::class)->createFromTemplate($project->organisation, $user, 'Test after merge', 'uat-after');
    $task = archivePullRequest($project, $user);
    $task->update(['workflow_version_id' => $workflow->latestVersion()->first()->id, 'checks_sha' => str_repeat('a', 40)]);

    app(PullRequestSync::class)->closed(555, 7, true, now()->toIso8601String(), 'chris');

    $task->refresh();
    expect($task->status)->toBe(Task::STATUS_MERGED)
        ->and($task->archived_at)->toBeNull()
        ->and($task->messages()->latest('id')->first()->body)->toContain('tests after merging, so it stays open until someone records a pass')
        ->and(Task::query()->openWork()->whereKey($task->id)->exists())->toBeTrue()
        ->and(Task::query()->finishedWork()->whereKey($task->id)->exists())->toBeFalse();

    // Archiving by hand is refused while the gate is open, and the page says why instead of offering it.
    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertSee('data-archive-blocked', false)->assertDontSee('data-archive-task', false);
    $this->post(route('projects.tasks.archive', [$project, $task]))->assertSessionHasErrors('archive');
    expect($task->fresh()->archived_at)->toBeNull();

    // The pass is the last gate: the task is done and tidied away like any merged task.
    $run = app(TaskTesting::class)->request($task->fresh(), $user, $user);
    app(TaskTesting::class)->record($run->fresh(), $user, true, null);

    $task->refresh();
    expect($task->archived_at)->not->toBeNull()
        ->and($task->messages()->reorder('id', 'desc')->first()->body)->toContain('recorded a pass after merging, so this task is done')
        ->and(Task::query()->finishedWork()->whereKey($task->id)->exists())->toBeTrue();
    $this->get(route('projects.tasks.show', [$project, $task]))->assertSee('You are testing it.');
});

test('a pull request closed without merging leaves its task in the list, as the work can carry on', function () {
    [$user, $project] = archiveTeam();
    $task = archivePullRequest($project, $user);

    app(PullRequestSync::class)->closed(555, 7, false, null, 'sam');

    expect($task->fresh()->status)->toBe(Task::STATUS_PR_CLOSED)
        ->and($task->fresh()->archived_at)->toBeNull()
        ->and(AuditEvent::where('action', 'task.archived')->exists())->toBeFalse();
});

test('a merged task that was restored stays restored', function () {
    [$user, $project] = archiveTeam();
    $task = archivePullRequest($project, $user);
    app(PullRequestSync::class)->closed(555, 7, true, now()->toIso8601String(), 'chris');

    $this->actingAs($user)->delete(route('projects.tasks.restore', [$project, $task]));
    // A late duplicate webhook finds the task already finished and leaves it alone.
    app(PullRequestSync::class)->closed(555, 7, true, now()->toIso8601String(), 'chris');

    expect($task->fresh()->archived_at)->toBeNull();
});

test('tasks merged before automatic archiving are archived once, and nothing else is touched', function () {
    [$user, $project] = archiveTeam();
    $merged = archiveTask($project, $user, 'Old merge', Task::STATUS_MERGED, ['merged_at' => now()->subWeek()]);
    $closed = archiveTask($project, $user, 'Closed', Task::STATUS_PR_CLOSED);
    $open = archiveTask($project, $user, 'Still going', Task::STATUS_PR_OPEN, ['pull_request_number' => 9]);
    $byHand = archiveTask($project, $user, 'Archived by hand', Task::STATUS_MERGED, ['merged_at' => now()->subWeeks(2), 'archived_at' => now()->subDay()]);
    $migration = require database_path('migrations/2026_12_18_000100_archive_already_merged_tasks.php');

    $migration->up();

    expect($merged->fresh()->archived_at->equalTo($merged->merged_at))->toBeTrue()
        ->and($closed->fresh()->archived_at)->toBeNull()
        ->and($open->fresh()->archived_at)->toBeNull()
        ->and($byHand->fresh()->archived_at->equalTo($byHand->archived_at))->toBeTrue();

    $migration->down();

    expect($merged->fresh()->archived_at)->toBeNull()
        ->and($byHand->fresh()->archived_at)->not->toBeNull();
});

test('archiving sits in the task details menu, and the state card carries no badge repeating the state', function () {
    [$user, $project] = archiveTeam();
    $task = archiveTask($project, $user, 'Still going', Task::STATUS_PLAN_READY);

    $page = $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertOk();
    $html = $page->getContent();

    expect($html)->toMatch('/data-task-actions[\s\S]*data-submits="archive-task"[\s\S]*data-archive-task/')
        ->and($html)->toContain('<form id="archive-task" method="POST" action="'.route('projects.tasks.archive', [$project, $task]).'" hidden>');

    $state = Str::between($html, 'data-task-state=', 'data-lifecycle');
    expect($state)->not->toContain('lifna-badge')->not->toContain('Awaiting feedback');
});
