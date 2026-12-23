<?php

use App\Enums\OrganisationRole;
use App\Models\AuditEvent;
use App\Models\JiraAppInstallation;
use App\Models\JiraDelivery;
use App\Models\JiraProjectLink;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\TaskPlan;
use App\Models\User;
use App\Services\Jira\JiraDeliveries;
use App\Services\Jira\JiraFollowThrough;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

const DELIVERY_API = 'api.atlassian.com/ex/jira/cloud-1/rest/api/3';

/** A SHOP-12 task with plan v1 approved and plan comments on, sent as its creator or as the Pilot app. */
function deliveryTask(bool $app = false, array $link = []): array
{
    $user = User::factory()->create(['name' => 'Sam Picker']);
    $organisation = Organisation::factory()->create(['jira_cloud_id' => 'cloud-1', 'jira_site_url' => 'https://acme.atlassian.net', 'jira_site_name' => 'Acme']);
    $organisation->members()->attach($user->id, ['role' => OrganisationRole::Owner]);

    if ($app) {
        $organisation->update(['jira_app_enabled_by' => $user->id, 'jira_app_enabled_at' => now()]);
        JiraAppInstallation::create(['cloud_id' => 'cloud-1', 'installation_id' => 'inst-1', 'system_token' => 'app-token', 'token_expires_at' => now()->addHour()]);
    } else {
        $organisation->jiraConnections()->create(['user_id' => $user->id, 'access_token' => 'at-live', 'refresh_token' => 'rt-1', 'expires_at' => now()->addHour()]);
    }
    $project = Project::factory()->for($organisation)->create();
    $repository = ProjectRepository::factory()->for($project)->create();
    $project->jiraLinks()->create(['jira_project_key' => 'SHOP', 'purpose' => JiraProjectLink::PURPOSE_WORK, 'comment_on_plan_approved' => true, ...$link]);
    $task = Task::factory()->for($project)->create([
        'project_repository_id' => $repository->id, 'created_by' => $user->id, 'status' => Task::STATUS_APPROVED,
        'source' => Task::SOURCE_JIRA, 'external_id' => 'SHOP-12', 'external_url' => 'https://acme.atlassian.net/browse/SHOP-12',
    ]);
    $task->plans()->create(['version' => 1, 'body' => 'Change the VAT rate.', 'status' => TaskPlan::STATUS_APPROVED, 'decided_by' => $user->id, 'decided_at' => now()]);

    return [$user, $project, $task];
}

/**
 * A ticket that keeps the comments posted to it. $post may answer in place of Jira's 201: null for a normal answer.
 *
 * @return ArrayObject<int, array<string, mixed>> the comments on the ticket
 */
function deliveryTicket(?Closure $post = null, bool $listsProperties = true): ArrayObject
{
    $ticket = new ArrayObject;
    Http::fake([
        DELIVERY_API.'/comment/*/properties/lifna.pilot' => fn (Request $request) => Http::response([
            'key' => 'lifna.pilot', 'value' => collect($ticket)->firstWhere('id', explode('/', parse_url($request->url(), PHP_URL_PATH))[8])['properties'][1]['value'],
        ]),
        DELIVERY_API.'/issue/SHOP-12/comment*' => function (Request $request) use ($ticket, $post, $listsProperties) {
            if ($request->method() === 'GET') {
                $comments = array_reverse(array_map(fn (array $comment) => $listsProperties ? $comment : array_diff_key($comment, ['properties' => 1]), $ticket->getArrayCopy()));

                return Http::response(['total' => count($comments), 'comments' => $comments]);
            }
            $save = function () use ($ticket, $request): string {
                $ticket[] = ['id' => (string) (900 + count($ticket)), 'created' => now()->toIso8601String(), 'properties' => $request->data()['properties']];

                return (string) $ticket[count($ticket) - 1]['id'];
            };

            return $post ? $post($save) : Http::response(['id' => $save()], 201);
        },
    ]);

    return $ticket;
}

function deliverPlan(Task $task): void
{
    app(JiraFollowThrough::class)->move($task, JiraProjectLink::STAGE_PLAN_APPROVED);
}

test('two requests at the same moment post one comment', function (bool $app) {
    [, , $task] = deliveryTask($app);
    // The second request arrives while Jira is still answering the first.
    $nested = false;
    $ticket = deliveryTicket(function (Closure $save) use ($task, &$nested) {
        if (! $nested) {
            $nested = true;
            deliverPlan($task);
        }

        return Http::response(['id' => $save()], 201);
    });

    deliverPlan($task);
    deliverPlan($task);

    expect($ticket)->toHaveCount(1)
        ->and($task->jiraDeliveries()->sole())->name->toBe('plan:1')->status->toBe(JiraDelivery::STATUS_SENT)->jira_comment_id->toBe('900')
        ->and(AuditEvent::where('action', 'jira.plan_commented')->count())->toBe(1)
        ->and(AuditEvent::where('action', 'jira.status_move_failed')->count())->toBe(0);
    Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', $app ? 'Bearer app-token' : 'Bearer at-live'));
})->with(['a personal connection' => false, 'the Pilot app' => true]);

