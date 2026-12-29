<?php

use App\Enums\OrganisationRole;
use App\Models\AuditEvent;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\TaskPlan;
use App\Models\User;
use App\Notifications\TaskNeedsYouNotification;
use App\Services\Tasks\AttentionEmails;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;

function attentionTeam(OrganisationRole $role = OrganisationRole::Developer, int $repositoryId = 555): array
{
    $user = User::factory()->create(['name' => 'Sam']);
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => $role]);
    $project = Project::factory()->for($organisation)->create(['name' => 'Shop']);
    $repository = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop', 'github_repository_id' => $repositoryId]);

    return [$user, $project, $repository];
}

function attentionTask(Project $project, User $user, string $title, string $status, array $extra = []): Task
{
    return Task::factory()->for($project)->create([
        'project_repository_id' => $project->repositories()->first()->id,
        'created_by' => $user->id,
        'title' => $title,
        'status' => $status,
        ...$extra,
    ]);
}

function attentionPullRequest(Project $project, User $user, string $title = 'Docs', array $extra = []): Task
{
    return attentionTask($project, $user, $title, Task::STATUS_PR_OPEN, [
        'branch' => 'pilot/task-1-docs', 'pull_request_number' => 7, 'pull_request_url' => 'https://github.com/acme/shop/pull/7', ...$extra,
    ]);
}

function attentionReply(Task $task, string $status = TaskMessage::STATUS_COMPLETE): TaskMessage
{
    return $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => $status, 'body' => 'Which basket page?']);
}

function attentionReview(string $login, string $state, array $overrides = []): TestResponse
{
    $payload = array_replace_recursive([
        'action' => 'submitted',
        'repository' => ['id' => 555],
        'pull_request' => ['number' => 7, 'head' => ['ref' => 'pilot/task-1-docs']],
        'review' => ['id' => crc32($login.$state), 'state' => $state, 'body' => '', 'submitted_at' => '2026-12-13T20:00:00Z', 'author_association' => 'MEMBER', 'user' => ['login' => $login, 'type' => 'User']],
    ], $overrides);
    $body = json_encode($payload);
    $headers = ['X-GitHub-Event' => 'pull_request_review', 'X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', $body, 'whsec'), 'Content-Type' => 'application/json'];

    return test()->call('POST', route('github.webhook'), [], [], [], test()->transformHeadersToServerVars($headers), $body);
}

beforeEach(function () {
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);
    config()->set('services.github', [...config('services.github'),
        'webhook_secret' => 'whsec', 'app_id' => '12345', 'app_slug' => 'pilot', 'client_id' => 'Iv1', 'client_secret' => 'x',
        'private_key' => base64_encode($pem), 'api_url' => 'https://api.github.com', 'web_url' => 'https://github.com',
    ]);

    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'ghs_test'], 201),
        'api.github.com/repos/acme/shop/pulls/7/reviews/*' => Http::response([]),
    ]);
});

test('an approval on Pilot\'s pull request flags the task as ready to merge without asking the agent', function () {
    [$user, $project] = attentionTeam();
    $task = attentionPullRequest($project, $user);

    attentionReview('chris', 'approved')->assertNoContent();

    $task->refresh();
    expect($task->reviewState())->toBe(Task::REVIEW_APPROVED)
        ->and($task->reviewers(Task::REVIEW_APPROVED))->toBe(['chris'])
        ->and($task->status)->toBe(Task::STATUS_PR_OPEN)
        ->and($task->messages()->count())->toBe(0)
        ->and(AuditEvent::where('action', 'task.pull_request_review')->sole()->metadata)->toMatchArray(['pull_request' => 7, 'reviewer' => 'chris', 'state' => 'approved']);

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))
        ->assertSee('Approved, ready to merge')
        ->assertSee('#7, approved by @chris. Merge it on GitHub', false)
        ->assertSee('Waiting on you');

    // Pilot never merges: nothing but reads went to GitHub.
    Http::assertNotSent(fn ($r) => $r->method() !== 'GET' && ! str_contains($r->url(), 'access_tokens'));
});

