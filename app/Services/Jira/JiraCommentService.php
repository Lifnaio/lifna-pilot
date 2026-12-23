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
 * For support triage, and for a plan the team rejected in favour of a comment (A65): the agent drafts a Jira comment, and nothing reaches Jira until a person with approval rights posts it.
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
        if (! ($task->isTriage() || $task->takesCommentInsteadOfPlan()) || ! preg_match('#<jira_comment>(.*?)</jira_comment>#s', (string) $reply->body, $match) || trim($match[1]) === '') {
            return null;
        }

        return DB::transaction(function () use ($task, $reply, $match): JiraComment {
            // Before the drafts, in the order JiraDeliveries locks them, so a draft being posted right now finishes or refuses first.
            Task::lockRow($task->id);
            // A new draft replaces the old one, so nobody can post a draft the agent has since revised.
            $this->supersedeDrafts($task);

            $comment = $task->jiraComments()->create([
                'task_message_id' => $reply->id,
                'body' => mb_substr(trim($match[1]), 0, self::MAX_BODY),
            ]);

            $reply->update(['body' => trim(preg_replace(['#<jira_comment>.*?</jira_comment>#s', '#<plan>.*?</plan>#s', '#<test_steps>.*?</test_steps>#s'], '', (string) $reply->body))]);
            $task->update(['status' => Task::STATUS_COMMENT_READY]);

            return $comment;
        });
    }

    /**
     * Sets aside the task's drafts, so none can be posted any more. One that Jira has or may have is kept, because it can
     * still turn out to be on the ticket: posting it again asks Jira, and refuses if it isn't there and has been replaced.
     * Call it with the task's row locked, which is what a claim to post waits for.
     *
     * @return bool false when a draft was kept
     */
    public function supersedeDrafts(Task $task): bool
    {
        $kept = false;

        foreach ($task->jiraComments()->where('status', JiraComment::STATUS_PROPOSED)->get() as $draft) {
            if ($this->mayBeInJira($draft)) {
                $kept = true;
            } else {
                $draft->update(['status' => JiraComment::STATUS_SUPERSEDED]);
            }
        }

        return ! $kept;
    }

    /** Being sent now, or sent without an answer. */
    private function mayBeInJira(JiraComment $comment): bool
    {
        return in_array($this->deliveries->state($comment->task, self::deliveryName($comment)), [JiraDelivery::STATUS_SENDING, JiraDelivery::STATUS_UNCONFIRMED], true);
    }

    private static function deliveryName(JiraComment $comment): string
    {
        return 'reply:'.$comment->id;
    }

    /** A newer draft or plan has taken this one's place. */
    private function isReplaced(JiraComment $comment, Task $task): bool
    {
        return $task->jiraComments()->where('id', '>', $comment->id)->exists() || (! $task->isTriage() && ! $task->takesCommentInsteadOfPlan());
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
            $sent = $this->deliveries->post($task, self::deliveryName($comment), $connection, $organisation->jira_cloud_id, $actor, $body,
                function (JiraDelivery $delivery, Task $locked) use ($comment, $task, $organisation): void {
                    $comment = $comment->fresh();
                    $current = $locked->status === Task::STATUS_COMMENT_READY && ! $this->isReplaced($comment, $locked);
                    $comment->update([
                        'status' => JiraComment::STATUS_POSTED,
                        'posted_by' => $delivery->submitted_by,
                        'posted_body' => $delivery->body,
                        'jira_comment_id' => $delivery->jira_comment_id,
                        'posted_at' => now(),
                    ]);

                    // A draft or plan written while Jira was answering has moved the task on, and is what waits for a person now.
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
                    $comment->refresh();

                    if ($comment->status !== JiraComment::STATUS_PROPOSED || (! $maybePosted && $this->isReplaced($comment, $locked))) {
                        throw new InvalidArgumentException('This draft has been replaced or already posted.');
                    }
                });
        } catch (InvalidArgumentException $e) {
            // Kept only while Jira might have had it. Now that it doesn't, a replaced draft goes the way of the others.
            DB::transaction(function () use ($comment): void {
                $task = Task::lockRow($comment->task_id);

                if ($comment->refresh()->status === JiraComment::STATUS_PROPOSED && $this->isReplaced($comment, $task) && ! $this->mayBeInJira($comment)) {
                    $comment->update(['status' => JiraComment::STATUS_SUPERSEDED]);
                }
            });

            throw $e;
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