test('a comment Jira saved without answering is found on the ticket, not posted again', function (bool $app, bool $listsProperties) {
    [$user, $project, $task] = deliveryTask($app);
    $ticket = deliveryTicket(function (Closure $save) {
        $save();

        return Http::failedConnection();
    }, $listsProperties);

    deliverPlan($task);

    expect($task->jiraDeliveries()->sole()->status)->toBe(JiraDelivery::STATUS_UNCONFIRMED)
        ->and($task->messages()->reorder('id', 'desc')->first()->body)->toContain('Jira didn\'t confirm whether it took the comment')->toContain('Send to Jira')
        ->and(AuditEvent::where('action', 'jira.plan_commented')->exists())->toBeFalse();

    // Too soon: the first attempt may still be on its way.
    $this->actingAs($user)->post(route('projects.tasks.jira', [$project, $task]))->assertSessionHas('status', fn ($status) => str_contains($status, 'Try again in two minutes'));
    expect($task->jiraDeliveries()->sole()->attempts)->toBe(1);

    $this->travel(JiraDeliveries::CLAIM_SECONDS + 1)->seconds();
    $this->post(route('projects.tasks.jira', [$project, $task]))->assertRedirect();

    expect($ticket)->toHaveCount(1)
        ->and($task->jiraDeliveries()->sole())->status->toBe(JiraDelivery::STATUS_SENT)->jira_comment_id->toBe('900')
        ->and(AuditEvent::where('action', 'jira.plan_commented')->sole()->metadata)->toMatchArray(['jira_comment_id' => '900', 'version' => 1]);
})->with([
    'personal' => [false, true], 'the Pilot app' => [true, true], 'when Jira lists comments without their properties' => [false, false],
]);

test('a comment that never arrived is posted on the next try', function () {
    [, , $task] = deliveryTask();
    $answers = [fn () => Http::failedConnection(), fn () => Http::response(null, 502)];
    $ticket = deliveryTicket(function (Closure $save) use (&$answers) {
        return $answers ? array_shift($answers)() : Http::response(['id' => $save()], 201);
    });

    foreach ([1, 2, 3] as $try) {
        deliverPlan($task);
        $this->travel(JiraDeliveries::CLAIM_SECONDS + 1)->seconds();
    }

    expect($ticket)->toHaveCount(1)->and($task->jiraDeliveries()->sole())->status->toBe(JiraDelivery::STATUS_SENT)->attempts->toBe(5);
});

test('a comment left behind by a process that died is recovered', function () {
    [, , $task] = deliveryTask();
    $ticket = deliveryTicket();
    $delivery = $task->jiraDeliveries()->forceCreate(['task_id' => $task->id, 'name' => 'plan:1', 'token' => 'token-1', 'status' => JiraDelivery::STATUS_SENDING, 'attempts' => 1, 'claimed_at' => now()]);
    $ticket[] = ['id' => '900', 'created' => now()->toIso8601String(), 'properties' => [['key' => 'lifna.pilot', 'value' => ['posted' => true, 'delivery' => 'token-1']]]];

    deliverPlan($task);
    Http::assertNothingSent();

    $this->travel(JiraDeliveries::CLAIM_SECONDS + 1)->seconds();
    deliverPlan($task);

    expect($ticket)->toHaveCount(1)->and($delivery->fresh())->status->toBe(JiraDelivery::STATUS_SENT)->jira_comment_id->toBe('900');
});

test('when the ticket can\'t be checked, nothing is posted', function () {
    [, , $task] = deliveryTask();
    $task->jiraDeliveries()->forceCreate(['task_id' => $task->id, 'name' => 'plan:1', 'token' => 'token-1', 'status' => JiraDelivery::STATUS_UNCONFIRMED, 'attempts' => 1, 'claimed_at' => now()->subHour()]);
    Http::fake([DELIVERY_API.'/issue/SHOP-12/comment*' => Http::response(null, 503)]);

    deliverPlan($task);

    Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');
    expect($task->jiraDeliveries()->sole()->status)->toBe(JiraDelivery::STATUS_UNCONFIRMED);
});

test('a plan Jira refused is posted with Send to Jira, straight away and once', function (bool $app) {
    [$user, $project, $task] = deliveryTask($app);
    $refuse = true;
    $ticket = deliveryTicket(function (Closure $save) use (&$refuse) {
        return $refuse ? Http::response(null, 403) : Http::response(['id' => $save()], 201);
    });
    deliverPlan($task);
    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertSee('data-jira-update="failed"', false)->assertSee('Send to Jira');

    $refuse = false;
    $this->post(route('projects.tasks.jira', [$project, $task]))->assertRedirect();
    $this->post(route('projects.tasks.jira', [$project, $task]))->assertRedirect();

    expect($ticket)->toHaveCount(1)->and(app(JiraDeliveries::class)->state($task, 'plan:1'))->toBe(JiraDelivery::STATUS_SENT);
    $this->get(route('projects.tasks.show', [$project, $task]))->assertSee('Commented with plan v1.');
})->with(['a personal connection' => false, 'the Pilot app' => true]);

test('a refused status move doesn\'t keep the plan off the ticket', function () {
    [$user, $project, $task] = deliveryTask(link: ['status_moves' => ['picked_up' => '10002']]);
    $ticket = deliveryTicket();
    Http::fake([DELIVERY_API.'/issue/SHOP-12?*' => Http::response(null, 400)]);

    $this->actingAs($user)->post(route('projects.tasks.jira', [$project, $task]));

    expect($ticket)->toHaveCount(1)->and(AuditEvent::where('action', 'jira.status_move_failed')->count())->toBe(1);
});

test('each plan version is a comment of its own, and one task\'s comments never stand in for another\'s', function () {
    [$user, , $task] = deliveryTask();
    [, , $other] = deliveryTask();
    $ticket = deliveryTicket();

    deliverPlan($task);
    $task->plans()->create(['version' => 2, 'body' => 'And the label.', 'status' => TaskPlan::STATUS_APPROVED, 'decided_by' => $user->id, 'decided_at' => now()]);
    deliverPlan($task);
    deliverPlan($other);

    expect($ticket)->toHaveCount(3)
        ->and($task->jiraDeliveries()->pluck('name')->all())->toBe(['plan:1', 'plan:2'])
        ->and($other->jiraDeliveries()->pluck('name')->all())->toBe(['plan:1']);
});