test('requested changes outweigh approvals, and a dismissed review is forgotten', function () {
    [$user, $project] = attentionTeam();
    $task = attentionPullRequest($project, $user);

    attentionReview('chris', 'approved');
    attentionReview('alex', 'changes_requested');

    expect($task->fresh()->reviewState())->toBe(Task::REVIEW_CHANGES_REQUESTED)
        ->and($task->fresh()->statusLabel())->toBe('Changes requested');

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertSee('#7, @alex asked for changes on GitHub', false);

    attentionReview('alex', 'dismissed', ['action' => 'dismissed']);

    expect($task->fresh()->reviewState())->toBe(Task::REVIEW_APPROVED);

    // A plain comment review doesn't change where someone stands.
    attentionReview('chris', 'commented');

    expect($task->fresh()->reviewers(Task::REVIEW_APPROVED))->toBe(['chris']);
});

test('a new commit from Pilot sets approvals aside but keeps requested changes', function () {
    [$user, $project] = attentionTeam();
    $task = attentionPullRequest($project, $user, extra: ['pull_request_reviews' => [
        'chris' => ['state' => 'approved', 'at' => '2026-12-13T20:00:00Z'],
        'alex' => ['state' => 'changes_requested', 'at' => '2026-12-13T20:01:00Z'],
    ]]);

    $task->setApprovalsAside();

    expect($task->fresh()->reviewers(Task::REVIEW_APPROVED))->toBe([])
        ->and($task->fresh()->reviewers(Task::REVIEW_CHANGES_REQUESTED))->toBe(['alex']);
});

test('reviews from outsiders and on other teams\' repositories leave the task alone', function () {
    [$user, $project] = attentionTeam();
    $task = attentionPullRequest($project, $user);

    // Another team's task with the same pull request number on a different repository.
    [$other, $otherProject] = attentionTeam(repositoryId: 777);
    $theirs = attentionPullRequest($otherProject, $other, 'Their docs');

    attentionReview('drive-by', 'approved', ['review' => ['author_association' => 'NONE']]);
    attentionReview('chris', 'approved', ['repository' => ['id' => 777]]);

    expect($task->fresh()->reviewState())->toBeNull()
        ->and($theirs->fresh()->reviewState())->toBe(Task::REVIEW_APPROVED);
});

test('the sidebar puts tasks that need me first, says why, and counts them on the bell', function () {
    [$user, $project] = attentionTeam(OrganisationRole::Owner);
    attentionTask($project, $user, 'Speed up search', Task::STATUS_IMPLEMENTING);
    attentionPullRequest($project, $user, 'Gift wrap', ['pull_request_reviews' => ['chris' => ['state' => 'approved', 'at' => null]]]);
    attentionReply(attentionTask($project, $user, 'Fix the basket', Task::STATUS_PLANNING));
    $planned = attentionTask($project, $user, 'Add VAT', Task::STATUS_PLAN_READY);
    attentionTask($project, $user, 'Old work', Task::STATUS_MERGED);
    attentionPullRequest($project, $user, 'Tidy footer', ['pull_request_number' => 8]);

    $html = $this->actingAs($user)->get(route('projects.tasks.show', [$project, $planned]))
        ->assertSeeInOrder(['data-task-group="you"', 'Add VAT', 'Plan to review', 'data-task-group="pilot"'], false)
        ->assertSeeInOrder(['data-task-group="you"', 'Fix the basket', 'Reply from Pilot to read', 'data-task-group="pilot"'], false)
        ->assertSeeInOrder(['data-task-group="you"', 'Gift wrap', 'Approved, ready to merge', 'data-task-group="pilot"'], false)
        ->assertSeeInOrder(['Pilot is working', 'Speed up search', 'Writing the change', 'With someone else', 'Tidy footer', 'In review, #8'])
        ->assertSee('aria-label="3 tasks need you"', false)
        ->assertDontSee('Old work')
        ->getContent();

    // The sidebar stays calm: a violet dot for work in progress, an amber one for what needs a person, and no motion.
    expect($html)->toMatch('/data-task-status="implementing"[^>]*>(\s*<span[^>]*aria-hidden="true"><\/span>)?\s*<span[^>]*bg-accent/')
        ->and($html)->toMatch('/data-task-status="plan_ready"[^>]*>(\s*<span[^>]*aria-hidden="true"><\/span>)?\s*<span[^>]*bg-warning/')
        ->and($html)->not->toContain('animate-ping');
});

