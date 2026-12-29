<?php

use App\Enums\OrganisationRole;
use App\Models\AuditEvent;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\PushDelivery;
use App\Models\PushDevice;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\User;
use App\Services\Accounts\AccountEraser;
use App\Services\Accounts\PersonalDataExport;
use App\Services\Admin\PeopleAdmin;
use App\Services\Notifications\DeviceName;
use App\Services\Notifications\NotificationBadge;
use App\Services\Notifications\PushDevices;
use App\Services\Notifications\PushSender;
use App\Services\Notifications\PushSettings;
use App\Services\Notifications\TaskPushes;
use App\Services\Repositories\RepositoryAccess;
use App\Services\Tasks\JiraCommentAlerts;
use App\Services\Tasks\TaskCollaborators;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Response;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Minishlink\WebPush\VAPID;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

beforeEach(function () {
    // The page's own requests carry the device's cookie; the JSON test helpers leave cookies out unless told.
    $this->withCredentials();
    // One pair for the whole run: making a key is slow and the pair doesn't matter.
    static $keys = null;
    $keys ??= VAPID::createVapidKeys();
    config(['pilot.push.public_key' => $keys['publicKey'], 'pilot.push.private_key' => $keys['privateKey'], 'pilot.push.subject' => 'https://pilot.test']);
});

/** Stands in for the push services. Answers with each status in turn, then 201, and keeps the requests. */
function pushService(array $statuses = []): ArrayObject
{
    $sent = new ArrayObject;
    app()->when(PushSender::class)->needs(ClientInterface::class)->give(fn () => new class($sent, $statuses) implements ClientInterface
    {
        public static array $left = [];

        public function __construct(private readonly ArrayObject $sent, array $statuses)
        {
            self::$left = count($sent) === 0 ? $statuses : self::$left;
        }

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            $this->sent[] = $request;
            $status = array_shift(self::$left) ?? 201;

            return $status === 0 ? throw new ConnectException('No route to host', $request) : new Response($status);
        }
    });
    app()->forgetInstance(TaskPushes::class);

    return $sent;
}

/** The messages themselves, before encryption. */
function pushMessages(): ArrayObject
{
    $messages = new ArrayObject;
    app()->bind(PushSender::class, fn () => new class($messages) extends PushSender
    {
        public function __construct(private readonly ArrayObject $messages) {}

        public function send(PushDevice $device, array $message): string
        {
            $this->messages[] = [...$message, 'device' => $device->id, 'user' => $device->user_id];

            return PushSender::SENT;
        }
    });
    app()->forgetInstance(TaskPushes::class);

    return $messages;
}

/** A subscription with real keys, as a browser would send it. */
function pushSubscription(string $id = 'one', string $host = 'fcm.googleapis.com'): array
{
    static $key = null;
    $key ??= VAPID::createVapidKeys()['publicKey'];

    return ['endpoint' => "https://{$host}/send/{$id}", 'keys' => ['p256dh' => $key, 'auth' => rtrim(strtr(base64_encode(str_repeat('a', 16)), '+/', '-_'), '=')]];
}

function pushDevice(User $user, string $id = 'one', array $extra = []): PushDevice
{
    $subscription = pushSubscription($id);

    return PushDevice::create([
        'user_id' => $user->id, 'name' => 'Chrome on Mac', 'endpoint' => $subscription['endpoint'], 'endpoint_hash' => hash('sha256', $subscription['endpoint']),
        'public_key' => $subscription['keys']['p256dh'], 'auth_token' => $subscription['keys']['auth'], 'vapid_key' => app(PushSettings::class)->keyId(), 'last_used_at' => now(), ...$extra,
    ]);
}

function pushTeam(OrganisationRole $role = OrganisationRole::Owner, string $name = 'Acme'): array
{
    $user = User::factory()->create(['name' => 'Sam']);
    $organisation = Organisation::factory()->create(['name' => $name]);
    $organisation->members()->attach($user->id, ['role' => $role]);

    return [$user, $organisation, pushProject($organisation)];
}

function pushProject(Organisation $organisation): Project
{
    $project = Project::factory()->for($organisation)->create();
    ProjectRepository::factory()->for($project)->create();

    return $project;
}

function pushTask(Project $project, User $user, string $status = Task::STATUS_PLANNING, array $extra = []): Task
{
    return Task::factory()->for($project)->create(['project_repository_id' => $project->repositories()->first()->id, 'created_by' => $user->id, 'title' => 'Secret basket fix', 'status' => $status, ...$extra]);
}

function pushQuestion(Task $task): TaskMessage
{
    return $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_COMPLETE, 'body' => 'Which page?']);
}

function pushTeammate(Organisation $organisation, OrganisationRole $role = OrganisationRole::Developer, string $name = 'Alex'): User
{
    $user = User::factory()->create(['name' => $name]);
    $organisation->members()->attach($user->id, ['role' => $role]);

    return $user;
}

// ── Registering a device ──

