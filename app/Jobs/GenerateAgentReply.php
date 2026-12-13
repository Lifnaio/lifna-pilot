<?php

namespace App\Jobs;

use App\Models\TaskMessage;
use App\Services\Tasks\AgentReplier;
use Illuminate\Foundation\Bus\Dispatchable;

class GenerateAgentReply
{
    use Dispatchable;

    public function __construct(public readonly TaskMessage $reply) {}

    public function handle(AgentReplier $replier): void
    {
        // A long reply can outlast PHP-FPM's usual 30-second limit; the response has already been sent.
        set_time_limit(300);

        $replier->reply($this->reply);
    }
}