test('people who can\'t approve plans aren\'t told a plan needs them', function () {
    [$owner, $project] = attentionTeam(OrganisationRole::Owner);
    $viewer = User::factory()->create();
    $project->organisation->members()->attach($viewer->id, ['role' => OrganisationRole::Viewer]);
    attentionTask($project, $owner, 'Add VAT', Task::STATUS_PLAN_READY);

    $this->actingAs($viewer)->get(route('tasks.index', ['scope' => 'all']))
        ->assertSee('Plan to review')
        ->assertDontSee('data-needs-you-count', false)
        ->assertDontSee('data-task-group="you"', false);

    $this->actingAs($viewer)->get(route('dashboard'))
        ->assertSee('Nothing needs you right now.')
        ->assertSeeInOrder(['With someone else', 'Add VAT', 'Plan to review']);
});

test('the Overview lists everything that needs me and groups the rest', function () {
    [$user, $project] = attentionTeam(OrganisationRole::Owner);
    attentionReply(attentionTask($project, $user, 'Fix the basket', Task::STATUS_PLANNING));
    attentionTask($project, $user, 'Add VAT', Task::STATUS_APPROVED);
    attentionPullRequest($project, $user, 'Gift wrap', ['pull_request_reviews' => ['chris' => ['state' => 'approved', 'at' => null]]]);
    attentionTask($project, $user, 'Speed up search', Task::STATUS_IMPLEMENTING);
    attentionPullRequest($project, $user, 'Tidy footer', ['pull_request_number' => 8]);

    $this->actingAs($user)->get(route('dashboard'))
        ->assertOk()
        ->assertSeeInOrder(['data-needs-you-total', 'Reply from Pilot to read', 'Pilot is working'])
        ->assertSee('Build failed, try again')
        ->assertSee('Approved, ready to merge')
        ->assertSeeInOrder(['Pilot is working', 'Speed up search', 'With someone else', 'Tidy footer']);
});

test('another team\'s tasks never show in my sidebar or Overview', function () {
    [$user, $project] = attentionTeam(OrganisationRole::Owner);
    attentionTask($project, $user, 'Mine', Task::STATUS_IMPLEMENTING);
    [$other, $otherProject] = attentionTeam(OrganisationRole::Owner, 777);
    attentionPullRequest($otherProject, $other, 'Their approved change', ['pull_request_reviews' => ['x' => ['state' => 'approved', 'at' => null]]]);
    attentionTask($otherProject, $other, 'Their plan', Task::STATUS_PLAN_READY);

    $this->actingAs($user)->get(route('dashboard'))->assertSee('Mine')->assertDontSee('Their approved change')->assertDontSee('Their plan');
    $this->actingAs($user)->get(route('dashboard'))->assertDontSee('Their plan')->assertDontSee('data-needs-you-count', false);
});

