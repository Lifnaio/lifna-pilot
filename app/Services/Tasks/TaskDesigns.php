<?php

namespace App\Services\Tasks;

use App\Models\FigmaConnection;
use App\Models\Task;
use App\Models\TaskDesign;
use App\Models\TaskDesignSnapshot;
use App\Models\TaskMessage;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Figma\FigmaClient;
use App\Services\Figma\FigmaConnectionService;
use App\Services\Figma\FigmaException;
use App\Services\Figma\FigmaLink;
use App\Services\Figma\FigmaNeedsReconnect;
use App\Services\Figma\FigmaNoAccess;
use App\Services\Figma\FigmaPaused;
use App\Services\Figma\FigmaSpec;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Figma frames on a task: adding, opening and removing them. Each is read once with the account of whoever added it, and
 * Pilot keeps a copy that everyone on the task sees, so teammates don't need Figma and viewers' few reads go a long way.
 */
class TaskDesigns
{
    /** Each one is a picture the agent looks at, so a task holds the frames for one piece of work, not a whole file. */
    public const LIMIT = 12;

    public const UNREACHABLE = 'Figma could not be reached. Please try again.';

    private const FRAME_LINK = 'That link is for a whole Figma file. In Figma, right-click the frame, choose Copy/Paste as, then Copy link to selection.';

    // Longest side of a saved picture. Sharper than the frame itself for a phone or a page, and small enough to send to the agent.
    private const LONGEST_SIDE = 3000;

    public function __construct(
        private readonly FigmaClient $figma,
        private readonly FigmaConnectionService $connections,
        private readonly ChatImages $images,
        private readonly AuditLogger $audit,
    ) {}

    public function isAvailable(): bool
    {
        return $this->figma->isConfigured();
    }

    /**
     * Remembers links to frames in a ticket, a description or a message. Nothing is opened here: that waits until the agent
     * needs it or someone asks, because Figma may be slow and a viewer has few reads.
     */
    public function note(Task $task, string $text, ?User $by, string $source = TaskDesign::SOURCE_LINK, ?TaskMessage $message = null): void
    {
        if (! $this->isAvailable()) {
            return;
        }

        $room = self::LIMIT - $task->designs()->onTask()->count();

        foreach (FigmaLink::findIn($text) as $link) {
            if ($room <= 0) {
                return;
            }
            if ($this->existing($task, $link->fileKey, $link->nodeId)) {
                continue;
            }

            $task->designs()->create([
                'user_id' => $by?->id, 'task_message_id' => $message?->id, 'file_key' => $link->fileKey, 'node_id' => $link->nodeId,
                'source' => $source, 'status' => TaskDesign::STATUS_UNREAD, 'attached_at' => now(),
            ]);
            $room--;
        }
    }

    /**
     * Opens a pasted link so the person can see it in the message box before they send it.
     *
     * @throws InvalidArgumentException|FigmaException|RequestException|ConnectionException
     */
    public function preview(Task $task, User $user, string $url): TaskDesign
    {
        $link = FigmaLink::parse($url) ?? throw new InvalidArgumentException('That isn\'t a link to a Figma design.');

        if ($link->nodeId === null) {
            throw new InvalidArgumentException(self::FRAME_LINK);
        }

        $connection = $this->connections->for($user) ?? throw new FigmaNeedsReconnect('Connect your Figma account to show this design here.');

        // Pasted and never sent: nobody else has seen these, so they don't outlast the day.
        TaskDesign::query()->whereNull('attached_at')->whereNull('removed_at')->whereNull('task_message_id')
            ->where('created_at', '<', now()->subDay())->limit(50)->get()->each->delete();

        $design = $task->designs()->create([
            'user_id' => $user->id, 'file_key' => $link->fileKey, 'node_id' => $link->nodeId,
            'source' => TaskDesign::SOURCE_LINK, 'status' => TaskDesign::STATUS_UNREAD,
        ]);

        try {
            $this->read(collect([$design]), $connection);
        } catch (\Throwable $e) {
            $design->delete();

            throw $e;
        }

        return $design->refresh();
    }

