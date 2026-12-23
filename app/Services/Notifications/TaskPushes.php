<?php

namespace App\Services\Notifications;

use App\Models\Organisation;
use App\Models\PushDelivery;
use App\Models\PushDevice;
use App\Models\Task;
use App\Models\User;
use App\Services\Repositories\RepositoryAccess;
use App\Services\Tasks\TaskAttention;
use App\Services\Tasks\TaskWorkspace;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Tells people's devices when a task starts needing them. What needs whom is TaskAttention's answer, the same one behind
 * the bell, the Overview and the emails; this only decides who is told, and makes sure each is told once.
 *
 * Changes are noticed as tasks are saved and dealt with after the response, like Pilot's other background work, so no
 * queue worker is needed. The scheduled run picks up anything missed and tries failed sends again.
 */
class TaskPushes
{
    /** Minutes to wait after each failed attempt. After the last the person still has the bell and the email. */
    private const RETRY_AFTER = [5, 15, 60, 240];

    /** A claimed send that never reported back (the process was stopped) may be tried again after this. */
    private const CLAIM_MINUTES = 2;

    /** A stop was somebody's own choice, so it isn't news. An unreadable ticket would be news about every task at once. */
    private const NOT_PUSHED = ['stopped', TaskAttention::JIRA_UNREADABLE];

    /** @var array<int, true> */
    private array $changed = [];

    public function __construct(
        private readonly TaskAttention $attention,
        private readonly TaskWorkspace $workspace,
        private readonly RepositoryAccess $access,
        private readonly NotificationBadge $badge,
        private readonly PushSettings $settings,
        private readonly PushSender $sender,
    ) {}

    /** Called as a task or its conversation is saved. Costs nothing until the response has gone. */
    public function noticed(?int $taskId): void
    {
        if ($taskId === null || ! $this->settings->enabled()) {
            return;
        }

        // Added while the app is finishing, it still runs last, so work done after the response is told about too.
        if ($this->changed === []) {
            app()->terminating(fn () => $this->flush());
        }

        $this->changed[$taskId] = true;
    }

    public function flush(): void
    {
        $ids = array_keys($this->changed);
        $this->changed = [];

        foreach ($ids as $id) {
            $task = RepositoryAccess::unrestricted(fn () => $this->tasks()->find($id));
            $task && $this->tell($task);
        }
    }

    /** The scheduled run. */
    public function run(): int
    {
        if (! $this->settings->enabled() || PushDevice::query()->active()->doesntExist()) {
            return 0;
        }

        $sent = 0;
        $this->tasks()->pickedUp()->notArchived()->openWork()
            ->chunkById(200, function (Collection $tasks) use (&$sent) {
                foreach ($tasks as $task) {
                    $sent += $this->tell($task);
                }
            });

        return $sent;
    }

    /** Someone added a person to a task or mentioned them. Sent once, with no second try: the email says the same. */
    public function shared(Task $task, User $by, User $person, bool $added): void
    {
        if (! $this->settings->enabled() || ! $person->push_review_requests || ! $this->mayHear($person, $task)) {
            return;
        }

        try {
            foreach ($this->devices(collect([$person])) as $device) {
                // The one message covers whatever the task already needs, so the next run doesn't repeat it.
                $this->catchUp($device, $task);
                $this->sender->send($device, $this->message($person, $task, $added ? "{$by->name} added you to a task" : "{$by->name} mentioned you"));
            }
        } catch (Throwable $e) {
            Log::warning('Could not send a push notification about a shared task', ['task_id' => $task->id, 'error' => $e->getMessage()]);
        }
    }

