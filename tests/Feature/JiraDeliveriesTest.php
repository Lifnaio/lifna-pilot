<?php

use App\Enums\OrganisationRole;
use App\Models\AuditEvent;
use App\Models\JiraAppInstallation;
use App\Models\JiraComment;
use App\Models\JiraDelivery;
use App\Models\JiraProjectLink;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\TaskPlan;
use App\Models\User;
use App\Services\Jira\JiraCommentService;
use App\Services\Jira\JiraDeliveries;
use App\Services\Jira\JiraFollowThrough;
use App\Services\Jira\JiraUnconfirmed;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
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
    [$user, , $task] = deliveryTask(link: ['status_moves' => ['picked_up' => '10002']]);
    $ticket = deliveryTicket();
    Http::fake([DELIVERY_API.'/issue/SHOP-12?*' => Http::response(null, 400)]);

    // Accepting a suggestion can send both at once.
    $suggestion = $task->ticketSuggestions()->create(['stage' => JiraProjectLink::STAGE_PLAN_APPROVED, 'target' => '10002', 'comments' => true]);
    app(JiraFollowThrough::class)->accept($suggestion, $user);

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

/** Posts "reply" for the task as someone, recording what $sent was told. */
function deliverText(Task $task, User $by, string $text, array &$recorded, ?Closure $guard = null): bool
{
    $connection = $task->project->organisation->jiraConnections()->first();

    return app(JiraDeliveries::class)->post($task, 'reply', $connection, 'cloud-1', $by, $text, function (JiraDelivery $delivery) use (&$recorded): void {
        $recorded[] = [$delivery->body, $delivery->submitter?->id];
    }, $guard);
}

test('the exact text and who submitted it are saved before Jira is called', function () {
    [$user, , $task] = deliveryTask();
    $before = null;
    deliveryTicket(function () use ($task, &$before) {
        $before = $task->jiraDeliveries()->sole();

        return Http::failedConnection();
    });
    $recorded = [];

    expect(fn () => deliverText($task, $user, 'As submitted.', $recorded))->toThrow(JiraUnconfirmed::class)
        ->and($before)->status->toBe(JiraDelivery::STATUS_SENDING)->body->toBe('As submitted.')->submitted_by->toBe($user->id)->sent_as_app->toBeFalse()
        ->and($recorded)->toBe([]);
});

test('a comment found on the ticket is recorded with its own text and author, not the retry\'s', function (bool $crashed) {
    [$user, , $task] = deliveryTask();
    $other = User::factory()->create();
    $ticket = deliveryTicket(function (Closure $save) use ($crashed) {
        $id = $save();

        return $crashed ? Http::response(['id' => $id], 201) : Http::failedConnection();
    });
    $recorded = [];

    if ($crashed) {
        // Jira took it, then the process died before it could save that.
        $connection = $task->project->organisation->jiraConnections()->first();
        expect(fn () => app(JiraDeliveries::class)->post($task, 'reply', $connection, 'cloud-1', $user, 'First.', fn () => throw new RuntimeException('died')))->toThrow('died');
        expect($task->jiraDeliveries()->sole()->status)->toBe(JiraDelivery::STATUS_SENDING);
    } else {
        expect(fn () => deliverText($task, $user, 'First.', $recorded))->toThrow(JiraUnconfirmed::class);
    }

    expect(deliverText($task, $other, 'Edited.', $recorded))->toBeFalse()->and($task->jiraDeliveries()->sole()->body)->toBe('First.');
    $this->travel(JiraDeliveries::CLAIM_SECONDS + 1)->seconds();

    expect(deliverText($task, $other, 'Edited.', $recorded))->toBeTrue()
        ->and($ticket)->toHaveCount(1)
        ->and($recorded)->toBe([['First.', $user->id]])
        ->and($task->jiraDeliveries()->sole())->status->toBe(JiraDelivery::STATUS_SENT)->body->toBe('First.')->submitted_by->toBe($user->id);
})->with(['Jira never answered' => false, 'the process died' => true]);

test('once Jira is known not to have a comment, the edited text replaces it under a new id', function (Closure $first, bool $wait) {
    [$user, , $task] = deliveryTask();
    $other = User::factory()->create();
    $answers = [$first];
    $ticket = deliveryTicket(function (Closure $save) use (&$answers) {
        return ($answer = array_shift($answers)) ? $answer() : Http::response(['id' => $save()], 201);
    });
    $recorded = [];

    expect(fn () => deliverText($task, $user, 'First.', $recorded))->toThrow(Exception::class);
    $token = $task->jiraDeliveries()->sole()->token;
    $wait && $this->travel(JiraDeliveries::CLAIM_SECONDS + 1)->seconds();

    expect(deliverText($task, $other, 'Edited.', $recorded))->toBeTrue()
        ->and($ticket)->toHaveCount(1)
        ->and($recorded)->toBe([['Edited.', $other->id]])
        ->and($task->jiraDeliveries()->sole())->body->toBe('Edited.')->token->not->toBe($token)
        ->and($ticket[0]['properties'][1]['value']['delivery'])->toBe($task->jiraDeliveries()->sole()->token);
})->with([
    'refused' => [fn () => fn () => Http::response(null, 400), false],
    'never answered, and not on the ticket' => [fn () => fn () => Http::failedConnection(), true],
]);