test('the person who picked a task up is emailed once it has been waiting on them for a while', function () {
    Notification::fake();
    [$user, $project] = attentionTeam();
    $task = attentionTask($project, $user, 'Fix the basket', Task::STATUS_PLANNING);
    attentionReply($task);
    $emails = app(AttentionEmails::class);

    // The first run only notices; nothing is sent while the person may be on the page.
    expect($emails->run())->toBe(0);
    $this->travel(AttentionEmails::DELAY_MINUTES - 1)->minutes();
    expect($emails->run())->toBe(0);

    $this->travel(2)->minutes();
    expect($emails->run())->toBe(1)->and($emails->run())->toBe(0);

    Notification::assertSentToTimes($user, TaskNeedsYouNotification::class, 1);
    Notification::assertSentTo($user, TaskNeedsYouNotification::class, function ($notification) use ($user, $project, $task) {
        $mail = $notification->toMail($user);

        return $mail->subject === 'Reply from Pilot to read: Fix the basket'
            && $mail->actionUrl === route('projects.tasks.show', [$project, $task]);
    });

    // A new question is a new thing to look at.
    $task->messages()->create(['role' => TaskMessage::ROLE_USER, 'status' => TaskMessage::STATUS_COMPLETE, 'body' => 'The mini basket']);
    attentionReply($task);
    $emails->run();
    $this->travel(AttentionEmails::DELAY_MINUTES + 1)->minutes();
    $emails->run();

    Notification::assertSentToTimes($user, TaskNeedsYouNotification::class, 2);
});

test('no email when it was dealt with in time, turned off, an approved pull request or someone else\'s team', function () {
    Notification::fake();
    [$user, $project] = attentionTeam();
    $dealtWith = attentionTask($project, $user, 'Dealt with', Task::STATUS_PLAN_READY);
    attentionPullRequest($project, $user, 'Approved', ['pull_request_reviews' => ['chris' => ['state' => 'approved', 'at' => null]]]);
    $quiet = User::factory()->create(['email_when_needed' => false]);
    $project->organisation->members()->attach($quiet->id, ['role' => OrganisationRole::Developer]);
    attentionTask($project, $quiet, 'Quiet', Task::STATUS_PLAN_READY);
    $leaver = User::factory()->create();
    attentionTask($project, $leaver, 'Left the team', Task::STATUS_PLAN_READY);
    $emails = app(AttentionEmails::class);

    $emails->run();
    $dealtWith->update(['status' => Task::STATUS_IMPLEMENTING]);
    $this->travel(AttentionEmails::DELAY_MINUTES + 1)->minutes();
    $emails->run();
    $this->travel(AttentionEmails::DELAY_MINUTES + 1)->minutes();
    $emails->run();

    Notification::assertNothingSent();
});

test('work that was already waiting a day when Pilot first looks isn\'t emailed', function () {
    Notification::fake();
    [$user, $project] = attentionTeam();
    $task = attentionTask($project, $user, 'Old plan', Task::STATUS_PLAN_READY);
    Task::whereKey($task->id)->toBase()->update(['updated_at' => now()->subDays(3)]);
    $emails = app(AttentionEmails::class);

    $emails->run();
    $this->travel(AttentionEmails::DELAY_MINUTES + 1)->minutes();
    $emails->run();

    Notification::assertNothingSent();
    // Noticing doesn't count as an update people would see.
    expect($task->fresh()->updated_at->lt(now()->subDays(2)))->toBeTrue();
});

test('people choose each kind of email from their settings', function () {
    [$user] = attentionTeam();

    $this->actingAs($user)->get(route('settings.notifications'))->assertOk()
        ->assertSee('Tasks that need me')->assertSee('Review requests')->assertSee('Testing requests')->assertSee('Failures on my tasks');

    $this->actingAs($user)->put(route('settings.notifications.update'))->assertRedirect()->assertSessionHas('status', 'Notification settings saved.');
    expect($user->fresh()->only(User::EMAIL_PREFERENCES))->each->toBeFalse();

    $this->actingAs($user)->put(route('settings.notifications.update'), ['email_when_needed' => '1', 'email_failures' => '1'])->assertSessionHas('status', 'Notification settings saved.');
    expect($user->fresh()->only(User::EMAIL_PREFERENCES))->toBe(['email_when_needed' => true, 'email_review_requests' => false, 'email_testing_requests' => false, 'email_failures' => true]);
});

/** Runs the attention emails twice, far enough apart for anything still waiting to be sent. */
function attentionEmailsAfterDelay(): void
{
    $emails = app(AttentionEmails::class);
    $emails->run();
    test()->travel(AttentionEmails::DELAY_MINUTES + 1)->minutes();
    $emails->run();
}

