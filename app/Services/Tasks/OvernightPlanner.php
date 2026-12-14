<?php

namespace App\Services\Tasks;

use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\AuthenticationException;
use App\Jobs\GenerateAgentReply;
use App\Models\AiCredential;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Services\AI\AnthropicChat;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * "Plan overnight": an agent reply sent through the Message Batches API, which costs half as much
 * and usually answers within a few hours (always within 24). Results are collected by the
 * scheduler, and also whenever someone opens the task.
 */
class OvernightPlanner
{
    public function __construct(
        private readonly AnthropicChat $chat,
        private readonly AgentReplier $replier,
    ) {}

    public function submit(TaskMessage $reply): void
    {
        $reply = $reply->fresh();

        if (! $reply?->isQueued() || $reply->batch_id) {
            return;
        }

        if (! $request = $this->replier->prepare($reply)) {
            return;
        }

        try {
            $batchId = $this->chat->createBatch($request['api_key'], 'reply-'.$reply->id, $request['model'], $request['system'], $request['messages'], $request['max_tokens']);
        } catch (AuthenticationException) {
            $this->replier->fail($reply, 'Anthropic rejected the Claude API key. An owner or admin can replace it under AI providers.');

            return;
        } catch (Throwable $e) {
            $detail = $this->describe($e);
            Log::warning('Overnight request could not be queued', ['task_id' => $reply->task_id, 'error' => $e->getMessage(), 'detail' => $detail]);
            $this->replier->fail($reply, 'The overnight request could not be queued. Try again.', $detail);

            return;
        }

        $reply->update(['batch_id' => $batchId]);
    }

    /** Collects finished overnight replies for every team; run by the scheduler. Returns how many finished. */
    public function poll(int $limit = 50): int
    {
        $finished = 0;

        $replies = TaskMessage::where('status', TaskMessage::STATUS_QUEUED)->whereNotNull('batch_id')
            ->oldest()->limit($limit)->get();

        foreach ($replies as $reply) {
            $finished += (int) $this->collect($reply);
        }

        return $finished;
    }

    /** Checks a task's overnight reply at most once a minute while someone is looking at it. */
    public function pollTask(Task $task): void
    {
        $reply = $task->messages()->where('status', TaskMessage::STATUS_QUEUED)->whereNotNull('batch_id')->first();

        if ($reply && Cache::add("pilot:batch-check:{$reply->id}", true, 60)) {
            $this->collect($reply);
        }
    }

    /** Stops waiting and answers now at the normal price. Returns false when nothing was waiting. */
    public function replyNow(Task $task): bool
    {
        $reply = $task->messages()->where('status', TaskMessage::STATUS_QUEUED)->first();

        if (! $reply) {
            return false;
        }

        $batchId = null;

        $claimed = DB::transaction(function () use ($reply, &$batchId): bool {
            $fresh = TaskMessage::whereKey($reply->id)->lockForUpdate()->first();

            if (! $fresh?->isQueued()) {
                return false;
            }

            $batchId = $fresh->batch_id;
            $fresh->update(['status' => TaskMessage::STATUS_PENDING, 'batch_id' => null]);

            return true;
        });

        if (! $claimed) {
            return false;
        }

        if ($batchId && $apiKey = $this->credentials($reply)) {
            // Best effort: if the batch already finished, its result is simply ignored.
            rescue(fn () => $this->chat->cancelBatch($apiKey, $batchId), report: false);
        }

        GenerateAgentReply::dispatchAfterResponse($reply->fresh());

        return true;
    }

    private function collect(TaskMessage $reply): bool
    {
        $apiKey = $this->credentials($reply);

        if (! $apiKey) {
            $this->replier->fail($reply, 'Add a Claude API key under AI providers so the agent can reply.');

            return true;
        }

        try {
            if ($this->chat->batchStatus($apiKey, $reply->batch_id) !== 'ended') {
                // Anthropic gives up after 24 hours; anything older has been lost on our side.
                if ($reply->created_at->lt(now()->subHours(26))) {
                    $this->replier->fail($reply, 'The overnight request took too long. Try again.');

                    return true;
                }

                return false;
            }

            foreach ($this->chat->batchResults($apiKey, $reply->batch_id) as $result) {
                if ($result->customID !== 'reply-'.$reply->id) {
                    continue;
                }

                return $this->finish($reply, $result->result);
            }
        } catch (Throwable $e) {
            Log::warning('Overnight result could not be collected', ['task_id' => $reply->task_id, 'error' => $e->getMessage()]);

            return false;
        }

        $this->replier->fail($reply, 'The overnight request finished without a reply. Try again.');

        return true;
    }

    private function finish(TaskMessage $reply, object $result): bool
    {
        return DB::transaction(function () use ($reply, $result): bool {
            // "Reply now" may have taken over while the batch was running.
            $fresh = TaskMessage::whereKey($reply->id)->lockForUpdate()->first();

            if (! $fresh?->isQueued() || $fresh->batch_id !== $reply->batch_id) {
                return false;
            }

            match ($result->type) {
                'succeeded' => $this->replier->apply($fresh, $result->message),
                'expired' => $this->replier->fail($fresh, 'The overnight request expired before Claude got to it. Try again.'),
                default => $this->replier->fail($fresh, 'The overnight request failed. Try again.', $this->describeResult($result)),
            };

            return true;
        });
    }

    /**
     * Anthropic's own reason, for owners and admins. Only API responses are passed on: other exceptions
     * can carry internal paths or request details, so those stay in the log.
     */
    private function describe(Throwable $e): ?string
    {
        if ($e instanceof APIConnectionException) {
            return 'Pilot could not reach Anthropic.';
        }

        if (! $e instanceof APIStatusException) {
            return null;
        }

        $reason = trim(implode(' ', array_filter([
            "Anthropic returned {$e->status}".($e->getType() ? " ({$e->getType()})" : '').':',
            rtrim($e->getAPIMessage() ?? 'no reason given', '.').'.',
            $e->getRequestID() ? "Request ID {$e->getRequestID()}." : null,
        ])));

        return Str::limit($reason, 1000);
    }

    private function describeResult(object $result): ?string
    {
        $error = $result->error->error ?? null;
        $message = $error->message ?? null;

        if (! is_string($message) || $message === '') {
            return null;
        }

        $type = is_string($error->type ?? null) ? " ({$error->type})" : '';

        return Str::limit("Anthropic could not run the request{$type}: {$message}", 1000);
    }

    private function credentials(TaskMessage $reply): ?string
    {
        return $reply->task->project->organisation->aiCredentials()
            ->where('provider', AiCredential::ANTHROPIC)->first()?->api_key;
    }
}