test('a late answer leaves the newer attempt\'s record alone', function () {
    [$user, , $task] = deliveryTask();
    $other = User::factory()->create();
    $recorded = [];
    $late = null;
    // The first request is still with Jira when its claim runs out and someone else sends an edited comment.
    $ticket = deliveryTicket(function (Closure $save) use ($task, $other, &$recorded, &$late) {
        if ($late === null) {
            $late = true;
            $this->travel(JiraDeliveries::CLAIM_SECONDS + 1)->seconds();
            expect(deliverText($task, $other, 'Newer.', $recorded))->toBeTrue();
        }

        return Http::response(['id' => $save()], 201);
    });

    expect(deliverText($task, $user, 'Older.', $recorded))->toBeFalse()
        ->and($recorded)->toBe([['Newer.', $other->id]])
        ->and($task->jiraDeliveries()->sole())->status->toBe(JiraDelivery::STATUS_SENT)->body->toBe('Newer.')->jira_comment_id->toBe('900');
});

test('a late refusal doesn\'t reopen a comment a newer attempt has sent', function () {
    [$user, , $task] = deliveryTask();
    $recorded = [];
    $late = null;
    $ticket = deliveryTicket(function (Closure $save) use ($task, $user, &$recorded, &$late) {
        if ($late === null) {
            $late = true;
            $this->travel(JiraDeliveries::CLAIM_SECONDS + 1)->seconds();
            deliverText($task, $user, 'Text.', $recorded);

            return Http::response(null, 400);
        }

        return Http::response(['id' => $save()], 201);
    });

    expect(fn () => deliverText($task, $user, 'Text.', $recorded))->toThrow(RequestException::class)
        ->and($ticket)->toHaveCount(1)
        ->and($task->jiraDeliveries()->sole()->status)->toBe(JiraDelivery::STATUS_SENT);
});

test('a guard refuses under the claim, and again once the ticket is known not to have the comment', function () {
    [$user, , $task] = deliveryTask();
    $answers = [Http::failedConnection()];
    $ticket = deliveryTicket(function (Closure $save) use (&$answers) {
        return array_shift($answers) ?? Http::response(['id' => $save()], 201);
    });
    $recorded = [];
    $refuse = function (Task $locked, bool $maybePosted): void {
        $maybePosted || throw new InvalidArgumentException('No longer wanted.');
    };

    expect(fn () => deliverText($task, $user, 'Text.', $recorded, $refuse))->toThrow('No longer wanted.');
    Http::assertNothingSent();

    expect(fn () => deliverText($task, $user, 'Text.', $recorded))->toThrow(JiraUnconfirmed::class);
    $this->travel(JiraDeliveries::CLAIM_SECONDS + 1)->seconds();

    expect(fn () => deliverText($task, $user, 'Text.', $recorded, $refuse))->toThrow('No longer wanted.')
        ->and($ticket)->toHaveCount(0)
        ->and($task->jiraDeliveries()->sole()->status)->toBe(JiraDelivery::STATUS_FAILED);
});

/** A triage task whose agent drafted a reply, waiting to be posted. */
function taskWithDraft(): array
{
    [$user, $project, $task] = deliveryTask();
    $task->update(['mode' => Task::MODE_TRIAGE]);

    return [$user, $project, $task, draftForDelivery($task, 'Drafted reply.')];
}

function draftForDelivery(Task $task, string $text): JiraComment
{
    $message = $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_COMPLETE, 'body' => "Done.\n<jira_comment>{$text}</jira_comment>"]);

    return app(JiraCommentService::class)->recordFromReply($task, $message);
}

test('retrying a reply with edits says so when the first one had reached Jira', function () {
    [$user, $project, $task, $comment] = taskWithDraft();
    $ticket = deliveryTicket(function (Closure $save) {
        $save();

        return Http::failedConnection();
    });
    $other = User::factory()->create();
    $project->organisation->members()->attach($other->id, ['role' => OrganisationRole::Owner]);
    $project->organisation->jiraConnections()->create(['user_id' => $other->id, 'access_token' => 'at-other', 'refresh_token' => 'rt-2', 'expires_at' => now()->addHour()]);
    $url = route('projects.tasks.jira-comments.post', [$project, $task, $comment]);

    $this->actingAs($user)->post($url, ['body' => 'First wording.'])->assertSessionHas('error');
    $this->travel(JiraDeliveries::CLAIM_SECONDS + 1)->seconds();
    $this->actingAs($other)->post($url, ['body' => 'Second wording.'])->assertSessionHas('error', fn ($error) => str_contains($error, 'your changes weren\'t posted'));

    expect($ticket)->toHaveCount(1)
        ->and($comment->fresh())->status->toBe(JiraComment::STATUS_POSTED)->posted_body->toBe('First wording.')->posted_by->toBe($user->id)
        ->and(AuditEvent::where('action', 'jira.comment_posted')->sole())->actor_id->toBe($user->id)
        ->and($task->fresh()->status)->toBe(Task::STATUS_COMMENT_POSTED);
});

test('a newer draft written while Jira answers keeps its place', function () {
    [$user, , $task, $comment] = taskWithDraft();
    deliveryTicket(function (Closure $save) use ($task) {
        draftForDelivery($task, 'Newer draft.');

        return Http::response(['id' => $save()], 201);
    });

    app(JiraCommentService::class)->post($comment, $user, 'Drafted reply.');

    expect($comment->fresh()->status)->toBe(JiraComment::STATUS_POSTED)
        ->and($task->fresh()->status)->toBe(Task::STATUS_COMMENT_READY)
        ->and($task->jiraComments()->latest('id')->first()->status)->toBe(JiraComment::STATUS_PROPOSED);
});
