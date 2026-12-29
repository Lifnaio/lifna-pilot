<?php

namespace App\Services\Tasks;

use App\Models\Task;

/**
 * What the person looking at a task can do about it now, where that is in the conversation, and what happens once they
 * have. The task page's header shows it and the conversation opens on it, whichever list, notification or email led there.
 */
class TaskNextAction
{
    /**
     * Null when nothing is theirs to do. The caller says which cards it is showing, so the action never leads to one that
     * isn't there; without its card, the action is the latest message.
     *
     * @param  array{state: array{group: string, reason: string, label: string, icon: string, key: ?string}, mine: bool}  $attention
     * @param  array{questions: bool, testing: bool, review: bool, part_built: bool, conflicts: bool, check: bool, jira_comment: bool, jira_unreadable: bool, comment: ?int}  $shown
     * @return array{label: string, href: string, after: ?string, external: bool}|null
     */
    public function for(Task $task, array $attention, array $shown): ?array
    {
        if ($task->isArchived() || $task->isWaitingForPickup()) {
            return null;
        }

        $reason = $attention['state']['reason'];
        $request = $task->repository?->isGitLab() ? 'merge request' : 'pull request';

        if (! $attention['mine']) {
            // Nobody in particular is asked to review an open pull request, but people who can are offered it.
            return match (true) {
                $reason === 'review' && $shown['review'] => $this->action('Go to review', '#review', 'Say it\'s reviewed, or tell Pilot what to change.'),
                $reason === 'review' && $shown['testing'] => $this->action('Go to testing', '#testing', 'Test it yourself, or ask someone else to.'),
                default => null,
            };
        }

        return match ($reason) {
            'plan' => $this->action('Go to plan', '#plan-v'.($task->latestPlan()?->version ?? 1), $task->hasOpenPullRequest()
                ? "Once it's approved, Pilot adds the change to the {$request}."
                : "Once it's approved, Pilot writes the change and opens a {$request}."),
            'questions' => $shown['questions']
                ? $this->action('Go to questions', '#questions', 'Pilot carries on once you answer.')
                : $this->latest('Go to reply', 'Pilot carries on once you reply.'),
            'replied' => $this->latest('Go to reply', 'Pilot carries on once you reply.'),
            'comment' => $this->action('Go to comment', $shown['comment'] ? '#jira-comment-'.$shown['comment'] : '#latest', 'Nothing goes to Jira until someone posts it.'),
            'failed', 'stopped' => $this->latest($reason === 'failed' ? 'See what failed' : 'Go to where it stopped', 'Try again, or tell Pilot what to do differently.'),
            'rest' => $shown['part_built'] ? $this->action('Go to the rest of the plan', '#part-built', "It's ready to review once the rest is built.") : $this->latest(),
            'checks' => $shown['check'] ? $this->action('Go to failing check', '#check-failing', 'Pilot leaves it alone until someone chooses what to do.') : $this->latest(),
            'conflicts' => $shown['conflicts'] ? $this->action('Go to conflicts', '#conflicts', 'Pilot can resolve them, or you can do it yourself and push.') : $this->latest(),
            'changes' => $shown['review'] ? $this->action('Go to review', '#review', 'Tell Pilot what to change.') : $this->latest('Go to latest message', 'Tell Pilot what to change.'),
            'testing' => $shown['testing'] ? $this->action('Record result', '#testing', 'If it fails, Pilot gets your note to fix it.') : $this->latest(),
            'test_ready', 'test_needed' => $shown['testing'] ? $this->action('Go to testing', '#testing', 'Test it yourself, or ask someone else to.') : $this->latest(),
            'merge' => $this->merge($task),
            TaskAttention::JIRA_COMMENT => $shown['jira_comment'] ? $this->action('Go to comment', '#jira-comment', null) : $this->latest(),
            TaskAttention::JIRA_UNREADABLE => $shown['jira_unreadable'] ? $this->action('See why', '#jira-unreadable', null) : $this->latest(),
            default => $this->latest(),
        };
    }

    /**
     * Merging happens on the Git host, so this opens the pull request; with several open, the message that lists them.
     *
     * @return array{label: string, href: string, after: ?string, external: bool}
     */
    private function merge(Task $task): array
    {
        // With several repositories, the task's own pull request may be the one that has merged already.
        $open = $task->open_pull_requests > 0 ? $task->openLegs() : collect([$task]);
        $only = $open->count() === 1 ? $open->first() : null;

        return $only?->pull_request_url
            ? [...$this->action('Open '.($only->repository?->isGitLab() ? '!' : '#').$only->pull_request_number, $only->pull_request_url, 'It waits for a person to merge it.'), 'external' => true]
            : $this->latest(after: 'They wait for a person to merge them.');
    }

    /** @return array{label: string, href: string, after: ?string, external: bool} */
    private function latest(string $label = 'Go to latest message', ?string $after = null): array
    {
        return $this->action($label, '#latest', $after);
    }

    /** @return array{label: string, href: string, after: ?string, external: bool} */
    private function action(string $label, string $href, ?string $after): array
    {
        return ['label' => $label, 'href' => $href, 'after' => $after, 'external' => false];
    }
}
