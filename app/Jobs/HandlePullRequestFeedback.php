<?php

namespace App\Jobs;

use App\Services\Tasks\PullRequestFeedback;
use Illuminate\Foundation\Bus\Dispatchable;

class HandlePullRequestFeedback
{
    use Dispatchable;

    /** @param array<string, mixed> $payload */
    public function __construct(public readonly string $event, public readonly array $payload) {}

    public function handle(PullRequestFeedback $feedback): void
    {
        // Reading failed checks and their logs takes several GitHub calls, longer than GitHub waits
        // for a webhook response, so this runs after the response has been sent.
        match ($this->event) {
            'pull_request_review' => $feedback->review($this->payload),
            'issue_comment' => $feedback->comment($this->payload),
            'check_suite' => $feedback->checkSuite($this->payload),
            'workflow_run' => $feedback->workflowRun($this->payload),
            default => null,
        };
    }
}
