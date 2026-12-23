<?php

use App\Models\JiraComment;
use App\Models\JiraDelivery;
use App\Models\Organisation;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\TaskPlan;
use App\Models\User;
use App\Services\Jira\JiraCommentService;
use App\Services\Tasks\PlanService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

require_once __DIR__.'/../Support/reject-plan.php';

/*
 * Two people acting at once, for real: each side is a process of its own with its own MySQL connection, let go at the
 * same moment. SQLite has no row locks, so there these are skipped; CI runs them on MySQL.
 */

beforeEach(function () {
    if (DB::getDriverName() !== 'mysql' || ! function_exists('pcntl_fork')) {
        $this->markTestSkipped('Needs MySQL and pcntl.');
    }
    Bus::fake();
    $this->ticket = tempnam(sys_get_temp_dir(), 'ticket');
    // Other processes only see what is committed, so step out of the transaction each test is wrapped in.
    DB::commit();
});

afterEach(function () {
    if (isset($this->ticket)) {
        unlink($this->ticket);
        Organisation::query()->get()->each->forceDelete();
        User::query()->get()->each->forceDelete();
        // Laravel migrates the whole database again after a test whose transaction is gone.
        DB::beginTransaction();
    }
});

/**
 * Runs each side in its own process, all released together, and returns what each said: "ok" or why it was refused.
 * A side given as [seconds, closure] starts that much later.
 *
 * @param  array<string, Closure|array{0: float, 1: Closure}>  $sides
 * @return array<string, array{result: string, took: float}> a side that was killed is left out
 */
function atOnce(array $sides): array
{
    $dir = sys_get_temp_dir().'/race-'.bin2hex(random_bytes(6));
    mkdir($dir);
    DB::disconnect();
    $start = microtime(true) + 0.15;
    $children = [];

    foreach ($sides as $name => $side) {
        [$delay, $run] = is_array($side) ? $side : [0.0, $side];

        if (($pid = pcntl_fork()) === 0) {
            try {
                DB::reconnect();
                DB::select('select 1');
                time_sleep_until($start + $delay);
                $began = microtime(true);
                try {
                    $run();
                    $result = 'ok';
                } catch (Throwable $e) {
                    $result = $e instanceof InvalidArgumentException ? $e->getMessage() : $e::class.': '.$e->getMessage();
                }
                file_put_contents("{$dir}/{$name}", json_encode(['result' => $result, 'took' => microtime(true) - $began]));
            } finally {
                // Not exit(): the test runner's own shutdown must not run in here.
                posix_kill(getmypid(), SIGKILL);
            }
        }
        $children[] = $pid;
    }

    foreach ($children as $pid) {
        pcntl_waitpid($pid, $status);
    }
    DB::reconnect();
    $results = [];

    foreach (array_keys($sides) as $name) {
        if (is_file("{$dir}/{$name}")) {
            $results[$name] = json_decode(file_get_contents("{$dir}/{$name}"), true);
            unlink("{$dir}/{$name}");
        }
    }
    rmdir($dir);

    return $results;
}

/** SHOP-12 in Jira, as a file every process shares. $taken runs once Jira has the comment, before it answers. */
function sharedTicket(string $file, float $answersAfter = 0.0, ?Closure $taken = null): void
{
    Http::fake(['api.atlassian.com/*' => function (Request $request) use ($file, $answersAfter, $taken) {
        if ($request->method() === 'GET') {
            $comments = commentsOn($file);

            return Http::response(['total' => count($comments), 'comments' => $comments]);
        }
        $id = bin2hex(random_bytes(4));
        file_put_contents($file, json_encode(['id' => $id, 'created' => now()->toIso8601String(), 'properties' => $request->data()['properties']])."\n", FILE_APPEND | LOCK_EX);
        $taken && $taken();
        usleep((int) ($answersAfter * 1_000_000));

        return Http::response(['id' => $id], 201);
    }]);
}

/** @return list<array<string, mixed>> */
function commentsOn(string $file): array
{
    return array_map(fn (string $line) => json_decode($line, true), file($file, FILE_IGNORE_NEW_LINES));
}

/** A rejected plan with a drafted comment ready to post. */
function draftedInstead(): array
{
    [$owner, , $task, $plan] = rejectTeam();
    app(PlanService::class)->reject($plan, $owner, 'It is a setting.', comment: true);
    $task->messages()->where('status', TaskMessage::STATUS_PENDING)->delete();
    rejectReply($task, 'Here. <jira_comment>VAT is a setting.</jira_comment>');

    return [$owner, $task->fresh(), $plan->fresh(), $task->jiraComments()->sole()];
}