    /** @throws InvalidArgumentException|FigmaException|RequestException|ConnectionException */
    public function add(Task $task, User $user, string $url): TaskDesign
    {
        return $this->put($this->preview($task, $user, $url), $user);
    }

    /**
     * Puts the designs in someone's message box on the message they have just written. On one that waits its turn they
     * wait too, and join the task when it goes.
     *
     * @param  list<int>  $ids
     */
    public function attach(TaskMessage $message, User $user, array $ids): void
    {
        // Only their own, from this task's message box: an id alone doesn't bring in a design from anywhere else.
        $drafts = $message->task->designs()->whereNull('attached_at')->whereNull('removed_at')->whereNull('task_message_id')
            ->where('user_id', $user->id)->whereKey($ids)->get();

        foreach ($drafts as $design) {
            if ($message->isWaiting()) {
                $design->update(['task_message_id' => $message->id]);
            } else {
                $this->put($design, $user, $message);
            }
        }
    }

    /** A message that waited has gone, so its designs and links are part of the task now. */
    public function settle(TaskMessage $waiting, TaskMessage $sent): void
    {
        foreach ($waiting->attachedDesigns()->with('user')->get() as $design) {
            $this->put($design, $design->user, $sent);
        }

        $this->note($sent->task, (string) $sent->body, $sent->user, message: $sent);
    }

    /** Back to its author's message box, with the message they took back. */
    public function takeBack(TaskMessage $waiting): void
    {
        $waiting->attachedDesigns()->update(['task_message_id' => null, 'created_at' => now()]);
    }

    public function remove(TaskDesign $design, User $user): void
    {
        $task = $design->task;
        $this->audit->record($task->project->organisation, $user, 'task.design_removed', $task, ['design' => $design->label(), 'file' => $design->file_key]);
        $design->update(['removed_at' => now()]);

        // A plan already written from it is still approved and built from the picture it shows, so that copy stays until the task ends.
        $this->forgetUnused($design);
        if (! $design->snapshots()->exists()) {
            $design->delete();
        }
    }

    /** Deletes every copy once the task has ended, as with screenshots. */
    public function removeFor(Task $task): void
    {
        $task->designs()->get()->each->delete();
    }

    /**
     * Opens the task's designs nobody has been able to open, with this person's account, which from then on reads them.
     *
     * @return string|null what went wrong, for the person who asked
     */
    public function openWith(Task $task, User $user): ?string
    {
        $connection = $this->connections->for($user);
        $designs = $task->designs()->onTask()->where('status', '!=', TaskDesign::STATUS_OK)->get();

        return $connection ? $this->open($designs, $connection) : 'Connect your Figma account first.';
    }

    /**
     * Opens what was linked but not read yet, just before the agent needs it, with the account of whoever added it. A ticket
     * planned ahead waits until someone picks it up: until then nobody has asked for it to be opened as them.
     */
    public function openPending(Task $task): void
    {
        if (! $this->isAvailable() || $task->isWaitingForPickup()) {
            return;
        }

        $task->designs()->onTask()->where('status', TaskDesign::STATUS_UNREAD)->with('user')->get()->groupBy('user_id')
            ->each(function (Collection $designs) use ($task) {
                $user = $designs->first()->user;
                $connection = $user?->can('chat', $task) ? $this->connections->for($user) : null;

                if ($connection && ! $connection->isPaused()) {
                    $this->open($designs, $connection);
                }
            });
    }

