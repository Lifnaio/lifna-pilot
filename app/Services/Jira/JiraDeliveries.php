<?php

namespace App\Services\Jira;

use App\Models\JiraAppInstallation;
use App\Models\JiraConnection;
use App\Models\JiraDelivery;
use App\Models\Task;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Posts each of a task's comments to its ticket once, however many people, retries or jobs ask for it (A64). Jira has
 * no idempotency key of its own, so Pilot claims a row before it calls Jira and leaves the row's token on the comment.
 * An attempt that never heard back is looked up on the ticket before anything is posted again.
 *
 * Call it outside a database transaction: a claim that rolls back with an error would forget that Jira was asked.
 */
class JiraDeliveries
{
    /** Longer than one call to Jira can take, so a claim this old belongs to a process that died or a call that timed out. */
    public const CLAIM_SECONDS = 90;

    public function __construct(private readonly JiraClient $jira) {}

    /**
     * Posts the comment unless it is already on the ticket or being posted.
     *
     * @param  Closure(string): void  $sent  saves what follows from the comment being on the ticket, given its Jira id, together with the delivery
     * @return bool false when an attempt that may still succeed holds the comment, so nothing was sent now
     *
     * @throws JiraUnconfirmed when Jira didn't say whether it took the comment
     * @throws Throwable whatever else stopped it; it can be tried again at once
     */
    public function post(Task $task, string $name, JiraConnection|JiraAppInstallation $connection, string $cloudId, string $text, Closure $sent): bool
    {
        JiraDelivery::query()->insertOrIgnore([
            'task_id' => $task->id, 'name' => $name, 'token' => (string) Str::uuid(), 'status' => JiraDelivery::STATUS_FAILED,
            'attempts' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $delivery = JiraDelivery::where('task_id', $task->id)->where('name', $name)->firstOrFail();

        if ($delivery->status === JiraDelivery::STATUS_SENT) {
            return true;
        }

        $maybePosted = $delivery->status !== JiraDelivery::STATUS_FAILED;
        $claimed = $delivery->claimed_at;

        if ($maybePosted && $claimed?->isAfter(now()->subSeconds(self::CLAIM_SECONDS))) {
            return false;
        }

        if (! $this->claim($delivery)) {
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

            // Reading a long ticket takes time; carry on only if nobody else took over meanwhile.
            if ($id === null && ! $this->claim($delivery)) {
                return false;
            }
        }

        try {
            $id ??= $this->jira->addComment($connection, $cloudId, $task->external_id, $text, $delivery->token);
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

        DB::transaction(function () use ($delivery, $id, $sent): void {
            $delivery->update(['status' => JiraDelivery::STATUS_SENT, 'jira_comment_id' => $id]);
            $sent($id);
        });

        return true;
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

    /** Atomic without holding a lock while Jira is called: each claim raises the count, so of two that read the same row one finds it changed. */
    private function claim(JiraDelivery $delivery): bool
    {
        $now = now();
        $won = JiraDelivery::whereKey($delivery->id)->where('attempts', $delivery->attempts)->where('status', $delivery->status)
            ->update(['status' => JiraDelivery::STATUS_SENDING, 'attempts' => $delivery->attempts + 1, 'claimed_at' => $now]) === 1;

        if ($won) {
            $delivery->forceFill(['status' => JiraDelivery::STATUS_SENDING, 'attempts' => $delivery->attempts + 1, 'claimed_at' => $now])->syncOriginal();
        }

        return $won;
    }

    private function release(JiraDelivery $delivery, string $status, mixed $claimedAt = null): void
    {
        // Only this attempt's own claim: a later one may have taken over.
        JiraDelivery::whereKey($delivery->id)->where('attempts', $delivery->attempts)->where('status', JiraDelivery::STATUS_SENDING)
            ->update(['status' => $status, 'claimed_at' => $claimedAt]);
    }
}
