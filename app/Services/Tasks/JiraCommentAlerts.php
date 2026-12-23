<?php

namespace App\Services\Tasks;

use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Jira\JiraApp;
use App\Services\Jira\JiraClient;
use App\Services\Jira\JiraNeedsReconnect;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * A new comment on a task's Jira ticket needs the people on the task until one of them answers in the conversation,
 * decides the plan it led to, or marks it as read (A78). TaskAttention tells them; this keeps what it reads.
 */
class JiraCommentAlerts
{
    /** Nobody to read the ticket as: the person who picked it up has no Atlassian link. */
    public const UNLINKED = 'unlinked';

    /** The person who picked it up can't be asked, because they left the team or lost access. */
    public const LEFT = 'left';

    /** The team works as the Pilot app, and it has stopped checking in. */
    public const APP = 'app';

    /** Jira won't show the ticket. */
    public const REFUSED = 'refused';

    public function __construct(
        private readonly JiraClient $jira,
        private readonly JiraApp $app,
        private readonly TaskService $tasks,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Marks the message as waiting for someone. A merged task that Pilot had tidied away comes back for it.
     *
     * @param  non-empty-list<array<string, mixed>>  $comments  what the message holds
     */
    public function raise(Task $task, TaskMessage $message, array $comments): void
    {
        DB::transaction(function () use ($task, $message, $comments): void {
            $fresh = Task::lockRow($task->id);
            $authors = collect($comments)->map(fn (array $comment) => $this->person($fresh, $comment)?->id)->unique();
            // Comments still waiting from somebody else mean this isn't only the author's own news.
            $author = $authors->count() === 1 && ($fresh->jira_comment_message_id === null || $fresh->jira_comment_user_id === $authors->first()) ? $authors->first() : null;

            // Nobody else is on the task to tell.
            if ($author !== null && $this->people($fresh)->every(fn (User $person) => $person->id === $author)) {
                return;
            }

            $merged = $fresh->status === Task::STATUS_MERGED;
            $restored = $merged && $fresh->isArchived();
            $fresh->update([
                'jira_comment_message_id' => $message->id,
                'jira_comment_author' => mb_substr(end($comments)['author'], 0, 100),
                'jira_comment_user_id' => $author,
                ...($restored ? ['archived_at' => null] : []),
            ]);

            if ($restored) {
                $this->audit->record($fresh->project->organisation, null, 'task.restored', $fresh, ['title' => $fresh->title, 'automatic' => true, 'reason' => 'jira_comment']);
            }
        });
    }

    /** @throws InvalidArgumentException */
    public function read(Task $task, User $actor, int $messageId): void
    {
        DB::transaction(function () use ($task, $actor, $messageId): void {
            $this->waiting($task, $messageId)->jiraCommentRead();
            $this->audit->record($task->project->organisation, $actor, 'task.jira_comment_read', $task, ['key' => $task->external_id]);
        });
    }

    /** Asks Pilot for a plan. It has the comment already, as part of the conversation. */
    public function plan(Task $task, User $actor, int $messageId): void
    {
        DB::transaction(function () use ($task, $actor, $messageId): void {
            $waiting = $this->waiting($task, $messageId);

            if (! $waiting->hasOpenPullRequest()) {
                throw new InvalidArgumentException('This pull request is no longer open. Start a follow-up task instead.');
            }

            // Without the commenter's name: it is Jira's text, and this message is the team's own word to Pilot.
            $this->tasks->sendMessage($task, $actor, "Plan a fix for the latest comment on {$task->external_id}.");
        });
    }

    /**
     * A new task for a comment that came after the merge, on the same repositories. The comment goes with it as
     * untrusted Jira activity, not as part of the request, so a ticket it names doesn't become readable.
     */
    public function followUp(Task $task, User $actor, int $messageId): Task
    {
        return DB::transaction(function () use ($task, $actor, $messageId): Task {
            $waiting = $this->waiting($task, $messageId);

            if ($waiting->status !== Task::STATUS_MERGED) {
                throw new InvalidArgumentException('This task\'s pull request hasn\'t merged. Ask Pilot for a fix here instead.');
            }

            $comment = $waiting->messages()->findOrFail($messageId);
            $number = $waiting->pull_request_number ? " in [pull request #{$waiting->pull_request_number}]({$waiting->pull_request_url})" : '';
            $next = $this->tasks->create($task->project, $actor, Str::limit("Follow up: {$task->title}", 200, ''),
                "\"{$task->title}\" has merged{$number}. A comment on {$task->external_id} came in after that. Plan what it needs, as a new pull request.",
                $waiting->repository, also: $waiting->repository ? $waiting->repositories : [], fromJira: $comment);

            $waiting->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_COMPLETE,
                'body' => "{$actor->name} started a follow-up task for this comment: [{$next->title}](".route('projects.tasks.show', [$next->project_id, $next]).').']);
            $waiting->jiraCommentRead();
            $this->audit->record($task->project->organisation, $actor, 'task.follow_up_started', $task, ['key' => $task->external_id, 'task_id' => $next->id]);

            return $next;
        });
    }

    /** Pilot couldn't read the ticket's comments, or (null) could. */
    public function readable(Task $task, ?string $reason): void
    {
        $task->update(['jira_unreadable' => $reason, ...($reason === null ? ['jira_comments_read_at' => now()] : [])]);
    }

    /**
     * Why new comments aren't reaching this task, or null when they are, and whether this person is the one to fix it.
     * Looked at again here, so linking an account clears it without waiting for the next check.
     *
     * @return array{text: string, action: ?string, mine: bool}|null
     */
    public function unreadable(Task $task, User $viewer): ?array
    {
        if ($task->jira_unreadable === null || $task->status !== Task::STATUS_PR_OPEN || $task->isArchived()) {
            return null;
        }

        $organisation = $task->project->organisation;
        $manages = $viewer->can('manageIntegrations', $organisation);
        $picker = $task->creator;
        $own = $picker?->is($viewer) ?? false;

        if ($task->jira_unreadable !== self::REFUSED && $this->app->actor($organisation, $picker?->can('view', $task->project) ? $picker : null) !== null) {
            return null;
        }

        return match ($task->jira_unreadable) {
            self::APP => ['text' => $this->app->unavailableReason($organisation), 'action' => $manages ? 'Open Jira settings' : null, 'mine' => $manages],
            self::LEFT => ['text' => ($picker?->name ?? 'Whoever').' picked this ticket up and can no longer open this task, so Pilot has nobody to read it as. An owner or admin can let Pilot read tickets as its own app.',
                'action' => $manages ? 'Open Jira settings' : null, 'mine' => $manages],
            self::REFUSED => ['text' => 'Jira no longer shows the ticket to '.($organisation->usesJiraApp() ? 'the Pilot app' : ($own ? 'your Atlassian account' : ($picker?->name ?? 'the person who picked it up').'\'s Atlassian account')).'. It may have been moved or deleted, or access to it was removed.',
                'action' => null, 'mine' => $own],
            default => ['text' => ($own ? 'Your' : ($picker?->name ?? 'A former member').'\'s').' Atlassian account isn\'t linked any more, so new comments on the ticket don\'t reach this task.',
                'action' => $own ? 'Link Atlassian account' : null, 'mine' => $own],
        };
    }

    /**
     * How the card shows a message of ticket comments: a single one is named in the title, so its own heading goes.
     *
     * @return array{title: string, body: string}
     */
    public static function present(Task $task, TaskMessage $message): array
    {
        $heading = '/^\*\*[^\n]*\*\* commented on \[[^\n]*\]\([^\n]*\)\.\n\n/m';
        $count = preg_match_all($heading, (string) $message->body);

        return $count < 2
            ? ['title' => "{$task->jira_comment_author} commented on {$task->external_id}", 'body' => preg_replace($heading, '', (string) $message->body)]
            : ['title' => "{$count} new comments on {$task->external_id}", 'body' => (string) $message->body];
    }

    /** The task, locked, while this is still the comment waiting on it. */
    private function waiting(Task $task, int $messageId): Task
    {
        $fresh = Task::lockRow($task->id);

        if ($fresh->jira_comment_message_id !== $messageId) {
            throw new InvalidArgumentException($fresh->jira_comment_message_id === null
                ? 'Someone has already dealt with this comment.' : 'A newer comment has arrived. Read that one first.');
        }

        return $fresh;
    }

    /** @return Collection<int, User> */
    private function people(Task $task): Collection
    {
        return collect([$task->creator, ...$task->collaborators])->filter()->unique('id');
    }

    /**
     * Which person on the task wrote a comment, so they aren't told about their own. Only what is certain counts, as when
     * Pilot assigns a ticket (A63): their own Atlassian link, an account confirmed by hand, or their confirmed email.
     *
     * @param  array<string, mixed>  $comment
     */
    private function person(Task $task, array $comment): ?User
    {
        $account = $comment['author_id'] ?? null;
        $email = $comment['author_email'] ?? null;
        $organisation = $task->project->organisation;
        $people = $this->people($task);

        if ($email !== null && ($match = $people->first(fn (User $user) => $user->email_verified_at !== null && strcasecmp((string) $user->email, $email) === 0))) {
            return $match;
        }

        if ($account === null) {
            return null;
        }

        $confirmed = $organisation->jiraAccountMatches()->where('cloud_id', $organisation->jira_cloud_id)->where('account_id', $account)->value('user_id');

        return $people->firstWhere('id', $confirmed)
            ?? $people->first(fn (User $user) => $this->ownAccount($task, $user) === $account);
    }

    private function ownAccount(Task $task, User $user): ?string
    {
        $organisation = $task->project->organisation;
        $link = $organisation->jiraConnections()->where('user_id', $user->id)->first();

        if (! $link) {
            return null;
        }

        $key = "pilot:jira-own-account:{$link->id}:{$organisation->jira_cloud_id}";

        if ($known = Cache::get($key)) {
            return $known;
        }

        try {
            $id = $this->jira->ownAccountId($link, $organisation->jira_cloud_id);
        } catch (JiraNeedsReconnect|RequestException|ConnectionException) {
            return null;
        }

        $id !== null && Cache::put($key, $id, now()->addMonth());

        return $id;
    }

    /** Why there is nobody to read the ticket as. */
    public function nobody(Task $task): string
    {
        return match (true) {
            $task->project->organisation->usesJiraApp() => self::APP,
            ! $task->creator?->can('view', $task->project) => self::LEFT,
            default => self::UNLINKED,
        };
    }
}
