<?php

use App\Enums\OrganisationRole;
use App\Jobs\ImplementApprovedPlan;
use App\Jobs\MoveJiraTicket;
use App\Models\AuditEvent;
use App\Models\JiraProjectLink;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\TicketSuggestion;
use App\Models\User;
use App\Services\Jira\JiraFollowThrough;
use App\Services\Workflows\WorkflowSettings;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;

const SUGGEST_API = 'api.atlassian.com/ex/jira/cloud-1/rest/api/3';

/** A team on the default workflow (ticket updates are suggested) with a task picked up from SHOP-12. */
function suggestTeam(array $link = ['status_moves' => ['picked_up' => '10002']], string $name = 'acme/shop'): array
{
    $user = User::factory()->create(['name' => 'Sam Picker']);
    $organisation = Organisation::factory()->create(['jira_cloud_id' => 'cloud-1', 'jira_site_url' => 'https://acme.atlassian.net', 'jira_site_name' => 'Acme']);
    $organisation->members()->attach($user->id, ['role' => OrganisationRole::Developer]);
    $organisation->jiraConnections()->create(['user_id' => $user->id, 'access_token' => 'at-live', 'refresh_token' => 'rt-1', 'expires_at' => now()->addHour()]);
    $project = Project::factory()->for($organisation)->create();
    $repository = ProjectRepository::factory()->for($project)->create(['full_name' => $name]);
    $project->jiraLinks()->create(['jira_project_key' => 'SHOP', 'purpose' => JiraProjectLink::PURPOSE_WORK, ...$link]);
    $task = Task::factory()->for($project)->create([
        'project_repository_id' => $repository->id, 'created_by' => $user->id, 'title' => 'Fix VAT', 'status' => Task::STATUS_PLANNING,
        'source' => Task::SOURCE_JIRA, 'external_id' => 'SHOP-12', 'external_url' => 'https://acme.atlassian.net/browse/SHOP-12',
    ]);

    return [$user, $organisation, $project, $task];
}

function suggestFakeJira(string $current = '10001'): void
{
    Http::fake([
        SUGGEST_API.'/issue/SHOP-12/transitions' => fn (Request $request) => $request->method() === 'GET'
            ? Http::response(['transitions' => [
                ['id' => 't2', 'name' => 'Start', 'to' => ['id' => '10002', 'name' => 'In progress']],
                ['id' => 't3', 'name' => 'Block', 'to' => ['id' => '10009', 'name' => 'Blocked']],
            ]])
            : Http::response(null, 204),
        SUGGEST_API.'/issue/SHOP-12/comment' => Http::response(['id' => '777'], 201),
        SUGGEST_API.'/issue/SHOP-12*' => Http::response(['key' => 'SHOP-12', 'fields' => ['status' => ['id' => $current, 'name' => 'To do']]]),
    ]);
}