$post = fn (JiraComment $comment, User $owner) => fn () => app(JiraCommentService::class)->post($comment, $owner, 'VAT is a setting.');
$finish = fn (TaskPlan $plan, User $owner) => fn () => app(PlanService::class)->finishWithoutComment($plan, $owner);

test('posting and finishing without posting at the same moment never both happen', function (float $postAfter, float $finishAfter) use ($post, $finish) {
    [$owner, $task, $plan, $comment] = draftedInstead();
    sharedTicket($this->ticket, 0.05);

    $said = atOnce(['post' => [$postAfter, $post($comment, $owner)], 'finish' => [$finishAfter, $finish($plan, $owner)]]);

    $posted = $said['post']['result'] === 'ok';
    expect($said['finish']['result'] === 'ok')->toBe(! $posted)
        ->and(commentsOn($this->ticket))->toHaveCount($posted ? 1 : 0)
        ->and($task->fresh()->status)->toBe($posted ? Task::STATUS_COMMENT_POSTED : Task::STATUS_NOT_NEEDED)
        ->and($comment->fresh()->status)->toBe($posted ? JiraComment::STATUS_POSTED : JiraComment::STATUS_SUPERSEDED);
})->with(fn () => [...array_fill(0, 8, [0.0, 0.0]), ...array_map(fn (int $ms) => [0.0, $ms / 1000], [2, 4, 8, 16, 32]), ...array_map(fn (int $ms) => [$ms / 1000, 0.0], [2, 4, 8, 16])]);

test('finishing is refused at once while Jira is still answering, without waiting for it', function () use ($post, $finish) {
    [$owner, $task, $plan, $comment] = draftedInstead();
    sharedTicket($this->ticket, 1.0);

    $said = atOnce(['post' => $post($comment, $owner), 'finish' => [0.4, $finish($plan, $owner)]]);

    expect($said['post']['result'])->toBe('ok')
        ->and($said['finish']['result'])->toContain('hasn\'t confirmed')
        ->and($said['finish']['took'])->toBeLessThan(0.4)
        ->and($task->fresh()->status)->toBe(Task::STATUS_COMMENT_POSTED);
});

test('several people posting at the same moment leave one comment', function () use ($post) {
    [$owner, $task, , $comment] = draftedInstead();
    sharedTicket($this->ticket, 0.1);

    $said = atOnce(array_fill_keys(['a', 'b', 'c', 'd'], $post($comment, $owner)));

    expect(array_count_values(array_column($said, 'result'))['ok'])->toBe(1)
        ->and(commentsOn($this->ticket))->toHaveCount(1)
        ->and($task->fresh()->status)->toBe(Task::STATUS_COMMENT_POSTED);
});

test('a new plan arriving as the comment is posted keeps the task on the plan', function (float $postAfter, float $planAfter) use ($post) {
    [$owner, $task, , $comment] = draftedInstead();
    sharedTicket($this->ticket, 0.1);

    $said = atOnce(['post' => [$postAfter, $post($comment, $owner)], 'plan' => [$planAfter, fn () => rejectReply($task, '<plan>Change it after all.</plan>')]]);

    // The comment may have made it to the ticket first, and Pilot says so, but the plan is what waits for a person now.
    $posted = $said['post']['result'] === 'ok';
    expect($said['plan']['result'])->toBe('ok')
        ->and(commentsOn($this->ticket))->toHaveCount($posted ? 1 : 0)
        ->and($comment->fresh()->status)->toBe($posted ? JiraComment::STATUS_POSTED : JiraComment::STATUS_SUPERSEDED)
        ->and($task->fresh()->latestPlan()->status)->toBe(TaskPlan::STATUS_PROPOSED)
        // Posted before the plan was written, or while it was: either way the plan has the last word.
        ->and($task->fresh()->status)->toBe(Task::STATUS_PLAN_READY);
})->with([[0.0, 0.0], [0.0, 0.0], [0.0, 0.0], [0.0, 0.05], [0.0, 0.05], [0.03, 0.0]]);

