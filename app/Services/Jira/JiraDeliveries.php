<?php

namespace App\Services\Jira;

use App\Models\JiraAppInstallation;
use App\Models\JiraConnection;
use App\Models\JiraDelivery;
use App\Models\Task;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Posts each of a task's comments to its ticket once, however many people, retries or jobs ask for it (A64). Jira has
 * no idempotency key of its own, so Pilot claims a row before it calls Jira and leaves the row's token on the comment.
 * An attempt that never heard back is looked up on the ticket before anything is posted again.
 *
 * The row also keeps the exact text and who submitted it, saved with the claim. A retry with other text can't replace
 * them until Jira is known not to have the first one.
 *
 * Lock order, here and for anything that must not contradict a delivery: the task's row, then the delivery's. No lock is
 * held while Jira is called. Call it outside a database transaction: a claim that rolls back with an error would forget
 * that Jira was asked.
 */
class JiraDeliveries
{
    /** Longer than one call to Jira can take, so a claim this old belongs to a process that died or a call that timed out. */
    public const CLAIM_SECONDS = 90;

    public function __construct(private readonly JiraClient $jira) {}

    /**
     * Posts the comment unless it is already on the ticket or being posted.
     *
     * @param  ?User  $submitter  the person whose request this is
     * @param  Closure(JiraDelivery, Task): void  $sent  saves what follows from the comment being on the ticket, in one transaction with the delivery and with the task locked. Read the text and author from the delivery: an earlier attempt's comment may be the one Jira has
     * @param  (Closure(Task, bool): void)|null  $guard  throws to refuse, with the task locked, in the transaction that claims the comment. True means an earlier attempt may already be on the ticket, so only looking for it is being asked
     * @return bool false when an attempt that may still succeed holds the comment, so nothing was sent now
     *
     * @throws JiraUnconfirmed when Jira didn't say whether it took the comment
     * @throws Throwable whatever else stopped it; it can be tried again at once
     */
    public function post(Task $task, string $name, JiraConnection|JiraAppInstallation $connection, string $cloudId, ?User $submitter, string $text, Closure $sent, ?Closure $guard = null): bool
    {
        JiraDelivery::query()->insertOrIgnore([
            'task_id' => $task->id, 'name' => $name, 'token' => (string) Str::uuid(), 'status' => JiraDelivery::STATUS_FAILED,
            'attempts' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $delivery = JiraDelivery::where('task_id', $task->id)->where('name', $name)->firstOrFail();

        if ($delivery->status === JiraDelivery::STATUS_SENT) {
            return true;
        }

        $submission = ['body' => $text, 'submitted_by' => $submitter?->id, 'sent_as_app' => $connection instanceof JiraAppInstallation];
        $maybePosted = $delivery->status !== JiraDelivery::STATUS_FAILED;
        $claimed = $delivery->claimed_at;

        if ($maybePosted && $claimed?->isAfter(now()->subSeconds(self::CLAIM_SECONDS))) {
            return false;
        }

        if (! $this->claim($delivery, $guard, $maybePosted ? null : $submission)) {
            return false;
        }

        $id = null;

        if ($maybePosted) {
            try {
                $id = $this->jira->findComment($connection, $cloudId, $task->external_id, $delivery->token, $delivery->created_at);
            } catch (Throwable $e) {
                // Still unknown, and nothing new was sent, so the next try needn't wait.
                $this->release($delivery, JiraDelivery::STATUS_UNCONFIRMED, $claimed);

                throw $e;
            }

            if ($id === null) {
                try {
                    // Reading a long ticket takes time; carry on only if nobody else took over meanwhile.
                    if (! $this->claim($delivery, $guard, $submission)) {
                        return false;
                    }
                } catch (Throwable $e) {
                    // The ticket was read and the comment isn't on it.
                    $this->release($delivery, JiraDelivery::STATUS_FAILED);

                    throw $e;
                }
            }
        }

        try {
            $id ??= $this->jira->addComment($connection, $cloudId, $task->external_id, $delivery->body, $delivery->token);
        } catch (ConnectionException $e) {
            $this->release($delivery, JiraDelivery::STATUS_UNCONFIRMED, $delivery->claimed_at);

            throw new JiraUnconfirmed('Jira did not answer.', previous: $e);
        } catch (RequestException $e) {
            // Only a 4xx says for certain that nothing was saved.
            if ($e->response->clientError()) {
                $this->release($delivery, JiraDelivery::STATUS_FAILED);

                throw $e;
            }
            $this->release($delivery, JiraDelivery::STATUS_UNCONFIRMED, $delivery->claimed_at);

            throw new JiraUnconfirmed('Jira answered with an error.', previous: $e);
        } catch (JiraNeedsReconnect|JiraAppUnavailable $e) {
            // Thrown before the comment is sent.
            $this->release($delivery, JiraDelivery::STATUS_FAILED);

            throw $e;
        } catch (Throwable $e) {
            $this->release($delivery, JiraDelivery::STATUS_UNCONFIRMED, $delivery->claimed_at);

            throw $e;
        }

        return $this->finish($delivery, $id, $sent);
    }

    /** How far a comment got, as a JiraDelivery status, or null when nobody has tried to post it. */
    public function state(Task $task, string $name): ?string
    {
        return JiraDelivery::where('task_id', $task->id)->where('name', $name)->value('status');
    }

    /** Whether an attempt may still put the comment on the ticket, so another would only be told to wait. */
    public function inProgress(Task $task, string $name): bool
    {
        return JiraDelivery::where('task_id', $task->id)->where('name', $name)->where('status', JiraDelivery::STATUS_SENDING)
            ->where('claimed_at', '>', now()->subSeconds(self::CLAIM_SECONDS))->exists();
    }

    /**
     * Each claim raises the count, so of two that read the same row one finds it changed, and an attempt that was taken
     * over can tell. With a submission, that becomes the comment this delivery sends; without one the earlier attempt's
     * is kept, because that is what may be on the ticket.
     *
     * @param  array{body: string, submitted_by: ?int, sent_as_app: bool}|null  $submission
     */
    private function claim(JiraDelivery $delivery, ?Closure $guard, ?array $submission): bool
    {
        $changes = ['status' => JiraDelivery::STATUS_SENDING, 'attempts' => $delivery->attempts + 1, 'claimed_at' => now(), ...($submission ?? [])];

        // One token never stands for two texts or two authors.
        if ($submission !== null && $submission != $delivery->only(array_keys($submission))) {
            $changes['token'] = (string) Str::uuid();
        }

        $won = DB::transaction(function () use ($delivery, $guard, $submission, $changes): bool {
            $task = $this->lockTask($delivery);

            if ($guard && $task) {
                $guard($task, $submission === null);
            }

            return $task !== null && $this->held($delivery)->update($changes) === 1;
        });

        if ($won) {
            $delivery->forceFill($changes)->syncOriginal();
        }

        return $won;
    }

    private function finish(JiraDelivery $delivery, string $id, Closure $sent): bool
    {
        $finished = DB::transaction(function () use ($delivery, $id, $sent): bool {
            $task = $this->lockTask($delivery);

            if (! $task || $this->held($delivery)->update(['status' => JiraDelivery::STATUS_SENT, 'jira_comment_id' => $id]) !== 1) {
                return false;
            }

            $sent($delivery->fresh(), $task);

            return true;
        });

        if (! $finished) {
            // A newer attempt took over while Jira was slow. The row is that attempt's now, and it looks for this comment itself.
            Log::warning('A late answer from Jira was left to a newer attempt.', ['delivery_id' => $delivery->id, 'jira_comment_id' => $id]);
        }

        return $finished;
    }

    private function release(JiraDelivery $delivery, string $status, mixed $claimedAt = null): void
    {
        $this->held($delivery)->update(['status' => $status, 'claimed_at' => $claimedAt]);
    }

    /**
     * The row only while it is as this attempt last left or read it: a later attempt may have taken over.
     *
     * @return Builder<JiraDelivery>
     */
    private function held(JiraDelivery $delivery): Builder
    {
        return JiraDelivery::whereKey($delivery->id)->where('attempts', $delivery->attempts)->where('status', $delivery->status);
    }

    private function lockTask(JiraDelivery $delivery): ?Task
    {
        return Task::withTrashed()->whereKey($delivery->task_id)->lockForUpdate()->first();
    }
}