function suggestMovesSent(): array
{
    return Http::recorded(fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/transitions'))
        ->map(fn ($pair) => $pair[0]->data()['transition']['id'])->values()->all();
}

test('reaching a stage suggests the ticket update instead of sending it', function () {
    [$sam, , $project, $task] = suggestTeam();
    Bus::fake([MoveJiraTicket::class]);
    Http::fake();

    app(JiraFollowThrough::class)->reached($task, JiraProjectLink::STAGE_PICKED_UP);

    Bus::assertNotDispatched(MoveJiraTicket::class);
    Http::assertNothingSent();
    $suggestion = $task->ticketSuggestions()->sole();
    expect($suggestion->isPending())->toBeTrue()
        ->and($suggestion->target)->toBe('10002')
        ->and(AuditEvent::query()->where('action', 'ticket.update_suggested')->sole()->metadata)->toMatchArray(['key' => 'SHOP-12', 'stage' => 'picked_up']);

    // Pilot's own state carries on; the ticket is a separate matter the page puts to a person.
    config()->set('services.github.app_id', null);
    $this->actingAs($sam)->get(route('projects.tasks.show', [$project, $task]))->assertOk()
        ->assertSee('data-ticket-suggestion="'.$suggestion->id.'"', false)
        ->assertSee('Update SHOP-12 in Jira?')
        ->assertSee('Nothing changes in Jira until you accept')
        ->assertSeeInOrder(['Accept', 'Change', 'Leave it as it is']);
    expect($task->refresh()->status)->toBe(Task::STATUS_PLANNING);
});

test('a stage reached twice keeps one open suggestion, and nothing is suggested when the Jira project asks for nothing', function () {
    [, , , $task] = suggestTeam();

    app(JiraFollowThrough::class)->reached($task, JiraProjectLink::STAGE_PICKED_UP);
    app(JiraFollowThrough::class)->reached($task, JiraProjectLink::STAGE_PICKED_UP);
    // No comment or move is chosen for this stage.
    app(JiraFollowThrough::class)->reached($task, JiraProjectLink::STAGE_PR_OPENED);

    expect($task->ticketSuggestions()->where('status', TicketSuggestion::STATUS_PENDING)->count())->toBe(1)
        ->and($task->ticketSuggestions()->where('status', TicketSuggestion::STATUS_REPLACED)->count())->toBe(1);
});

test('accepting sends the update as before and records who accepted', function () {
    [$sam, , $project, $task] = suggestTeam();
    app(JiraFollowThrough::class)->reached($task, JiraProjectLink::STAGE_PICKED_UP);
    $suggestion = $task->ticketSuggestions()->sole();
    suggestFakeJira();

    $this->actingAs($sam)->post(route('projects.tasks.ticket-suggestions.accept', [$project, $task, $suggestion]))
        ->assertRedirect(route('projects.tasks.show', [$project, $task]));

    expect(suggestMovesSent())->toBe(['t2'])
        ->and($suggestion->refresh()->status)->toBe(TicketSuggestion::STATUS_ACCEPTED)
        ->and($suggestion->decided_by)->toBe($sam->id)
        ->and(AuditEvent::query()->where('action', 'ticket.suggestion_accepted')->sole()->metadata)->toMatchArray(['suggested' => '10002', 'sent' => '10002', 'changed' => false])
        ->and(AuditEvent::query()->where('action', 'jira.status_moved')->exists())->toBeTrue();

    // Answered once: a second press, or a stale tab, sends nothing more.
    $this->post(route('projects.tasks.ticket-suggestions.accept', [$project, $task, $suggestion]))
        ->assertRedirect(route('projects.tasks.show', [$project, $task]))->assertSessionHas('status', fn ($s) => str_contains($s, 'already been answered'));
    $this->get(route('projects.tasks.ticket-suggestions.edit', [$project, $task, $suggestion]))
        ->assertRedirect(route('projects.tasks.show', [$project, $task]));
    expect(suggestMovesSent())->toBe(['t2']);
});

test('a suggestion can be changed to another status Jira offers, or to leave the status alone', function () {
    [$sam, , $project, $task] = suggestTeam(['status_moves' => ['picked_up' => '10002']]);
    $follow = app(JiraFollowThrough::class);
    $follow->reached($task, JiraProjectLink::STAGE_PICKED_UP);
    $suggestion = $task->ticketSuggestions()->sole();
    suggestFakeJira();

    $this->actingAs($sam)->get(route('projects.tasks.ticket-suggestions.edit', [$project, $task, $suggestion]))->assertOk()
        ->assertSeeInOrder(['In progress', '(suggested)', 'Blocked', 'Leave the status as it is']);

    $this->post(route('projects.tasks.ticket-suggestions.accept', [$project, $task, $suggestion]), ['target' => '10009'])->assertRedirect();
    expect(suggestMovesSent())->toBe(['t3'])
        ->and($suggestion->refresh()->sent_target)->toBe('10009')
        ->and(AuditEvent::query()->where('action', 'ticket.suggestion_accepted')->sole()->metadata)->toMatchArray(['sent' => '10009', 'changed' => true]);

    // Leaving the status alone sends no move at all.
    $follow->reached($task, JiraProjectLink::STAGE_PICKED_UP);
    $second = $task->ticketSuggestions()->where('status', TicketSuggestion::STATUS_PENDING)->sole();
    $this->post(route('projects.tasks.ticket-suggestions.accept', [$project, $task, $second]), ['target' => ''])->assertRedirect();
    expect(suggestMovesSent())->toBe(['t3']);

    $follow->reached($task, JiraProjectLink::STAGE_PICKED_UP);
    $third = $task->ticketSuggestions()->where('status', TicketSuggestion::STATUS_PENDING)->sole();
    $this->post(route('projects.tasks.ticket-suggestions.accept', [$project, $task, $third]), ['target' => 'Done; DROP'])->assertSessionHasErrors('target');
});

test('declining leaves the ticket alone and is audited', function () {
    [$sam, , $project, $task] = suggestTeam();
    app(JiraFollowThrough::class)->reached($task, JiraProjectLink::STAGE_PICKED_UP);
    $suggestion = $task->ticketSuggestions()->sole();
    Http::fake();

    $this->actingAs($sam)->post(route('projects.tasks.ticket-suggestions.decline', [$project, $task, $suggestion]))->assertRedirect();

    Http::assertNothingSent();
    expect($suggestion->refresh()->status)->toBe(TicketSuggestion::STATUS_DECLINED)
        ->and(AuditEvent::query()->where('action', 'ticket.suggestion_declined')->sole()->actor_id)->toBe($sam->id);
    config()->set('services.github.app_id', null);
    $this->get(route('projects.tasks.show', [$project, $task]))->assertDontSee('data-ticket-suggestion=', false);
});

test('only people who can start tasks in the team answer a suggestion, and never another team\'s', function () {
    [$sam, $organisation, $project, $task] = suggestTeam();
    app(JiraFollowThrough::class)->reached($task, JiraProjectLink::STAGE_PICKED_UP);
    $suggestion = $task->ticketSuggestions()->sole();
    Http::fake();

    $viewer = User::factory()->create();
    $organisation->members()->attach($viewer->id, ['role' => OrganisationRole::Viewer]);
    $this->actingAs($viewer)->post(route('projects.tasks.ticket-suggestions.accept', [$project, $task, $suggestion]))->assertForbidden();
    config()->set('services.github.app_id', null);
    $this->get(route('projects.tasks.show', [$project, $task]))->assertOk()
        ->assertSee('Update SHOP-12 in Jira?')->assertDontSee('data-suggestion-accept', false);

    // Someone from another team gets nothing, by their own URL or by borrowing this team's.
    [$rival, , $theirProject, $theirTask] = suggestTeam(name: 'rival/secret');
    foreach (['accept', 'decline'] as $action) {
        $this->actingAs($rival)->post(route("projects.tasks.ticket-suggestions.{$action}", [$project, $task, $suggestion]))->assertNotFound();
        $this->post(route("projects.tasks.ticket-suggestions.{$action}", [$theirProject, $theirTask, $suggestion]))->assertNotFound();
    }
    $this->get(route('projects.tasks.ticket-suggestions.edit', [$theirProject, $theirTask, $suggestion]))->assertNotFound();

    expect($suggestion->refresh()->isPending())->toBeTrue();
    // Opening the task reads the ticket; nothing is changed in Jira.
    Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET');
});

test('a workflow set to automatic, as those saved before suggestions are, sends comments straight away but still only suggests moves', function () {
    [$sam, , , $task] = suggestTeam(['status_moves' => ['picked_up' => '10002'], 'comment_on_pull_request' => true]);
    $task->update(['pull_request_url' => 'https://github.com/acme/shop/pull/7']);
    changeWorkflow($task->repository, $sam, ['tickets' => ['updates' => 'automatic']]);
    Bus::fake([MoveJiraTicket::class]);

    app(JiraFollowThrough::class)->finishing();
    app(JiraFollowThrough::class)->reached($task, JiraProjectLink::STAGE_PICKED_UP);

    Bus::assertNotDispatched(MoveJiraTicket::class);
    app(JiraFollowThrough::class)->reached($task, JiraProjectLink::STAGE_PR_OPENED);

    Bus::assertDispatched(MoveJiraTicket::class, fn (MoveJiraTicket $job) => $job->stage === JiraProjectLink::STAGE_PR_OPENED);
    expect($task->ticketSuggestions()->sole()->target)->toBe('10002')
        ->and(WorkflowSettings::fromArray(['uat' => ['enabled' => true]])->ticketUpdates)->toBe('automatic')
        ->and((new WorkflowSettings)->ticketUpdates)->toBe('suggest');
});

test('a move the ticket has already made, or gone past, is no longer suggested, and one still to make names its status', function () {
    [$sam, , $project, $task] = suggestTeam(['status_moves' => ['picked_up' => '10002', 'uat' => '10003']]);
    config()->set('services.github.app_id', null);
    $statuses = Http::response([['statuses' => [['id' => '10002', 'name' => 'In progress'], ['id' => '10003', 'name' => 'UAT']]]]);
    $ticketIn = fn (string $id, string $name) => Http::response(['key' => 'SHOP-12', 'fields' => ['status' => ['id' => $id, 'name' => $name]]]);
    Http::fake([
        SUGGEST_API.'/project/SHOP/statuses' => $statuses,
        SUGGEST_API.'/issue/SHOP-12*' => Http::sequence()->pushResponse($ticketIn('10001', 'To do'))->pushResponse($ticketIn('10003', 'UAT')),
    ]);
    app(JiraFollowThrough::class)->reached($task, JiraProjectLink::STAGE_PICKED_UP);
    $page = route('projects.tasks.show', [$project, $task]);

    $this->actingAs($sam)->get($page)->assertSee('Move SHOP-12 to In progress');

    // Someone moves it by hand, past the stage this was for.
    $this->travel(3)->minutes();
    $this->get($page)->assertDontSee('data-ticket-suggestion', false);
    expect($task->ticketSuggestions()->sole()->status)->toBe(TicketSuggestion::STATUS_REPLACED);
});

test('a ticket that is finished, or already in review, isn\'t offered a move back to the start', function (string $category, string $name) {
    [$sam, , $project, $task] = suggestTeam(['status_moves' => ['picked_up' => '10002']]);
    config()->set('services.github.app_id', null);
    $task->update(['pull_request_url' => 'https://github.com/acme/shop/pull/9', 'pull_request_number' => 9]);
    Http::fake([SUGGEST_API.'/issue/SHOP-12*' => Http::response(['key' => 'SHOP-12', 'fields' => ['status' => ['id' => '10009', 'name' => $name, 'statusCategory' => ['key' => $category]]]])]);
    app(JiraFollowThrough::class)->reached($task, JiraProjectLink::STAGE_PICKED_UP);

    $this->actingAs($sam)->get(route('projects.tasks.show', [$project, $task]))->assertOk()->assertDontSee('data-ticket-suggestion=', false);

    expect($task->ticketSuggestions()->sole()->status)->toBe(TicketSuggestion::STATUS_REPLACED);
})->with(['finished' => ['done', 'Done'], 'in review' => ['indeterminate', 'In Review']]);

test('approving a plan posts it without a second go-ahead, in a workflow that suggests other updates', function () {
    [$sam, $organisation, $project, $task] = suggestTeam(['comment_on_plan_approved' => true, 'comment_on_pull_request' => true]);
    $organisation->members()->updateExistingPivot($sam->id, ['approves_plans' => true]);
    $plan = $task->plans()->create(['version' => 1, 'body' => 'Change the VAT rate.']);
    $task->update(['status' => Task::STATUS_PLAN_READY]);
    $old = $task->ticketSuggestions()->create(['stage' => JiraProjectLink::STAGE_PLAN_APPROVED, 'comments' => true]);
    Bus::fake([ImplementApprovedPlan::class]);
    suggestFakeJira();

    $this->actingAs($sam)->post(route('projects.tasks.plans.approve', [$project, $task, $plan]))->assertRedirect();

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/issue/SHOP-12/comment'));
    expect(AuditEvent::query()->where('action', 'jira.plan_commented')->sole()->metadata)->toMatchArray(['key' => 'SHOP-12', 'version' => 1])
        ->and($old->refresh()->status)->toBe(TicketSuggestion::STATUS_REPLACED);

    // The pull request link still waits for a person.
    $task->update(['pull_request_number' => 7, 'pull_request_url' => 'https://github.com/acme/shop/pull/7']);
    app(JiraFollowThrough::class)->reached($task, JiraProjectLink::STAGE_PR_OPENED);
    Http::assertSentCount(1);
    expect($task->ticketSuggestions()->where('status', TicketSuggestion::STATUS_PENDING)->sole()->stage)->toBe(JiraProjectLink::STAGE_PR_OPENED);
});

test('accepting an old suggestion never puts a ticket back, unless the person picks the status themselves', function (array $task, string $category) {
    [$sam, , $project, $picked] = suggestTeam();
    app(JiraFollowThrough::class)->reached($picked, JiraProjectLink::STAGE_PICKED_UP);
    $suggestion = $picked->ticketSuggestions()->sole();
    $picked->update($task);
    Http::fake([
        SUGGEST_API.'/issue/SHOP-12/transitions' => fn (Request $request) => Http::response($request->method() === 'GET' ? ['transitions' => [['id' => 't2', 'name' => 'Back', 'to' => ['id' => '10002', 'name' => 'In progress']]]] : null),
        SUGGEST_API.'/issue/SHOP-12*' => Http::response(['fields' => ['status' => ['id' => '10007', 'name' => 'Elsewhere', 'statusCategory' => ['key' => $category]]]]),
    ]);
    $accept = fn (array $data = []) => $this->actingAs($sam)->post(route('projects.tasks.ticket-suggestions.accept', [$project, $picked, $suggestion]), $data);

    $accept();
    expect(suggestMovesSent())->toBe([]);

    $suggestion->fresh()->update(['status' => TicketSuggestion::STATUS_PENDING]);
    $accept(['target' => '10002']);
    expect(suggestMovesSent())->toBe(['t2']);
})->with([
    'the ticket is done' => [[], 'done'],
    'in progress with a pull request' => [['pull_request_url' => 'https://github.com/acme/shop/pull/7'], 'indeterminate'],
    'the task is merged' => [['merged_at' => '2026-12-23 10:00:00'], 'new'],
    'the task is archived' => [['archived_at' => '2026-12-23 10:00:00'], 'new'],
]);
