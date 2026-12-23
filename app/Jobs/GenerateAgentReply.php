<?php

namespace App\Jobs;

use App\Models\TaskMessage;
use App\Services\Tasks\AgentReplier;
use App\Services\Tasks\PullRequestFeedback;
use App\Services\Tasks\TaskService;
use Illuminate\Foundation\Bus\Dispatchable;

class GenerateAgentReply
{
    use Dispatchable;

    public function __construct(public readonly TaskMessage $reply) {}

    public function handle(AgentReplier $replier, PullRequestFeedback $feedback, TaskService $tasks): void
    {
        // A reply with several rounds of repository lookups can outlast PHP-FPM's usual 30-second
        // limit; the response has already been sent.
        set_time_limit(600);

        $replier->reply($this->reply);

        if ($task = $this->reply->task) {
            // The agent can only ask for conflicts to be resolved; Pilot starts it here, under the workflow's own rule.
            if (($asked = $replier->askedToResolveConflicts()) && $this->reply->fresh()?->status === TaskMessage::STATUS_COMPLETE) {
                $feedback->conflicts($task->fresh(), $asked['head_sha'], $asked['base'], $asked['base_sha'], asked: true);
            }

            // People's messages first: the reply to them also covers any feedback that arrived meanwhile.
            $tasks->releaseWaiting($task);
            $feedback->answerWaiting($task);
        }
    }
}