test('a failure is emailed only to whoever picked the task up, and only under failures', function () {
    Notification::fake();
    [$owner, $project] = attentionTeam();
    $helper = User::factory()->create();
    $project->organisation->members()->attach($helper->id, ['role' => OrganisationRole::Developer]);
    $failed = attentionTask($project, $owner, 'Build broke', Task::STATUS_APPROVED);
    $failed->collaborators()->attach($helper->id, ['added_by' => $owner->id]);

    $quiet = User::factory()->create(['email_failures' => false]);
    $project->organisation->members()->attach($quiet->id, ['role' => OrganisationRole::Developer]);
    attentionTask($project, $quiet, 'Also broke', Task::STATUS_APPROVED);

    attentionEmailsAfterDelay();

    Notification::assertSentToTimes($owner, TaskNeedsYouNotification::class, 1);
    Notification::assertNotSentTo($helper, TaskNeedsYouNotification::class);
    // email_when_needed is still on for them: a failure only follows the failures switch.
    Notification::assertNotSentTo($quiet, TaskNeedsYouNotification::class);
});

test('a build someone stopped says so, isn\'t called a failure anywhere, and nobody is emailed about it', function () {
    Notification::fake();
    [$user, $project] = attentionTeam(OrganisationRole::Owner);
    $task = attentionTask($project, $user, 'Add VAT', Task::STATUS_IMPLEMENTING);
    $task->plans()->create(['version' => 1, 'body' => 'Plan', 'status' => TaskPlan::STATUS_APPROVED, 'decided_by' => $user->id, 'decided_at' => now()->subMinute()]);
    attentionReply($task, TaskMessage::STATUS_PENDING);

    $this->actingAs($user)->post(route('projects.tasks.stop', [$project, $task]))->assertRedirect();

    $this->get(route('dashboard'))->assertSee('Stopped, try again')->assertDontSee('Build failed');
    $this->get(route('projects.tasks.show', [$project, $task]))
        ->assertSee('Building stopped')
        ->assertSee('Stopped by Sam')
        ->assertSee(route('projects.tasks.retry', [$project, $task]), false)
        ->assertDontSee('Build failed')->assertDontSee('Building failed')->assertDontSee('Step failed');

    attentionEmailsAfterDelay();
    Notification::assertNothingSent();
});

test('checks still failing after Pilot\'s automatic fixes count as a failure on the owner\'s task', function () {
    Notification::fake();
    [$owner, $project] = attentionTeam();
    attentionPullRequest($project, $owner, 'Red checks', ['status' => Task::STATUS_PLAN_READY, 'checks_state' => Task::CHECKS_FAILING]);
    $muted = User::factory()->create(['email_failures' => false]);
    $project->organisation->members()->attach($muted->id, ['role' => OrganisationRole::Developer]);
    attentionPullRequest($project, $muted, 'Muted', ['status' => Task::STATUS_PLAN_READY, 'checks_state' => Task::CHECKS_FAILING, 'pull_request_number' => 8]);

    attentionEmailsAfterDelay();

    Notification::assertSentToTimes($owner, TaskNeedsYouNotification::class, 1);
    Notification::assertNotSentTo($muted, TaskNeedsYouNotification::class);
});

test('a plan with a reviewer, or a task with a tester, isn\'t emailed again: they were asked directly', function () {
    Notification::fake();
    [$owner, $project] = attentionTeam();
    $reviewer = User::factory()->create();
    $project->organisation->members()->attach($reviewer->id, ['role' => OrganisationRole::Developer, 'approves_plans' => true]);
    $reviewed = attentionTask($project, $owner, 'With a reviewer', Task::STATUS_PLAN_READY, ['plan_reviewer_id' => $reviewer->id]);
    $reviewed->collaborators()->attach($reviewer->id, ['added_by' => $owner->id]);
    $tested = attentionPullRequest($project, $owner, 'With a tester', ['tester_id' => $reviewer->id]);
    $tested->collaborators()->attach($reviewer->id, ['added_by' => $owner->id]);

    attentionEmailsAfterDelay();

    Notification::assertNothingSent();
});

