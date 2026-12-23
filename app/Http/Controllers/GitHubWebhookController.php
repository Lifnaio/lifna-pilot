<?php

namespace App\Http\Controllers;

use App\Jobs\HandlePullRequestFeedback;
use App\Services\Tasks\PullRequestSync;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Receives events from this installation's GitHub App. Every request must carry a valid
 * signature for the webhook secret; anything else is refused before the body is read.
 */
class GitHubWebhookController extends Controller
{
    public function __invoke(Request $request, PullRequestSync $pullRequests): Response
    {
        $secret = (string) config('services.github.webhook_secret');
        abort_if($secret === '', 404);

        $expected = 'sha256='.hash_hmac('sha256', $request->getContent(), $secret);
        abort_unless(hash_equals($expected, (string) $request->header('X-Hub-Signature-256')), 401);

        $event = $request->header('X-GitHub-Event');

        if ($event === 'pull_request' && $request->input('action') === 'closed') {
            $pullRequests->closed(
                (int) $request->input('repository.id'),
                (int) $request->input('pull_request.number'),
                (bool) $request->input('pull_request.merged'),
                $request->input('pull_request.merged_at'),
                $request->input('pull_request.merged_by.login') ?? $request->input('sender.login'),
            );
        }

        if ($event === 'pull_request' && in_array($request->input('action'), ['ready_for_review', 'converted_to_draft'], true)) {
            $pullRequests->draftChanged((int) $request->input('repository.id'), (int) $request->input('pull_request.number'), $request->input('action') === 'converted_to_draft');
        }

        // Follow-up on Pilot's own pull requests. Nothing is pushed from here: the agent drafts a
        // plan and a person approves it first.
        if (in_array($event, ['pull_request_review', 'issue_comment', 'check_suite', 'workflow_run'], true)) {
            HandlePullRequestFeedback::dispatchAfterResponse($event, $request->all());
        }

        // GitHub sends this to every App without subscribing. Checking each pull request takes longer than it waits for a reply.
        if ($event === 'installation' && $request->input('action') === 'new_permissions_accepted') {
            $installationId = (int) $request->input('installation.id');
            dispatch(fn () => app(PullRequestSync::class)->permissionsAccepted($installationId))->afterResponse();
        }

        return response()->noContent();
    }
}