    /** Counts what is waiting now as already told: a device that has just been turned on starts from here. */
    public function catchUp(PushDevice $device, ?Task $only = null): void
    {
        $this->holding($device, function (PushDevice $device) use ($only) {
            $user = $device->user;
            $waiting = RepositoryAccess::asViewer($user, fn () => $only
                ? $this->attention->forUser($user, $this->tasks()->whereKey($only->id)->get())->where('mine', true)
                : $user->organisations()->get()->flatMap(fn (Organisation $organisation) => $this->workspace->items($user, $organisation, TaskWorkspace::FEEDBACK)));

            foreach ($waiting as $item) {
                PushDelivery::query()->updateOrCreate(
                    ['push_device_id' => $device->id, 'task_id' => $item['task']->id],
                    // Without a claim, so an attempt still under way has nothing left to write to.
                    ['key' => $this->key($item['state']), 'claim' => null, 'attempts' => 0, 'retry_at' => null, 'sent_at' => now()],
                );
            }
        });
    }

    /** @return int messages sent */
    private function tell(Task $task): int
    {
        $sent = 0;

        // Whatever goes wrong here, the change to the task has been made and nothing about it may fail.
        try {
            $told = PushDelivery::query()->where('task_id', $task->id)->get()->keyBy('push_device_id');
            $needs = $this->people($task)->map(fn (User $person) => $this->needs($person, $task));
            $devices = PushDevice::query()->active()
                ->where(fn ($query) => $query->whereIn('user_id', $needs->filter()->keys())->orWhereIn('id', $told->keys()))->orderBy('id')->get();

            foreach ($devices as $device) {
                // Most of the time there is nothing to do, and this says so without holding anything up.
                if ($this->settled($told->get($device->id), $needs->get($device->user_id))) {
                    continue;
                }

                $claimed = $this->holding($device, fn (PushDevice $device) => $this->claim($device, $task->id));
                $sent += (int) ($claimed && $this->deliver(...$claimed));
            }
        } catch (Throwable $e) {
            Log::warning('Could not send push notifications about a task', ['task_id' => $task->id, 'error' => $e->getMessage()]);
        }

        return $sent;
    }

    /** @return Collection<int, User> everyone on the task, by id */
    private function people(Task $task): Collection
    {
        return collect([$task->creator, $task->planReviewer, $task->tester, ...$task->collaborators])->filter()->keyBy('id');
    }

    /** What the task needs from this person, or null when it needs nothing or isn't theirs to hear about. */
    private function needs(User $person, Task $task): ?array
    {
        if ($task->isArchived() || $task->isWaitingForPickup() || ! $this->mayHear($person, $task)) {
            return null;
        }

        $item = RepositoryAccess::asViewer($person, fn () => $this->attention->forUser($person, collect([$task]))->first());

        return $item && $item['mine'] ? $item['state'] : null;
    }

    /** @param  array<string, mixed>|null  $state */
    private function settled(?PushDelivery $delivery, ?array $state): bool
    {
        if (! $delivery || ! $state) {
            return $delivery === null && $state === null;
        }

        return $delivery->key === $this->key($state)
            && ($delivery->sent_at !== null || $delivery->retry_at?->isFuture() || $delivery->attempts > count(self::RETRY_AFTER));
    }

    /**
     * Runs $work while no other process can change what this device was told. Everything it reads is read after the
     * lock, so of two processes the later one always sees the later state. Nothing in it may call another service.
     *
     * Null when the device was removed, paused, or taken over by someone else in the meantime.
     */
    private function holding(PushDevice $device, callable $work): mixed
    {
        return DB::transaction(function () use ($device, $work) {
            $mine = PushDevice::query()->active()->whereKey($device->id)->where('user_id', $device->user_id);
            // An update first, because SQLite has no row locks: a transaction that starts by reading there fails if it later writes.
            $mine->clone()->toBase()->update(['updated_at' => now()]);
            $held = $mine->lockForUpdate()->first();

            return $held ? $work($held) : null;
        });
    }

