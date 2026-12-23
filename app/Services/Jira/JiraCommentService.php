<?php

namespace App\Services\Jira;

use App\Models\JiraComment;
use App\Models\JiraDelivery;
use App\Models\JiraProjectLink;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Support triage: the agent drafts a Jira comment, and nothing reaches Jira until a person with approval rights posts it.
 */
class JiraCommentService
{
    public const MAX_BODY = 20000;

    public function __construct(
        private readonly JiraApp $app,
        private readonly AuditLogger $audit,
        private readonly JiraFollowThrough $followThrough,
        private readonly JiraDeliveries $deliveries,
    ) {}

    public function recordFromReply(Task $task, TaskMessage $reply): ?JiraComment
    {
        if (! $task->isTriage() || ! preg_match('#<jira_comment>(.*?)</jira_comment>#s', (string) $reply->body, $match) || trim($match[1]) === '') {
            return null;
        }

        return DB::transaction(function () use ($task, $reply, $match): JiraComment {
            // Before the drafts, in the order JiraDeliveries locks them, so a draft being posted right now finishes or refuses first.
            Task::whereKey($task->id)->lockForUpdate()->first();
            // A new draft replaces the old one, so nobody can post a draft the agent has since revised.
            $task->jiraComments()->where('status', JiraComment::STATUS_PROPOSED)->update(['status' => JiraComment::STATUS_SUPERSEDED]);

            $comment = $task->jiraComments()->create([
                'task_message_id' => $reply->id,
                'body' => mb_substr(trim($match[1]), 0, self::MAX_BODY),
            ]);

            $reply->update(['body' => trim(preg_replace('#<jira_comment>.*?</jira_comment>#s', '', (string) $reply->body))]);
            $task->update(['status' => Task::STATUS_COMMENT_READY]);

            return $comment;
        });
    }

    /**
     * Posts exactly the text the approver submitted: as the Pilot app where the team turned it on, otherwise as the
     * approver's own Atlassian account. Either way the approver is who Pilot's audit log records. When an earlier attempt
     * turns out to have reached Jira, that one's text and approver are recorded, not this one's.
     *
     * @throws InvalidArgumentException when the draft is stale or the person can't post
     */
    public function post(JiraComment $comment, User $actor, string $body): JiraComment
    {
        $body = trim($body);
        $task = $comment->task;
        $organisation = $task->project->organisation;

        if ($body === '' || mb_strlen($body) > self::MAX_BODY) {
            throw new InvalidArgumentException('Write a comment of up to 20,000 characters.');
        }
        if ($task->source !== Task::SOURCE_JIRA || ! $organisation->hasJiraSite()) {
            throw new InvalidArgumentException('This task is not linked to a Jira ticket.');
        }

        $usesApp = $organisation->usesJiraApp();
        $connection = $this->app->actor($organisation, $actor)
            ?? throw new InvalidArgumentException($usesApp ? $this->app->unavailableReason($organisation) : 'Link your Atlassian account to post comments to Jira.');

        $comment->refresh();

        if ($comment->status !== JiraComment::STATUS_PROPOSED) {
            throw new InvalidArgumentException('This draft has been replaced or already posted.');
        }

        try {
            $sent = $this->deliveries->post($task, 'reply:'.$comment->id, $connection, $organisation->jira_cloud_id, $actor, $body,
                function (JiraDelivery $delivery, Task $locked) use ($comment, $task, $organisation): void {
                    $comment = $comment->fresh();
                    $current = $comment->status === JiraComment::STATUS_PROPOSED;
                    $comment->update([
                        'status' => JiraComment::STATUS_POSTED,
                        'posted_by' => $delivery->submitted_by,
                        'posted_body' => $delivery->body,
                        'jira_comment_id' => $delivery->jira_comment_id,
                        'posted_at' => now(),
                    ]);

                    // A draft written while Jira was answering has moved the task on, and still needs someone to post it.
                    if ($current) {
                        $locked->update(['status' => Task::STATUS_COMMENT_POSTED]);
                    }

                    $this->audit->record($organisation, $delivery->submitter, 'jira.comment_posted', $comment, [
                        'key' => $task->external_id,
                        'edited' => $delivery->body !== $comment->body,
                        ...$delivery->auditMetadata(),
                    ]);
                },
                function (Task $locked, bool $maybePosted) use ($comment): void {
                    if (! $maybePosted && $comment->fresh()->status !== JiraComment::STATUS_PROPOSED) {
                        throw new InvalidArgumentException('This draft has been replaced or already posted.');
                    }
                });
        } catch (JiraAppUnavailable) {
            throw new InvalidArgumentException($this->app->unavailableReason($organisation));
        } catch (JiraUnconfirmed) {
            throw new InvalidArgumentException('Jira didn\'t confirm whether it took the comment. Try again in two minutes: Pilot checks the ticket first, so it isn\'t posted twice.');
        } catch (RequestException $e) {
            throw new InvalidArgumentException(match (true) {
                ! in_array($e->response->status(), [401, 403], true) => 'Jira could not take the comment. Please try again.',
                $usesApp => 'The Pilot app isn\'t allowed to comment on this ticket. A Jira admin can give it access to this Jira project.',
                default => 'Your Atlassian link can\'t post comments yet. Unlink it in Jira settings and link it again to allow commenting.',
            });
        }

        if (! $sent) {
            throw new InvalidArgumentException('This comment is already being posted, or Jira hasn\'t confirmed it yet. Look again in two minutes.');
        }

        $this->followThrough->reached($task, JiraProjectLink::STAGE_COMMENT_POSTED);

        return $comment->refresh();
    }
}