    /**
     * Reads frames from one or more files and saves a copy of each that looks different from the last one.
     *
     * @param  Collection<int, TaskDesign>  $designs
     * @param  array{version: ?string, edited_at: mixed, edited_by: ?string}|null  $meta  who changed the file last, when that is known
     * @return bool whether anything new was saved
     *
     * @throws FigmaException|InvalidArgumentException|RequestException|ConnectionException
     */
    public function read(Collection $designs, FigmaConnection $connection, ?array $meta = null): bool
    {
        $saved = false;

        foreach ($designs->groupBy('file_key') as $fileKey => $group) {
            $ids = $group->pluck('node_id')->unique()->values()->all();

            try {
                $file = $this->figma->nodes($connection, $fileKey, $ids);
                // Too many layers to outline: the frames themselves say how big they are, and the picture has to do for the rest.
                $outlined = $file !== null;
                $file ??= $this->figma->nodes($connection, $fileKey, $ids, depth: 1) ?? throw new InvalidArgumentException('That Figma file is too large for Pilot to open.');
            } catch (FigmaNeedsReconnect $e) {
                $this->connections->ended($connection);

                throw $e;
            }

            $frames = [];
            foreach ($group as $design) {
                $node = $file['nodes'][$design->node_id] ?? null;
                if ($node === null) {
                    throw new FigmaNoAccess;
                }
                if (in_array($node['type'] ?? null, ['CANVAS', 'DOCUMENT'], true) || empty($node['absoluteBoundingBox']['width'])) {
                    throw new InvalidArgumentException(self::FRAME_LINK);
                }

                $spec = $outlined ? FigmaSpec::of($node) : null;
                $last = $design->snapshots()->reorder('id', 'desc')->first();
                $frames[$design->id] = ['node' => $node, 'spec' => $spec, 'last' => $last, 'same' => $spec !== null && $spec->fingerprint() === $last?->fingerprint];
            }

            $new = array_filter($frames, fn (array $frame) => ! $frame['same']);
            $pictures = $new === [] ? [] : $this->figma->images($connection, $fileKey, $group->whereIn('id', array_keys($new))->pluck('node_id')->unique()->values()->all(), $this->scale($new));

            foreach ($group as $design) {
                $frame = $frames[$design->id];
                if (! $frame['same'] && $this->save($design, $frame, $pictures, $meta)) {
                    $saved = true;
                }
                $design->update([
                    'name' => Str::limit(Str::squish((string) ($frame['node']['name'] ?? '')), 200) ?: null,
                    'file_name' => Str::limit(Str::squish($file['name']), 200) ?: null,
                    'user_id' => $connection->user_id,
                    'status' => TaskDesign::STATUS_OK,
                    'file_version' => $meta['version'] ?? $file['version'],
                    'read_at' => now(),
                    'checked_at' => now(),
                ]);
            }
        }

        return $saved;
    }

    /** @param  Collection<int, TaskDesign>  $designs */
    private function open(Collection $designs, FigmaConnection $connection): ?string
    {
        $problem = null;

        foreach ($designs->groupBy('file_key') as $group) {
            // One frame at a time only when a file's frames can't all be opened together, so one bad link doesn't hide the others.
            foreach ($group->count() > 1 ? [$group, ...$group->map(fn (TaskDesign $design) => collect([$design]))] : [$group] as $i => $batch) {
                try {
                    $this->read($batch, $connection);

                    if ($i === 0) {
                        break;
                    }
                } catch (FigmaPaused|FigmaNeedsReconnect $e) {
                    return $e->getMessage();
                } catch (FigmaNoAccess|InvalidArgumentException $e) {
                    if ($batch->count() === 1) {
                        $batch->first()->update(['status' => TaskDesign::STATUS_NO_ACCESS, 'user_id' => $connection->user_id]);
                        $problem = $e->getMessage();
                    }
                } catch (RequestException|ConnectionException $e) {
                    Log::warning('Figma design not read', ['task_id' => $batch->first()->task_id, 'error' => $e->getMessage()]);

                    return self::UNREACHABLE;
                }
            }
        }

        return $problem;
    }

    /** Puts a design on the task, or refreshes the one that is already there when it is the same frame. */
    private function put(TaskDesign $design, ?User $user, ?TaskMessage $message = null): TaskDesign
    {
        $task = $design->task;

        if ($existing = $this->existing($task, $design->file_key, $design->node_id)) {
            $new = $design->snapshots()->reorder('id', 'desc')->first();
            $last = $existing->snapshots()->reorder('id', 'desc')->first();
            if ($new && $new->fingerprint !== $last?->fingerprint) {
                $new->update(['task_design_id' => $existing->id]);
            }
            if ($design->status === TaskDesign::STATUS_OK) {
                $existing->update($design->only(['user_id', 'name', 'file_name', 'status', 'file_version', 'read_at', 'checked_at']));
            }
            $design->delete();
            $this->forgetUnused($existing);

            // The design keeps its place on the message that brought it, so a message that was nothing but this says which it means.
            if ($message && blank($message->body)) {
                $message->update(['body' => $existing->url()]);
            }

            return $existing;
        }

        if ($task->designs()->onTask()->count() >= self::LIMIT) {
            throw new InvalidArgumentException('A task can have up to '.self::LIMIT.' designs. Remove one first.');
        }

        $design->update(['attached_at' => now(), 'task_message_id' => $message?->id]);
        $this->audit->record($task->project->organisation, $user, 'task.design_added', $task, ['design' => $design->label(), 'file' => $design->file_key]);

        return $design;
    }