test('a newer draft arriving as the older one is posted is still there to decide on', function (float $postAfter, float $draftAfter) use ($post) {
    [$owner, $task, , $comment] = draftedInstead();
    sharedTicket($this->ticket, 0.1);

    $said = atOnce(['post' => [$postAfter, $post($comment, $owner)], 'draft' => [$draftAfter, fn () => rejectReply($task, '<jira_comment>Better words.</jira_comment>')]]);

    $posted = $said['post']['result'] === 'ok';
    expect(commentsOn($this->ticket))->toHaveCount($posted ? 1 : 0)
        ->and($comment->fresh()->status)->toBe($posted ? JiraComment::STATUS_POSTED : JiraComment::STATUS_SUPERSEDED)
        ->and($task->jiraComments()->latest('id')->first()->status)->toBe(JiraComment::STATUS_PROPOSED)
        ->and($task->fresh()->status)->toBe(Task::STATUS_COMMENT_READY);
})->with([[0.0, 0.0], [0.0, 0.0], [0.0, 0.05], [0.03, 0.0]]);

test('a process that dies after Jira took the comment can be recovered from, without a second comment', function () use ($post, $finish) {
    [$owner, $task, $plan, $comment] = draftedInstead();
    sharedTicket($this->ticket, 0.0, fn () => posix_kill(getmypid(), SIGKILL));

    expect(atOnce(['post' => $post($comment, $owner)]))->toBe([])
        ->and(commentsOn($this->ticket))->toHaveCount(1)
        ->and($task->jiraDeliveries()->sole()->status)->toBe(JiraDelivery::STATUS_SENDING)
        ->and($finish($plan, $owner))->toThrow(InvalidArgumentException::class, 'hasn\'t confirmed');

    // The claim runs out, and pressing Post to Jira again finds the comment rather than sending another.
    $this->travel(3)->minutes();
    expect($finish($plan, $owner))->toThrow(InvalidArgumentException::class, 'hasn\'t confirmed');
    app(JiraCommentService::class)->post($comment, $owner, 'VAT is a setting.');

    expect(commentsOn($this->ticket))->toHaveCount(1)
        ->and($comment->fresh()->status)->toBe(JiraComment::STATUS_POSTED)
        ->and($task->fresh()->status)->toBe(Task::STATUS_COMMENT_POSTED);
});

test('a process that dies before Jira heard of a replaced draft never posts it later', function () use ($post) {
    [$owner, $task, , $comment] = draftedInstead();
    $runner = getmypid();
    Http::fake(['api.atlassian.com/*' => function (Request $request) use ($runner) {
        if ($request->method() === 'GET') {
            return Http::response(['total' => 0, 'comments' => []]);
        }
        getmypid() === $runner || posix_kill(getmypid(), SIGKILL);
        file_put_contents($this->ticket, "{}\n", FILE_APPEND);

        return Http::response(['id' => '1'], 201);
    }]);

    atOnce(['post' => $post($comment, $owner)]);
    rejectReply($task, '<plan>Change it after all.</plan>');
    expect($comment->fresh()->status)->toBe(JiraComment::STATUS_PROPOSED);

    $this->travel(3)->minutes();
    expect($post($comment->fresh(), $owner))->toThrow(InvalidArgumentException::class, 'replaced')
        ->and(commentsOn($this->ticket))->toBe([])
        ->and($comment->fresh()->status)->toBe(JiraComment::STATUS_SUPERSEDED)
        ->and($task->fresh()->status)->toBe(Task::STATUS_PLAN_READY);
});

test('only one of approving, rejecting and sending a plan back takes effect', function () {
    [$owner, , $task, $plan] = rejectTeam();
    $plans = fn () => app(PlanService::class);

    $said = atOnce([
        'approve' => fn () => $plans()->approve($plan, $owner),
        'reject' => fn () => $plans()->reject($plan, $owner),
        'comment' => fn () => $plans()->reject($plan, $owner, null, comment: true),
        'changes' => fn () => $plans()->requestChanges($plan, $owner, 'Smaller.'),
    ]);

    $won = array_keys(array_filter($said, fn (array $side) => $side['result'] === 'ok'));
    expect($won)->toHaveCount(1)
        ->and($plan->fresh()->status)->toBe(['approve' => TaskPlan::STATUS_APPROVED, 'reject' => TaskPlan::STATUS_REJECTED, 'comment' => TaskPlan::STATUS_REJECTED, 'changes' => TaskPlan::STATUS_CHANGES_REQUESTED][$won[0]])
        ->and($task->fresh()->status)->toBe(['approve' => Task::STATUS_IMPLEMENTING, 'reject' => Task::STATUS_NOT_NEEDED, 'comment' => Task::STATUS_PLANNING, 'changes' => Task::STATUS_PLANNING][$won[0]]);
})->repeat(4);
