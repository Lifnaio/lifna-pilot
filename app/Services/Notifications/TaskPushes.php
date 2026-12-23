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
use Illuminate\Support\Facades\Log;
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

    /** A stop was somebody's own choice, so it isn't news. */
    private const NOT_PUSHED = ['stopped'];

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
        $user = $device->user;
        $waiting = RepositoryAccess::asViewer($user, fn () => $only
            ? $this->attention->forUser($user, collect([$only->fresh(['latestMessage', 'planReviewer', 'tester', 'project.organisation'])]))->where('mine', true)
            : $user->organisations()->get()->flatMap(fn (Organisation $organisation) => $this->workspace->items($user, $organisation, TaskWorkspace::FEEDBACK)));

        foreach ($waiting as $item) {
            PushDelivery::query()->updateOrCreate(
                ['push_device_id' => $device->id, 'task_id' => $item['task']->id],
                ['key' => $this->key($item['state']), 'attempts' => 0, 'retry_at' => null, 'sent_at' => now()],
            );
        }
    }

    /** @return int messages sent */
    private function tell(Task $task): int
    {
        // Whatever goes wrong here, the change to the task has been made and nothing about it may fail.
        try {
            $people = collect([$task->creator, $task->planReviewer, $task->tester, ...$task->collaborators])->filter()->unique('id')->keyBy('id');
            $devices = $this->devices($people);
            // People who were taken off the task, or devices that stopped, have nothing pending on it.
            PushDelivery::query()->where('task_id', $task->id)->whereNotIn('push_device_id', $devices->pluck('id'))->delete();

            return $devices->groupBy('user_id')->sum(fn (Collection $own, int $userId) => $this->tellPerson($people[$userId], $own, $task));
        } catch (Throwable $e) {
            Log::warning('Could not send push notifications about a task', ['task_id' => $task->id, 'error' => $e->getMessage()]);

            return 0;
        }
    }

    /** @param  Collection<int, PushDevice>  $devices */
    private function tellPerson(User $person, Collection $devices, Task $task): int
    {
        $item = $this->mayHear($person, $task) && ! $task->isArchived() && ! $task->isWaitingForPickup()
            ? RepositoryAccess::asViewer($person, fn () => $this->attention->forUser($person, collect([$task]))->first())
            : null;

        if (! $item || ! $item['mine']) {
            // Over for this person, so if it comes back the same way later that is news again.
            PushDelivery::query()->where('task_id', $task->id)->whereIn('push_device_id', $devices->pluck('id'))->delete();

            return 0;
        }

        $state = $item['state'];
        $key = $this->key($state);
        // Work that was already waiting a day when Pilot first looked isn't news, as with email.
        $wanted = $this->wants($person, $task, $state['reason']) && $task->updated_at->gte(now()->subDay());
        $sent = 0;

        foreach ($devices as $device) {
            if (! ($delivery = $this->claim($device, $task, $key))) {
                continue;
            }

            if (! $wanted) {
                $delivery->update(['sent_at' => now(), 'retry_at' => null]);

                continue;
            }

            $outcome = $this->sender->send($device, $this->message($person, $task, $state['label']));
            $sent += (int) ($outcome === PushSender::SENT);

            // Refused won't change by trying again, so it is finished with as well.
            $outcome === PushSender::LATER && isset(self::RETRY_AFTER[$delivery->attempts - 1])
                ? $delivery->update(['retry_at' => now()->addMinutes(self::RETRY_AFTER[$delivery->attempts - 1])])
                : $delivery->update(['sent_at' => now(), 'retry_at' => null]);
        }

        return $sent;
    }

    /**
     * Takes the right to send this news to this device, or returns null when it has been sent, is being sent by another
     * process or isn't due another try. The database decides, so two processes at once send one message.
     */
    private function claim(PushDevice $device, Task $task, string $key): ?PushDelivery
    {
        $mine = ['push_device_id' => $device->id, 'task_id' => $task->id];
        $until = now()->addMinutes(self::CLAIM_MINUTES);
        $delivery = PushDelivery::query()->where($mine)->first();

        if (! $delivery) {
            $won = PushDelivery::query()->insertOrIgnore([...$mine, 'key' => $key, 'attempts' => 1, 'retry_at' => $until, 'created_at' => now(), 'updated_at' => now()]);

            return $won ? PushDelivery::query()->where($mine)->first() : null;
        }

        if ($delivery->key === $key && ($delivery->sent_at !== null || $delivery->retry_at?->isFuture())) {
            return null;
        }

        $attempts = $delivery->key === $key ? $delivery->attempts + 1 : 1;
        $won = PushDelivery::query()->whereKey($delivery->id)->where('key', $delivery->key)->where('attempts', $delivery->attempts)
            ->update(['key' => $key, 'attempts' => $attempts, 'retry_at' => $until, 'sent_at' => null]);

        return $won ? $delivery->refresh() : null;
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
        return Task::query()->whereHas('project.organisation')->with('latestMessage:id,task_id,role,status,error', 'planReviewer', 'tester', 'project.organisation', 'creator', 'collaborators');
    }
}