    private function existing(Task $task, string $fileKey, string $nodeId): ?TaskDesign
    {
        return $task->designs()->onTask()->where('file_key', $fileKey)->where('node_id', $nodeId)->first();
    }

    /**
     * @param  array{node: array<string, mixed>, spec: ?FigmaSpec, last: ?TaskDesignSnapshot}  $frame
     * @param  array<string, ?string>  $pictures
     * @param  array{version: ?string, edited_at: mixed, edited_by: ?string}|null  $meta
     */
    private function save(TaskDesign $design, array $frame, array $pictures, ?array $meta): bool
    {
        $address = $pictures[$design->node_id] ?? null;
        $bytes = $address ? $this->figma->download($address) : null;

        if ($bytes === null) {
            throw new InvalidArgumentException('Figma could not make a picture of that frame. Check it isn\'t empty or hidden.');
        }

        $image = $this->images->clean('The Figma frame', $bytes);
        $fingerprint = $frame['spec']?->fingerprint() ?? hash('sha256', $image['bytes']);

        if ($fingerprint === $frame['last']?->fingerprint) {
            return false;
        }

        $disk = ChatImages::disk() ?? throw new InvalidArgumentException('Pilot can\'t keep designs yet because its screenshot storage isn\'t set up. Ask whoever runs Pilot to check PILOT_CHAT_IMAGES_DISK.');
        $path = "designs/{$design->task->project->organisation_id}/{$design->task_id}/".Str::uuid().'.'.ChatImages::extension($image['mime_type']);

        if (! $disk->put($path, $image['bytes'], 'private')) {
            throw new \RuntimeException('The design could not be saved.');
        }

        $box = $frame['node']['absoluteBoundingBox'];
        $design->snapshots()->create([
            'fingerprint' => $fingerprint, 'path' => $path, 'mime_type' => $image['mime_type'], 'size' => strlen($image['bytes']),
            // The frame's own size, which is what people compare with, not the picture's.
            'width' => (int) round($box['width']), 'height' => (int) round($box['height'] ?? 0),
            'spec' => $frame['spec']?->text(), 'edited_by' => $meta['edited_by'] ?? null, 'edited_at' => $meta['edited_at'] ?? null,
        ]);
        $this->forgetUnused($design);

        return true;
    }

    /** Old copies go once nothing shows them: not a plan, a reply being written, or the task itself. */
    private function forgetUnused(TaskDesign $design): void
    {
        $task = $design->task;
        $used = $task->plans()->whereNotNull('designs')->get(['designs'])
            ->concat($task->messages()->whereIn('status', [TaskMessage::STATUS_PENDING, TaskMessage::STATUS_QUEUED])->whereNotNull('designs')->get(['designs']))
            ->flatMap(fn ($row) => collect($row->designs)->flatMap(fn (array $entry) => [$entry['snapshot'], $entry['kept'] ?? null]))->filter()->all();
        $latest = $design->removed_at === null ? $design->snapshots()->max('id') : null;

        $design->snapshots()->whereKeyNot([...$used, $latest ?? 0])->get()->each->delete();
    }

    /** @param  array<int, array{node: array<string, mixed>}>  $frames */
    private function scale(array $frames): float
    {
        $longest = max(array_map(fn (array $frame) => max($frame['node']['absoluteBoundingBox']['width'], $frame['node']['absoluteBoundingBox']['height'] ?? 0), $frames));

        return round(max(0.01, min(2, self::LONGEST_SIDE / $longest)), 2);
    }
}