test('someone turns push on, and the browser is known by its cookie afterwards', function () {
    [$user] = pushTeam();
    $response = $this->actingAs($user)->withHeader('User-Agent', 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148')
        ->postJson(route('push.device'), pushSubscription())->assertOk()->assertCookie(PushDevices::COOKIE);

    $device = PushDevice::sole();
    expect($device->user_id)->toBe($user->id)->and($device->name)->toBe('Safari on iPhone')
        ->and(DB::table('push_devices')->value('endpoint'))->not->toContain('fcm.googleapis.com')
        ->and($device->toArray())->not->toHaveKeys(['endpoint', 'auth_token', 'public_key']);
    expect(AuditEvent::where('action', 'account.push_device_added')->count())->toBe(1);

    $cookie = $response->getCookie(PushDevices::COOKIE)->getValue();
    $this->withCookie(PushDevices::COOKIE, $cookie)->getJson(route('push.state'))->assertOk()
        ->assertJsonPath('device.expired', false)->assertJsonPath('device.endpoint', $device->endpoint_hash)->assertHeader('Cache-Control', 'no-store, private');

    $this->withCookie(PushDevices::COOKIE, $cookie)->deleteJson(route('push.device.destroy-current'))->assertOk();
    expect(PushDevice::count())->toBe(0);
});

test('only addresses at a real push service are accepted, so Pilot can\'t be pointed at another server', function (string $endpoint) {
    [$user] = pushTeam();
    $this->actingAs($user)->postJson(route('push.device'), [...pushSubscription(), 'endpoint' => $endpoint])->assertUnprocessable()->assertJsonValidationErrors('endpoint');
    expect(PushDevice::count())->toBe(0);
})->with([
    'https://169.254.169.254/latest', 'http://fcm.googleapis.com/x', 'https://fcm.googleapis.com.evil.test/x', 'https://evil.test/fcm.googleapis.com',
    'https://fcm.googleapis.com@evil.test/x', 'https://fcm.googleapis.com:8443/x', 'https://evilpush.apple.com.test/x', 'https://notpush.apple.com/x', 'https://localhost/x',
]);

test('each browser\'s own push service is accepted', function (string $host) {
    [$user] = pushTeam();
    $this->actingAs($user)->postJson(route('push.device'), pushSubscription('a', $host))->assertOk();
})->with(['fcm.googleapis.com', 'web.push.apple.com', 'updates.push.services.mozilla.com', 'wns2-by3p.notify.windows.com']);

test('a subscription with broken keys is refused', function () {
    [$user] = pushTeam();
    $this->actingAs($user)->postJson(route('push.device'), [...pushSubscription(), 'keys' => ['p256dh' => 'short', 'auth' => 'no']])
        ->assertJsonValidationErrors(['keys.p256dh', 'keys.auth']);
});

test('a browser belongs to one person at a time, and nobody can touch another person\'s device', function () {
    [$sam, $organisation] = pushTeam();
    $alex = pushTeammate($organisation);
    $device = pushDevice($sam);

    $this->actingAs($alex)->delete(route('push.device.destroy', $device->id))->assertNotFound();
    // Sam's cookie left behind in the browser gives Alex nothing.
    $this->withCookie(PushDevices::COOKIE, (string) $device->id)->getJson(route('push.state'))->assertJsonPath('device', null);
    expect(PushDevice::count())->toBe(1);

    $this->withCookie(PushDevices::COOKIE, (string) $device->id)->postJson(route('push.device'), pushSubscription())->assertOk();
    expect(PushDevice::sole()->user_id)->toBe($alex->id);
});

test('a browser that renews its subscription stays one device', function () {
    [$user] = pushTeam();
    $device = pushDevice($user, 'old', ['stopped_at' => now(), 'stopped_because' => PushDevice::EXPIRED]);

    $this->actingAs($user)->withCookie(PushDevices::COOKIE, (string) $device->id)->getJson(route('push.state'))->assertJsonPath('device.expired', true);
    $this->withCookie(PushDevices::COOKIE, (string) $device->id)->postJson(route('push.device'), pushSubscription('new'))->assertOk();

    expect(PushDevice::sole())->id->toBe($device->id)->stopped_at->toBeNull()->endpoint->toEndWith('/new');
});

test('signing out pauses the device, and only the same person signing in resumes it', function () {
    [$sam, $organisation] = pushTeam();
    $alex = pushTeammate($organisation);
    $device = pushDevice($sam);
    $other = pushDevice($sam, 'phone');
    $signIn = fn (User $user) => $this->withCookie(PushDevices::COOKIE, (string) $device->id)->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect();

    $this->actingAs($sam)->withCookie(PushDevices::COOKIE, (string) $device->id)->post('/logout');
    expect($device->fresh()->stopped_because)->toBe(PushDevice::SIGNED_OUT)->and($other->fresh()->stopped_at)->toBeNull();

    $signIn($alex);
    expect($device->fresh()->stopped_at)->not->toBeNull();
    Auth::logout();

    $signIn($sam);
    expect($device->fresh()->stopped_at)->toBeNull();
});

test('a changed password ends every other device, and a reset or a block ends them all', function () {
    [$sam] = pushTeam();
    $sam->forceFill(['password' => Hash::make('old password here')])->save();
    $this->withoutMiddleware([AuthenticateSession::class]);
    $here = pushDevice($sam);
    pushDevice($sam, 'phone');

    $this->actingAs($sam)->withCookie(PushDevices::COOKIE, (string) $here->id)
        ->put('/user/password', ['current_password' => 'old password here', 'password' => 'a brand new password', 'password_confirmation' => 'a brand new password'])->assertSessionHasNoErrors();
    expect(PushDevice::sole()->id)->toBe($here->id);

    event(new PasswordReset($sam));
    expect(PushDevice::count())->toBe(0);

    pushDevice($sam);
    app(PeopleAdmin::class)->block(User::factory()->create(['super_admin_at' => now()]), $sam->fresh());
    expect(PushDevice::count())->toBe(0);
});

test('erasing an account removes its devices, and a data export lists them without their addresses', function () {
    [$sam, $organisation] = pushTeam(OrganisationRole::Developer);
    pushTeammate($organisation, OrganisationRole::Owner, 'Robin');
    pushDevice($sam);
    app(NotificationBadge::class)->current($sam);

    $export = app(PersonalDataExport::class)->build($sam);
    expect($export['push_devices'][0]['name'])->toBe('Chrome on Mac')->and(json_encode($export))->not->toContain('fcm.googleapis.com');

    app(AccountEraser::class)->erase(User::factory()->create(), $sam);
    expect(PushDevice::count())->toBe(0)->and(DB::table('notification_badges')->count())->toBe(0);
});

test('without keys, or in a demonstration, nothing is registered or sent and the page says so', function () {
    [$user, , $project] = pushTeam();
    pushDevice($user);
    $sent = pushService();
    config(['pilot.push.private_key' => null]);

    pushQuestion(pushTask($project, $user));
    app()->terminate();
    expect($sent)->toHaveCount(0);
    $this->actingAs($user)->postJson(route('push.device'), pushSubscription('two'))->assertNotFound();
    $this->get(route('settings.notifications'))->assertOk()->assertSee('Not set up here')->assertDontSee('name="push_when_needed"', false)->assertSee('name="email_when_needed"', false);

    // Saving the email switches there must not turn off push switches the page didn't show.
    $this->put(route('settings.notifications.update'), ['email_failures' => '1']);
    expect($user->fresh())->push_when_needed->toBeTrue()->email_when_needed->toBeFalse()->email_failures->toBeTrue();

    config(['pilot.push.private_key' => 'x', 'pilot.push.in_demo' => false, 'pilot.demo.enabled' => true]);
    expect(app(PushSettings::class)->enabled())->toBeFalse();
    config(['pilot.push.in_demo' => true]);
    expect(app(PushSettings::class)->enabled())->toBeTrue();
});

// ── The count ──

test('the count is unique tasks needing the person across their teams, the same tasks as the bell', function () {
    [$sam, $organisation, $project] = pushTeam();
    $second = Organisation::factory()->create(['name' => 'Beta']);
    $second->members()->attach($sam->id, ['role' => OrganisationRole::Owner]);
    $elsewhere = pushProject(Organisation::factory()->create());

    // One task with several things outstanding is still one task.
    $busy = pushTask($project, $sam, Task::STATUS_PLAN_READY, ['branch' => 'b', 'pull_request_number' => 3, 'checks_state' => Task::CHECKS_FAILING]);
    pushQuestion($busy);
    pushQuestion($busy);
    pushTask($project, $sam, Task::STATUS_IMPLEMENTING); // Pilot is working on it
    pushTask($project, $sam, Task::STATUS_MERGED);
    pushTask($project, $sam, Task::STATUS_PLAN_READY, ['archived_at' => now()]);
    pushQuestion(pushTask(pushProject($second), $sam));
    pushQuestion(pushTask($elsewhere, User::factory()->create()));

    $badge = app(NotificationBadge::class);
    expect($badge->current($sam)['count'])->toBe(2);
    $this->actingAs($sam)->get(route('dashboard'))->assertSee('data-needs-you-count="2"', false);

    $this->put(route('settings.notifications.teams'), ['teams' => [$organisation->id => '1']]);
    expect($badge->current($sam->fresh())['count'])->toBe(1);

    $this->put(route('settings.notifications.devices'), []);
    expect($badge->current($sam->fresh())['count'])->toBe(0);
});

test('the version goes up only when the count changes, on every device alike', function () {
    [$sam, , $project] = pushTeam();
    $badge = app(NotificationBadge::class);
    $first = $badge->current($sam);
    expect($badge->current($sam))->toBe($first);

    $task = pushTask($project, $sam, Task::STATUS_PLAN_READY);
    $second = $badge->current($sam);
    expect($second)->toMatchArray(['stream' => $first['stream'], 'version' => $first['version'] + 1, 'count' => 1]);

    // Dealt with on one device: the others read 0 at a later version the next time they ask.
    $task->update(['status' => Task::STATUS_MERGED]);
    $this->actingAs($sam)->getJson(route('push.state'))->assertJsonPath('badge.count', 0)->assertJsonPath('badge.version', $second['version'] + 1);

    DB::table('notification_badges')->delete();
    expect($badge->current($sam)['stream'])->not->toBe($first['stream']);
});

test('a repository the person can\'t read adds nothing to the count and sends nothing', function () {
    [$sam, $organisation, $project] = pushTeam();
    $organisation->forceFill(['repository_access' => RepositoryAccess::MODE_PROVIDER])->save();
    pushDevice($sam);
    $messages = pushMessages();
    pushQuestion(pushTask($project, $sam));
    app()->terminate();

    expect(app(NotificationBadge::class)->current($sam)['count'])->toBe(0)->and($messages)->toHaveCount(0);

    DB::table('repository_access')->insert(['project_repository_id' => $project->repositories()->first()->id, 'user_id' => $sam->id, 'permission' => 'write', 'allowed' => true, 'checked_at' => now()]);
    app(TaskPushes::class)->run();
    expect(app(NotificationBadge::class)->current($sam)['count'])->toBe(1)->and($messages)->toHaveCount(1);
});

test('someone removed from the team, or held at two-factor set-up, hears nothing', function () {
    [$sam, $organisation, $project] = pushTeam(OrganisationRole::Developer);
    pushDevice($sam);
    $messages = pushMessages();
    $task = pushTask($project, $sam);

    $organisation->forceFill(['personal' => false, 'two_factor_required_at' => now()])->save();
    pushQuestion($task);
    app()->terminate();
    expect($messages)->toHaveCount(0)->and(app(NotificationBadge::class)->current($sam)['count'])->toBe(0);

    $organisation->forceFill(['two_factor_required_at' => null])->save();
    $organisation->members()->detach($sam->id);
    pushQuestion($task);
    app()->terminate();
    expect($messages)->toHaveCount(0)->and(app(NotificationBadge::class)->current($sam)['count'])->toBe(0);
});

// ── Sending ──

test('a question is pushed once to each device, saying what is needed and not which task', function () {
    [$sam, , $project] = pushTeam();
    pushDevice($sam);
    pushDevice($sam, 'phone');
    $messages = pushMessages();
    $task = pushTask($project, $sam);
    app()->terminate();
    expect($messages)->toHaveCount(0);

    pushQuestion($task);
    app()->terminate();
    app(TaskPushes::class)->run();

    expect($messages)->toHaveCount(2)
        ->and($messages[0])->toMatchArray(['title' => 'Reply from Pilot to read', 'body' => 'Open Pilot to see the task in Acme.', 'tag' => "task-{$task->id}", 'url' => "/projects/{$project->id}/tasks/{$task->id}"])
        ->and($messages[0]['badge']['count'])->toBe(1)
        ->and(json_encode($messages->getArrayCopy()))->not->toContain('Secret');
    // The address it opens is the task.
    $this->actingAs($sam)->get($messages[0]['url'])->assertOk()->assertSee('Secret basket fix');

    $sam->update(['push_task_names' => true]);
    pushQuestion($task->fresh());
    app()->terminate();
    expect($messages[2]['body'])->toBe('Secret basket fix · Acme');
});

test('a new Jira comment is pushed at once to the people on the task except whoever wrote it, and an unreadable ticket isn\'t', function () {
    [$sam, $organisation, $project] = pushTeam();
    $alex = pushTeammate($organisation);
    pushDevice($sam);
    pushDevice($alex, 'alex');
    $messages = pushMessages();
    $task = pushTask($project, $sam, Task::STATUS_PR_OPEN, ['source' => Task::SOURCE_JIRA, 'external_id' => 'WEB-1', 'pull_request_number' => 7, 'branch' => 'pilot/x']);
    $task->collaborators()->attach($alex->id, ['added_by' => $sam->id]);
    $task->update(['jira_unreadable' => JiraCommentAlerts::UNLINKED]);
    app()->terminate();
    app(TaskPushes::class)->run();
    expect($messages)->toHaveCount(0);

    $comment = $task->messages()->create(['role' => TaskMessage::ROLE_USER, 'source' => TaskMessage::SOURCE_JIRA, 'body' => 'Still broken.']);
    app(JiraCommentAlerts::class)->raise($task, $comment, [['author' => 'Alex Kim', 'author_email' => $alex->email]]);
    app()->terminate();
    app(TaskPushes::class)->run();

    expect($messages)->toHaveCount(1)
        ->and($messages[0])->toMatchArray(['title' => 'Comment from Alex in Jira', 'user' => $sam->id]);
});

test('the same thing happening again after it was dealt with is news again', function () {
    [$sam, , $project] = pushTeam();
    pushDevice($sam);
    $messages = pushMessages();
    $task = pushTask($project, $sam, Task::STATUS_PLAN_READY);
    app()->terminate();
    $task->update(['status' => Task::STATUS_IMPLEMENTING]);
    app()->terminate();
    $task->update(['status' => Task::STATUS_PLAN_READY]);
    app()->terminate();
    expect($messages)->toHaveCount(2);
});

test('people are told according to their part in the task and their own switches', function () {
    [$sam, $organisation, $project] = pushTeam();
    $alex = pushTeammate($organisation, OrganisationRole::Owner);
    $robin = pushTeammate($organisation, OrganisationRole::Owner, 'Robin');
    foreach ([$sam, $alex, $robin] as $person) {
        pushDevice($person, $person->name);
    }
    $messages = pushMessages();
    $told = function () use ($messages) {
        app()->terminate();
        $users = array_column($messages->getArrayCopy(), 'user');
        $messages->exchangeArray([]);

        return $users;
    };

    // Robin isn't on the task: it is in Robin's count and bell, but isn't Robin's news.
    $plan = pushTask($project, $sam, Task::STATUS_PLAN_READY);
    expect($told())->toBe([$sam->id])->and(app(NotificationBadge::class)->current($robin)['count'])->toBe(1);

    $plan->update(['plan_reviewer_id' => $alex->id]);
    expect($told())->toBe([$alex->id]);

    $alex->update(['push_review_requests' => false]);
    $other = pushTask($project, $sam, Task::STATUS_PLAN_READY, ['plan_reviewer_id' => $alex->id]);
    expect($told())->toBe([]);
    // Turning the switch back on doesn't replay what was skipped.
    $alex->update(['push_review_requests' => true]);
    app(TaskPushes::class)->run();
    expect($told())->toBe([]);

    $testing = pushTask($project, $sam, Task::STATUS_PR_OPEN, ['branch' => 'b', 'pull_request_number' => 9, 'tester_id' => $alex->id]);
    expect($told())->toBe([$alex->id]);

    // Failures go to whoever picked the task up, not everyone on it.
    $failed = pushTask($project, $sam, Task::STATUS_APPROVED);
    $failed->collaborators()->attach($alex->id, ['added_by' => $sam->id]);
    expect($told())->toBe([$sam->id]);
});

test('being added or mentioned is pushed at once, and not repeated by the next run', function () {
    [$sam, $organisation, $project] = pushTeam();
    $alex = pushTeammate($organisation);
    pushDevice($alex);
    $messages = pushMessages();
    $task = pushTask($project, $sam);
    pushQuestion($task);
    app()->terminate();

    app(TaskCollaborators::class)->add($task->fresh(), $sam, $alex);
    app(TaskPushes::class)->run();

    expect($messages)->toHaveCount(1)->and($messages[0]['title'])->toBe('Sam added you to a task');
});

test('a muted team sends nothing, and unmuting it doesn\'t send what built up', function () {
    [$sam, $organisation, $project] = pushTeam();
    pushDevice($sam);
    $messages = pushMessages();
    $this->actingAs($sam)->put(route('settings.notifications.teams'), []);
    pushQuestion(pushTask($project, $sam));
    app()->terminate();
    expect($messages)->toHaveCount(0);

    $this->put(route('settings.notifications.teams'), ['teams' => [$organisation->id => '1', 999 => '1']]);
    app(TaskPushes::class)->run();
    expect($messages)->toHaveCount(0);
});

test('a new device starts from now, not with everything already waiting', function () {
    [$sam, , $project] = pushTeam();
    pushQuestion(pushTask($project, $sam));
    app()->terminate();
    $messages = pushMessages();

    $this->actingAs($sam)->postJson(route('push.device'), pushSubscription())->assertOk();
    app(TaskPushes::class)->run();
    expect($messages)->toHaveCount(0);
});

test('work done after the response is told about when it ends', function () {
    [$sam, , $project] = pushTeam();
    pushDevice($sam);
    $messages = pushMessages();
    $task = pushTask($project, $sam);
    // As an agent's reply does: it runs once the response has gone, and saves its answer then.
    app()->terminating(fn () => pushQuestion($task));
    app()->terminate();
    expect($messages)->toHaveCount(1);
});

// ── Delivery ──

test('a message goes out encrypted, signed and marked so a later one replaces it', function () {
    [$sam, , $project] = pushTeam();
    pushDevice($sam);
    $sent = pushService();
    pushQuestion(pushTask($project, $sam));
    app()->terminate();

    expect($sent)->toHaveCount(1);
    $request = $sent[0];
    expect((string) $request->getUri())->toBe('https://fcm.googleapis.com/send/one')
        ->and($request->getHeaderLine('Content-Encoding'))->toBe('aes128gcm')
        ->and($request->getHeaderLine('Authorization'))->toStartWith('vapid t=')
        ->and($request->getHeaderLine('TTL'))->toBe('86400')
        ->and($request->getHeaderLine('Topic'))->toMatch('/^[a-f0-9]{32}$/')
        ->and((string) $request->getBody())->not->toContain('Acme')->not->toContain('Questions');
});

test('an expired subscription stops, keeps its place for a month, then goes', function (int $status) {
    [$sam, , $project] = pushTeam();
    $device = pushDevice($sam);
    $sent = pushService([$status]);
    pushQuestion(pushTask($project, $sam));
    app()->terminate();
    pushQuestion(pushTask($project, $sam));
    app()->terminate();

    expect($sent)->toHaveCount(1)->and($device->fresh()->stopped_because)->toBe(PushDevice::EXPIRED);
    $this->artisan('pilot:push-needs-you')->assertSuccessful();
    expect(PushDevice::count())->toBe(1);
    $this->travel(31)->days();
    $this->artisan('pilot:push-needs-you')->assertSuccessful();
    expect(PushDevice::count())->toBe(0);
})->with([404, 410]);

test('a push service that is down is tried again later, a few times, and nothing else fails', function () {
    [$sam, , $project] = pushTeam();
    pushDevice($sam);
    $sent = pushService([0, 503, 429]);
    pushQuestion($task = pushTask($project, $sam));
    app()->terminate();
    expect($sent)->toHaveCount(1)->and($task->fresh()->status)->toBe(Task::STATUS_PLANNING);

    $this->artisan('pilot:push-needs-you');
    expect($sent)->toHaveCount(1); // not due yet
    foreach ([6, 16, 61] as $try => $minutes) {
        $this->travel($minutes)->minutes();
        $this->artisan('pilot:push-needs-you');
        expect($sent)->toHaveCount($try + 2);
    }
    expect(PushDelivery::sole()->sent_at)->not->toBeNull();
    $this->travel(5)->hours();
    $this->artisan('pilot:push-needs-you');
    expect($sent)->toHaveCount(4);
});

test('it gives up after five attempts, and at once when the message is refused', function () {
    [$sam, , $project] = pushTeam();
    pushDevice($sam);
    $sent = pushService(array_fill(0, 10, 500));
    pushQuestion(pushTask($project, $sam));
    app()->terminate();
    foreach (range(1, 8) as $ignored) {
        $this->travel(241)->minutes();
        $this->artisan('pilot:push-needs-you');
    }
    expect($sent)->toHaveCount(5);

    $sent = pushService([403]);
    pushQuestion(pushTask($project, $sam));
    app()->terminate();
    $this->travel(1)->hours();
    $this->artisan('pilot:push-needs-you');
    expect($sent)->toHaveCount(1);
});

test('news that was dealt with before a retry is dropped', function () {
    [$sam, , $project] = pushTeam();
    pushDevice($sam);
    $sent = pushService([503]);
    $task = pushTask($project, $sam, Task::STATUS_PLAN_READY);
    app()->terminate();
    $task->update(['status' => Task::STATUS_IMPLEMENTING]);
    app()->terminate();
    $this->travel(10)->minutes();
    $this->artisan('pilot:push-needs-you');
    expect($sent)->toHaveCount(1);
});

test('two processes noticing the same thing send it once', function () {
    [$sam, , $project] = pushTeam();
    pushDevice($sam);
    $messages = new ArrayObject;
    // The second process gets as far as sending while the first is still waiting for the push service.
    app()->bind(PushSender::class, fn () => new class($messages) extends PushSender
    {
        public function __construct(private readonly ArrayObject $messages) {}

        public function send(PushDevice $device, array $message): string
        {
            $this->messages[] = $message;
            if (count($this->messages) === 1) {
                app()->forgetInstance(TaskPushes::class);
                app(TaskPushes::class)->run();
            }

            return PushSender::SENT;
        }
    });
    app()->forgetInstance(TaskPushes::class);
    pushQuestion(pushTask($project, $sam));
    app()->terminate();
    expect($messages)->toHaveCount(1);
});

/** A push service that answers with $outcome, after $during has happened while Pilot waited for it. */
function slowPushService(string $outcome, Closure $during): ArrayObject
{
    $messages = new ArrayObject;
    app()->bind(PushSender::class, fn () => new class($messages, $outcome, $during) extends PushSender
    {
        public function __construct(private readonly ArrayObject $messages, private readonly string $outcome, private readonly Closure $during) {}

        public function send(PushDevice $device, array $message): string
        {
            $this->messages[] = $message;
            if (count($this->messages) > 1) {
                return PushSender::SENT;
            }

            ($this->during)($device);

            return $this->outcome;
        }
    });
    app()->forgetInstance(TaskPushes::class);

    return $messages;
}

test('an older attempt that ends late can\'t change what newer news recorded', function (string $outcome) {
    [$sam, , $project] = pushTeam();
    pushDevice($sam);
    $task = pushTask($project, $sam, Task::STATUS_PLAN_READY);
    $newer = null;
    $messages = slowPushService($outcome, function () use ($task, &$newer) {
        // The plan is dealt with and Pilot asks a question, which another process tells the device about first.
        $task->fresh()->update(['status' => Task::STATUS_PLANNING]);
        pushQuestion($task);
        app()->forgetInstance(TaskPushes::class);
        app(TaskPushes::class)->run();
        $newer = PushDelivery::sole()->getAttributes();
    });
    app(TaskPushes::class)->run();

    expect(array_column($messages->getArrayCopy(), 'title'))->toBe(['Plan to review', 'Reply from Pilot to read'])
        ->and(PushDelivery::sole()->getAttributes())->toBe($newer);
    $this->travel(10)->minutes();
    app(TaskPushes::class)->run();
    expect($messages)->toHaveCount(2);
})->with([PushSender::SENT, PushSender::LATER, PushSender::REFUSED, PushSender::GONE]);

test('an attempt that outlives its claim can\'t undo the one that replaced it', function () {
    [$sam, , $project] = pushTeam();
    pushDevice($sam);
    pushQuestion(pushTask($project, $sam));
    $messages = slowPushService(PushSender::LATER, function () {
        test()->travel(3)->minutes();
        app()->forgetInstance(TaskPushes::class);
        app(TaskPushes::class)->run();
    });
    app(TaskPushes::class)->run();

    expect($messages)->toHaveCount(2)->and(PushDelivery::sole())->attempts->toBe(2)->retry_at->toBeNull()->sent_at->not->toBeNull();
});

test('an attempt whose process stopped is taken up again, but not for ever', function () {
    [$sam, , $project] = pushTeam();
    pushDevice($sam);
    pushQuestion(pushTask($project, $sam));
    $messages = pushMessages();
    app(TaskPushes::class)->run();
    foreach (range(1, 8) as $ignored) {
        // As a process leaves it when it is stopped between claiming and hearing back.
        PushDelivery::query()->update(['sent_at' => null, 'retry_at' => now()->subSecond()]);
        app(TaskPushes::class)->run();
    }
    expect($messages)->toHaveCount(5);
});

test('a late "expired" about an old subscription leaves the renewed one working', function () {
    [$sam] = pushTeam();
    $device = pushDevice($sam);
    $old = PushDevice::find($device->id);
    $device->update(['endpoint' => 'https://fcm.googleapis.com/send/new', 'endpoint_hash' => hash('sha256', 'https://fcm.googleapis.com/send/new')]);
    pushService([410]);
    app(PushSender::class)->send($old, ['tag' => 'x']);
    expect($device->fresh()->stopped_at)->toBeNull();

    // Nor does it turn a signed-out device, which signing in resumes, into something else.
    $device->fresh()->stop(PushDevice::SIGNED_OUT);
    $device->fresh()->stop(PushDevice::EXPIRED);
    expect($device->fresh()->stopped_because)->toBe(PushDevice::SIGNED_OUT);
});

test('nothing is sent to a device that stopped being this person\'s after the task was looked at', function (Closure $change) {
    [$sam, $organisation, $project] = pushTeam();
    $alex = pushTeammate($organisation);
    $device = pushDevice($sam);
    pushQuestion($task = pushTask($project, $sam));
    $messages = pushMessages();

    // It happens just before the lock, after everything has been read once.
    $done = false;
    DB::listen(function ($query) use (&$done, $change, $device, $sam, $alex, $organisation) {
        if (! $done && str_starts_with($query->sql, 'select') && str_contains($query->sql, 'push_devices')) {
            $done = true;
            $change($device->fresh(), $sam, $alex, $organisation);
        }
    });
    $tell = new ReflectionMethod(TaskPushes::class, 'tell');
    $tell->invoke(app(TaskPushes::class), $task->fresh());

    expect($done)->toBeTrue()->and($messages)->toHaveCount(0);
})->with([
    'removed' => [fn (PushDevice $device) => $device->delete()],
    'signed out' => [fn (PushDevice $device) => $device->stop(PushDevice::SIGNED_OUT)],
    'expired' => [fn (PushDevice $device) => $device->stop(PushDevice::EXPIRED)],
    'taken over by someone else' => [fn (PushDevice $device, User $sam, User $alex) => $device->update(['user_id' => $alex->id])],
    'team left' => [fn (PushDevice $device, User $sam, User $alex, Organisation $organisation) => $organisation->members()->detach($sam->id)],
    'team muted' => [fn (PushDevice $device, User $sam, User $alex, Organisation $organisation) => $organisation->members()->updateExistingPivot($sam->id, ['push_muted' => true])],
    'account blocked' => [fn (PushDevice $device, User $sam) => $sam->forceFill(['blocked_at' => now()])->saveQuietly()],
]);

test('the count follows a switch changed since the person was loaded', function () {
    [$sam, , $project] = pushTeam();
    pushQuestion(pushTask($project, $sam));
    $loaded = User::find($sam->id);
    expect(app(NotificationBadge::class)->current($loaded)['count'])->toBe(1);
    $sam->update(['app_badge' => false]);
    expect(app(NotificationBadge::class)->current($loaded))->toMatchArray(['count' => 0, 'version' => 3]);
});

test('devices made for an earlier key are left alone until their browser registers again', function () {
    [$sam, , $project] = pushTeam();
    pushDevice($sam, 'one', ['vapid_key' => 'an-earlier-key']);
    $sent = pushService();
    pushQuestion(pushTask($project, $sam));
    app()->terminate();
    expect($sent)->toHaveCount(0);
});

// ── Settings, worker and manifest ──

test('the settings page shows this device, the others, the switches and the teams', function () {
    [$sam, $organisation] = pushTeam();
    $second = Organisation::factory()->create(['name' => 'Beta', 'personal' => false]);
    $second->members()->attach($sam->id, ['role' => OrganisationRole::Owner]);

    $this->actingAs($sam)->get(route('settings.notifications'))->assertOk()
        ->assertSee('data-push-state="install"', false)->assertDontSee('data-registered', false)->assertDontSee('Your devices');

    $device = pushDevice($sam);
    $phone = pushDevice($sam, 'phone', ['name' => 'Safari on iPhone']);
    $this->withCookie(PushDevices::COOKIE, (string) $device->id)->get(route('settings.notifications'))->assertOk()
        ->assertSee('data-registered', false)->assertSee('Safari on iPhone')->assertSee('This device · Last used')
        ->assertSee('name="push_when_needed"', false)->assertSee('name="email_when_needed"', false)
        ->assertSee("teams[{$second->id}]", false)
        ->assertDontSee(config('pilot.push.private_key'), false);

    $this->delete(route('push.device.destroy', $phone->id))->assertRedirect(route('settings.notifications'));
    expect(PushDevice::sole()->id)->toBe($device->id);

    $this->put(route('settings.notifications.update'), ['push_failures' => '1', 'email_failures' => '1']);
    expect($sam->fresh())->push_failures->toBeTrue()->push_when_needed->toBeFalse()->email_when_needed->toBeFalse();
});

test('a test notification goes to this device only and says how it went', function () {
    [$sam] = pushTeam();
    $device = pushDevice($sam);
    pushDevice($sam, 'phone');
    $sent = pushService([201, 503, 410]);
    $this->actingAs($sam)->postJson(route('push.test'))->assertUnprocessable();
    $this->withCookie(PushDevices::COOKIE, (string) $device->id);

    $this->postJson(route('push.test'))->assertOk();
    $this->postJson(route('push.test'))->assertStatus(503);
    $this->postJson(route('push.test'))->assertUnprocessable();
    expect($sent)->toHaveCount(3)->and((string) $sent[0]->getUri())->toEndWith('/one');
});

test('push routes need a signed-in person', function () {
    $this->getJson(route('push.state'))->assertUnauthorized();
    $this->postJson(route('push.device'), pushSubscription())->assertUnauthorized();
    $this->postJson(route('push.test'))->assertUnauthorized();
});

test('the worker is served from the root without a session, and signed-out pages clear the icon', function () {
    $worker = $this->get('/service-worker.js')->assertOk()->assertHeader('Content-Type', 'text/javascript; charset=utf-8');
    expect($worker->headers->getCookies())->toBe([])->and($worker->getContent())->toContain('"name":"Lifna Pilot"');

    expect($this->get('/login')->getContent())->toMatch('/data-lifna-notifications[^>]*>\s*\{\}/');
});

test('the app keeps the identity browsers gave it before its manifest named one', function () {
    $manifest = json_decode(file_get_contents(public_path('site.webmanifest')), true);
    expect($manifest)->id->toBe('/dashboard')->start_url->toBe('/dashboard')->display->toBe('standalone');
    foreach ([...$manifest['icons'], ['src' => '/images/pilot-badge-96.png', 'sizes' => '96x96']] as $icon) {
        [$width, $height] = getimagesize(public_path($icon['src']));
        expect("{$width}x{$height}")->toBe($icon['sizes']);
    }
});

test('devices get names people recognise', function (string $agent, bool $touch, string $name) {
    expect(DeviceName::from($agent, $touch))->toBe($name);
})->with([
    ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Safari/605.1.15', true, 'Safari on iPad'],
    ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Safari/605.1.15', false, 'Safari on Mac'],
    ['Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Mobile Safari/537.36', true, 'Chrome on Android'],
    ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Safari/537.36 Edg/143.0.0.0', false, 'Edge on Windows'],
    ['', false, 'Browser'],
]);

test('the key command prints a pair and saves nothing', function () {
    $this->artisan('pilot:push-keys')->expectsOutputToContain('VAPID_PRIVATE_KEY=')->assertSuccessful();
});

test('a page left open can ask for its bell again, and gets what the number counts', function () {
    [$sam, $acme, $project] = pushTeam();
    $task = pushTask($project, $sam);

    $this->actingAs($sam)->get(route('needs-you', $acme))->assertOk()->assertSee('Nothing needs you')->assertHeader('Cache-Control', 'no-store, private');

    // Pilot asks something while the page stays open.
    pushQuestion($task);
    $this->get(route('needs-you', $acme))->assertSee('1 task needs you')->assertSee('Secret basket fix')->assertSee('Reply from Pilot to read');
    expect(app(NotificationBadge::class)->current($sam)['count'])->toBe(1);
    $this->get(route('settings.notifications'))->assertSee('data-bell="'.route('needs-you', $acme, absolute: false).'"', false);
});

test('the bell can\'t be asked for about a team the person isn\'t in', function () {
    [$sam] = pushTeam();
    [$alex, $other, $project] = pushTeam(name: 'Other');
    pushQuestion(pushTask($project, $alex));

    $this->actingAs($sam)->get(route('needs-you', $other))->assertNotFound()->assertDontSee('Secret basket fix');
    auth()->logout();
    $this->get(route('needs-you', $other))->assertRedirect(route('login'));
});

test('the bell lists what waits in every team, under its name, and matches the number', function () {
    [$sam, $acme, $project] = pushTeam();
    $other = Organisation::factory()->create(['name' => 'Westbrook']);
    $other->members()->attach($sam->id, ['role' => OrganisationRole::Developer]);
    pushQuestion(pushTask(pushProject($other), $sam, extra: ['title' => 'Contact form']));

    // The page itself and what it asks for later say the same.
    foreach ([route('settings.notifications'), route('needs-you', $acme)] as $url) {
        $this->actingAs($sam)->withSession(['current_organisation_id' => $acme->id])->get($url)->assertOk()
            ->assertSee('1 task needs you')->assertSeeInOrder(['Acme', 'Nothing is waiting on you.', 'data-needs-you-team="'.$other->id.'"', 'Westbrook', 'Contact form', 'Reply from Pilot to read'], false);
    }

    pushQuestion(pushTask($project, $sam));
    $this->get(route('needs-you', $acme))->assertSee('2 tasks need you')->assertSeeInOrder(['Secret basket fix', 'Contact form']);
    expect(app(NotificationBadge::class)->current($sam)['count'])->toBe(2);

    // Muting a team takes it off both.
    $sam->organisations()->updateExistingPivot($other->id, ['push_muted' => true]);
    $this->get(route('needs-you', $acme))->assertSee('1 task needs you')->assertDontSee('Contact form')->assertDontSee('data-needs-you-team', false);
    expect(app(NotificationBadge::class)->current($sam)['count'])->toBe(1);
});

test('the bell never lists a team the person has left, or a task in their other team that isn\'t theirs to answer', function () {
    [$sam, $acme] = pushTeam();
    [$alex, $other, $project] = pushTeam(name: 'Other');
    pushQuestion(pushTask($project, $alex));

    $this->actingAs($sam)->get(route('needs-you', $acme))->assertSee('Nothing needs you')->assertDontSee('Secret basket fix');

    $other->members()->attach($sam->id, ['role' => OrganisationRole::Viewer]);
    $this->get(route('needs-you', $acme))->assertSee('Nothing needs you')->assertDontSee('Secret basket fix');

    $sam->organisations()->updateExistingPivot($other->id, ['role' => OrganisationRole::Developer]);
    $this->get(route('needs-you', $acme))->assertSee('Secret basket fix');
    $sam->organisations()->detach($other->id);
    $this->get(route('needs-you', $acme))->assertDontSee('Secret basket fix');
});
