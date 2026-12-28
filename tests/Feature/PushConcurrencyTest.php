<?php

use App\Enums\OrganisationRole;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\PushDelivery;
use App\Models\PushDevice;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\User;
use App\Services\Notifications\NotificationBadge;
use App\Services\Notifications\PushSender;
use App\Services\Notifications\PushSettings;
use App\Services\Notifications\TaskPushes;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;

/*
 * Separate processes with their own connections, against MySQL's real locks. SQLite in memory belongs to one process,
 * so there these are skipped; PushNotificationsTest covers the same rules in one process.
 */
beforeEach(function () {
    if (DB::getDriverName() !== 'mysql' || ! function_exists('pcntl_fork')) {
        $this->markTestSkipped('Needs MySQL and pcntl.');
    }

    config(['pilot.push.public_key' => 'a', 'pilot.push.private_key' => 'b']);
    // Other processes only see what is committed, so this leaves the transaction each test is wrapped in.
    DB::commit();
    // What is committed has to go again before the next test, whichever file it is in.
    RefreshDatabaseState::$migrated = false;
    $this->file = tempnam(sys_get_temp_dir(), 'push');
});

afterEach(fn () => isset($this->file) && @unlink($this->file));

/**
 * Runs every job at once in a process of its own, and returns the lines they wrote. A job is given a function that
 * writes one line.
 *
 * @return list<array<string, mixed>>
 */
function pushesAtOnce(string $file, Closure ...$jobs): array
{
    DB::disconnect();
    $start = microtime(true) + 0.3;
    $children = [];

    foreach ($jobs as $job) {
        if (($child = pcntl_fork()) === 0) {
            $write = fn (array $line) => file_put_contents($file, json_encode($line)."\n", FILE_APPEND | LOCK_EX);
            try {
                DB::reconnect();
                usleep((int) max(0, ($start - microtime(true)) * 1e6));
                $job($write);
            } catch (Throwable $e) {
                $write(['error' => $e->getMessage()]);
            }
            // Ends here without PHPUnit's own ending, which belongs to the parent.
            posix_kill(getmypid(), SIGKILL);
        }
        $children[] = $child;
    }

    foreach ($children as $child) {
        pcntl_waitpid($child, $status);
    }
    DB::reconnect();

    return array_map(fn ($line) => json_decode($line, true), file($file, FILE_IGNORE_NEW_LINES));
}

/** Looks for news as one process would, writing down what it sends. */
function lookForNews(Closure $write, string $outcome = PushSender::SENT, int $milliseconds = 60): int
{
    app()->bind(PushSender::class, fn () => new class($write, $outcome, $milliseconds) extends PushSender
    {
        public function __construct(private readonly Closure $write, private readonly string $outcome, private readonly int $milliseconds) {}

        public function send(PushDevice $device, array $message): string
        {
            ($this->write)(['title' => $message['title'], 'device' => $device->id, 'badge' => $message['badge']]);
            usleep($this->milliseconds * 1000);

            return $this->outcome;
        }
    });
    app()->forgetInstance(TaskPushes::class);

    return app(TaskPushes::class)->run();
}

function newsFor(int $tasks = 1, int $devices = 1): array
{
    $user = User::factory()->create();
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => OrganisationRole::Owner]);
    $project = Project::factory()->for($organisation)->create();
    $repository = ProjectRepository::factory()->for($project)->create();

    return [
        $user,
        collect(range(1, $tasks))->map(fn () => Task::factory()->for($project)->create(['project_repository_id' => $repository->id, 'created_by' => $user->id, 'status' => Task::STATUS_PLAN_READY])),
        collect(range(1, $devices))->map(fn ($n) => PushDevice::create(['user_id' => $user->id, 'name' => "Device {$n}", 'endpoint' => "https://fcm.googleapis.com/{$n}", 'endpoint_hash' => hash('sha256', (string) $n), 'public_key' => 'p', 'auth_token' => 'a', 'vapid_key' => app(PushSettings::class)->keyId(), 'last_used_at' => now()])),
    ];
}

test('six processes noticing the same news send it once to each device', function () {
    newsFor(tasks: 3, devices: 2);
    $sent = pushesAtOnce($this->file, ...array_fill(0, 6, fn ($write) => lookForNews($write)));

    expect(array_column($sent, 'error'))->toBe([])->and($sent)->toHaveCount(6)
        ->and(PushDelivery::whereNotNull('sent_at')->where('attempts', 1)->count())->toBe(6);
});

test('news that changes while an older message is on its way ends with the newer one recorded', function () {
    [, $tasks] = newsFor();
    $task = $tasks[0];
    $sent = pushesAtOnce($this->file,
        fn ($write) => lookForNews($write, PushSender::LATER, 900),
        function ($write) use ($task) {
            usleep(300_000);
            DB::table('tasks')->where('id', $task->id)->update(['status' => Task::STATUS_PLANNING]);
            DB::table('task_messages')->insert(['task_id' => $task->id, 'role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_COMPLETE, 'body' => 'Which page?', 'created_at' => now(), 'updated_at' => now()]);
            lookForNews($write);
        },
    );

    expect(array_column($sent, 'title'))->toBe(['Plan to review', 'Reply from Pilot to read'])
        ->and(PushDelivery::sole())->attempts->toBe(1)->retry_at->toBeNull()->sent_at->not->toBeNull();
    expect(lookForNews(fn () => null))->toBe(0);
});

test('a device removed or signed out while others are sending gets nothing more and breaks nothing', function () {
    [$user, , $devices] = newsFor(tasks: 6, devices: 2);
    $sent = pushesAtOnce($this->file,
        fn ($write) => lookForNews($write, milliseconds: 100),
        fn ($write) => lookForNews($write, milliseconds: 100),
        function ($write) use ($devices) {
            usleep(150_000);
            PushDevice::find($devices[0]->id)->delete();
            PushDevice::find($devices[1]->id)->stop(PushDevice::SIGNED_OUT);
            $write(['ended' => true]);
        },
    );

    expect(array_column($sent, 'error'))->toBe([]);
    $ended = array_search(true, array_map(fn ($line) => isset($line['ended']), $sent), true);
    // At most the one message each process had already claimed when the devices went.
    expect(count($sent) - $ended - 1)->toBeLessThanOrEqual(2)
        ->and(PushDelivery::where('push_device_id', $devices[0]->id)->count())->toBe(0);
});

test('counts taken while tasks change never give one version two numbers, and end on the right one', function () {
    [$user, $tasks] = newsFor(tasks: 8);
    $count = function ($write) use ($user) {
        foreach (range(1, 25) as $ignored) {
            $write(app(NotificationBadge::class)->current($user));
        }
    };
    $finish = fn (int $from) => function () use ($tasks, $from) {
        foreach ($tasks->slice($from, 3) as $task) {
            usleep(20_000);
            DB::table('tasks')->where('id', $task->id)->update(['status' => Task::STATUS_MERGED]);
        }
    };
    $seen = collect(pushesAtOnce($this->file, $count, $count, $count, $finish(0), $finish(3)));

    expect($seen->pluck('error')->filter()->all())->toBe([])
        ->and($seen->groupBy('version')->every(fn ($same) => $same->pluck('count')->unique()->count() === 1))->toBeTrue()
        ->and($seen->pluck('stream')->unique())->toHaveCount(1);
    // Tasks only finish here, so a later version is never a higher number.
    $byVersion = $seen->unique('version')->sortBy('version')->pluck('count')->values()->all();
    $descending = $byVersion;
    rsort($descending);
    expect($byVersion)->toBe($descending)->and(app(NotificationBadge::class)->current($user)['count'])->toBe(2);
});
