<?php

namespace App\Jobs;

use App\Models\TaskMessage;
use App\Services\Tasks\AgentReplier;
use App\Services\Tasks\PullRequestFeedback;
use Illuminate\Foundation\Bus\Dispatchable;

class GenerateAgentReply
{
    use Dispatchable;

    public function __construct(public readonly TaskMessage $reply) {}

    public function handle(AgentReplier $replier, PullRequestFeedback $feedback): void
    {
        // A reply with several rounds of repository lookups can outlast PHP-FPM's usual 30-second
        // limit; the response has already been sent.
        set_time_limit(600);

        $replier->reply($this->reply);

        if ($task = $this->reply->task) {
            $feedback->answerWaiting($task);
        }
    }
}