    /**
     * Takes the right to send this device what the task needs now, or returns null when there is nothing to send: it
     * was sent, another process is sending it, it isn't due another try, or the person didn't ask for it.
     *
     * @return array{PushDevice, PushDelivery, Task, string}|null
     */
    private function claim(PushDevice $device, int $taskId): ?array
    {
        $row = PushDelivery::query()->where('push_device_id', $device->id)->where('task_id', $taskId);
        $task = RepositoryAccess::unrestricted(fn () => $this->tasks()->find($taskId));
        $person = $task ? $this->people($task)->get($device->user_id) : null;
        $state = $person ? $this->needs($person, $task) : null;

        if (! $state) {
            // Over for this person, so if it comes back the same way later that is news again.
            $row->delete();

            return null;
        }

        $delivery = $row->first();

        if ($delivery && $this->settled($delivery, $state)) {
            return null;
        }

        $key = $this->key($state);
        // Work that was already waiting a day when Pilot first looked isn't news, as with email.
        $wanted = $this->wants($person, $task, $state['reason']) && $task->updated_at->gte(now()->subDay());

        $delivery = PushDelivery::query()->updateOrCreate(['push_device_id' => $device->id, 'task_id' => $taskId], [
            'key' => $key,
            'claim' => (string) Str::ulid(),
            'attempts' => $delivery?->key === $key ? $delivery->attempts + 1 : 1,
            'retry_at' => $wanted ? now()->addMinutes(self::CLAIM_MINUTES) : null,
            'sent_at' => $wanted ? null : now(),
        ]);

        return $wanted ? [$device, $delivery, $task, $state['label']] : null;
    }

    private function deliver(PushDevice $device, PushDelivery $delivery, Task $task, string $title): bool
    {
        $outcome = $this->sender->send($device, $this->message($device->user, $task, $title));
        $wait = $outcome === PushSender::LATER ? self::RETRY_AFTER[$delivery->attempts - 1] ?? null : null;

        // Only while this attempt is still the latest. Newer news, a catch-up or another try may have taken over while
        // the push service was answering, and what they recorded stands. Refused won't change by trying again.
        PushDelivery::query()->whereKey($delivery->id)->where('claim', $delivery->claim)
            ->update($wait ? ['retry_at' => now()->addMinutes($wait)] : ['sent_at' => now(), 'retry_at' => null]);

        return $outcome === PushSender::SENT;
    }

    /**
     * Whether the person asked to be told about this. The same four switches as email, and the same people: those on the
     * task, with failures going to whoever picked it up. A plan or a test someone was asked to do is a request.
     */
    private function wants(User $person, Task $task, string $reason): bool
    {
        if (in_array($reason, self::NOT_PUSHED, true)) {
            return false;
        }

        $kind = TaskAttention::kind($task, $reason);

        return $person->{'push_'.$kind} && ($kind !== 'failures' || $task->created_by === $person->id);
    }

    private function mayHear(User $person, Task $task): bool
    {
        $membership = $person->organisations()->whereKey($task->project->organisation_id)->first()?->membership;

        return $membership !== null && ! $membership->push_muted && NotificationBadge::mayHear($person) && $this->access->canSeeTask($person, $task);
    }

    /** @return array{title: string, body: string, tag: string, url: string, badge: array{stream: string, version: int, count: int}} */
    private function message(User $person, Task $task, string $title): array
    {
        $team = $task->project->organisation->name;

        return [
            'title' => $title,
            // Lock screens are public, so the task isn't named unless the person chose that.
            'body' => mb_strimwidth($person->push_task_names ? "{$task->title} · {$team}" : "Open Pilot to see the task in {$team}.", 0, 200, '…'),
            'tag' => "task-{$task->id}",
            'url' => route('projects.tasks.show', [$task->project_id, $task], absolute: false),
            // Counted as late as possible, so the icon is right when the message lands.
            'badge' => $this->badge->current($person),
        ];
    }

    /** @param  array<string, mixed>  $state */
    private function key(array $state): string
    {
        // Long keys list reviewers; only whether it changed matters.
        return hash('sha256', (string) $state['key']);
    }

    /**
     * @param  Collection<int, User>  $people
     * @return Collection<int, PushDevice>
     */
    private function devices(Collection $people): Collection
    {
        return PushDevice::query()->active()->whereIn('user_id', $people->pluck('id'))->with('user')->orderBy('id')->get();
    }

    private function tasks()
    {
        return Task::query()->whereHas('project.organisation')->with('latestMessage:id,task_id,role,status,error,questions', 'planReviewer', 'tester', 'project.organisation', 'creator', 'collaborators');
    }
}