test('tickets planned ahead but not yet picked up never need anyone or send email', function () {
    Notification::fake();
    [$user, $project] = attentionTeam(OrganisationRole::Owner);
    attentionTask($project, $user, 'Planned overnight', Task::STATUS_PLAN_READY, ['planned_ahead_at' => now()]);

    $this->actingAs($user)->get(route('dashboard'))->assertDontSee('data-needs-you-count', false);
    $this->actingAs($user)->get(route('dashboard'))->assertSee('Nothing needs you and no tasks are open.');

    app(AttentionEmails::class)->run();
    $this->travel(AttentionEmails::DELAY_MINUTES + 1)->minutes();
    app(AttentionEmails::class)->run();

    Notification::assertNothingSent();
});

test('people added to a task see it under Needs you and are emailed too, but not once they leave the team', function () {
    Notification::fake();
    [$owner, $project] = attentionTeam();
    $client = User::factory()->create();
    $project->organisation->members()->attach($client->id, ['role' => OrganisationRole::Reviewer]);
    $leaver = User::factory()->create();
    $task = attentionTask($project, $owner, 'Fix the basket', Task::STATUS_PLANNING);
    $task->collaborators()->attach([$client->id => ['added_by' => $owner->id], $leaver->id => ['added_by' => $owner->id]]);
    attentionReply($task);

    // A reviewer can't chat on tasks they weren't added to, so only the shared one needs them.
    $other = attentionTask($project, $owner, 'Not shared', Task::STATUS_PLANNING);
    attentionReply($other);

    $this->actingAs($client)->get(route('projects.tasks.show', [$project, $other, 'scope' => 'all']))
        ->assertSee('aria-label="1 task needs you"', false)
        ->assertSeeInOrder(['data-task-group="you"', 'Fix the basket', 'Reply from Pilot to read', 'data-task-group="others"', 'Not shared'], false)
        ->assertSee('data-shared-task', false);

    $emails = app(AttentionEmails::class);
    $emails->run();
    $this->travel(AttentionEmails::DELAY_MINUTES + 1)->minutes();
    $emails->run();

    Notification::assertSentTo([$owner, $client], TaskNeedsYouNotification::class, fn ($n) => $n->task->is($task));
    Notification::assertSentToTimes($client, TaskNeedsYouNotification::class, 1);
    Notification::assertNotSentTo($leaver, TaskNeedsYouNotification::class);
});

test('owners and admins nobody ticked as approvers are still told a plan needs them, and emailed when on the task', function () {
    Notification::fake();
    [$owner, $project] = attentionTeam(OrganisationRole::Owner);
    $admin = User::factory()->create();
    $otherOwner = User::factory()->create();
    $project->organisation->members()->attach($admin->id, ['role' => OrganisationRole::Admin, 'approves_plans' => false]);
    $project->organisation->members()->attach($otherOwner->id, ['role' => OrganisationRole::Owner, 'approves_plans' => false]);
    $task = attentionTask($project, $owner, 'Add VAT', Task::STATUS_PLAN_READY);
    $task->collaborators()->attach($admin->id, ['added_by' => $owner->id]);

    foreach ([$owner, $admin, $otherOwner] as $person) {
        $this->actingAs($person)->get(route('dashboard'))->assertSee('aria-label="1 task needs you"', false);
    }

    $emails = app(AttentionEmails::class);
    $emails->run();
    $this->travel(AttentionEmails::DELAY_MINUTES + 1)->minutes();
    $emails->run();

    // Emails go to the people on the task, the same as for chosen approvers.
    Notification::assertSentTo([$owner, $admin], TaskNeedsYouNotification::class, fn ($n) => $n->task->is($task));
    Notification::assertNotSentTo($otherOwner, TaskNeedsYouNotification::class);
});
