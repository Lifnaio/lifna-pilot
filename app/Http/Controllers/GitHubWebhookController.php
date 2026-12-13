<?php

namespace App\Http\Controllers;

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

        if ($request->header('X-GitHub-Event') === 'pull_request' && $request->input('action') === 'closed') {
            $pullRequests->closed(
                (int) $request->input('repository.id'),
                (int) $request->input('pull_request.number'),
                (bool) $request->input('pull_request.merged'),
                $request->input('pull_request.merged_at'),
                $request->input('pull_request.merged_by.login') ?? $request->input('sender.login'),
            );
        }

        return response()->noContent();
    }
}
