<?php

namespace App\Services\Tasks;

use App\Models\JiraProjectLink;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\GitHub\GitHubApp;
use App\Services\GitLab\GitLabClient;
use App\Services\GitLab\GitLabProvider;
use App\Services\Jira\JiraClient;
use App\Services\Jira\JiraConnectionService;
use App\Services\Jira\JiraFollowThrough;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Turns a task written in Pilot into a ticket in the team's own tracker, so it is tracked with the rest of their work.
 * The task then behaves as if it had been picked up from that ticket.
 */
class TicketCreator
{
    public const MAX_TITLE = 200;

    public const MAX_BODY = 20000;

    public function __construct(
        private readonly JiraClient $jira,
        private readonly JiraConnectionService $jiraConnections,
        private readonly JiraFollowThrough $followThrough,
        private readonly GitHubApp $github,
        private readonly GitLabClient $gitlab,
        private readonly GitLabProvider $gitlabProvider,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Where this person could create a ticket for the task: the project's linked Jira projects (as themselves, so they
     * need their Atlassian account linked), and the task's repository when the team reads its issues in Pilot.
     *
     * @return array{options: array<string, string>, link_jira: bool}
     */
    public function destinations(Task $task, User $user): array
    {
        $none = ['options' => [], 'link_jira' => false];

        if ($task->source !== Task::SOURCE_MANUAL || $task->isWaitingForPickup() || $task->isArchived()) {
            return $none;
        }

        $options = [];
        $linkJira = false;
        $organisation = $task->project->organisation;
        $jiraKeys = $this->jira->isConfigured() && $organisation->hasJiraSite()
            ? $task->project->jiraLinks()->where('purpose', JiraProjectLink::PURPOSE_WORK)->pluck('jira_project_key')->all()
            : [];

        if ($jiraKeys !== []) {
            if ($this->jiraConnections->connectionFor($organisation, $user)) {
                foreach ($jiraKeys as $key) {
                    $options["jira:{$key}"] = "Jira ticket in {$key}";
                }
            } else {
                $linkJira = true;
            }
        }

        $repository = $task->repository;

        if ($repository?->show_issues) {
            if ($repository->isGitLab()) {
                $scopes = $repository->gitlabConnection?->scopes;

                // A read_api token can't create issues. Hosts that hide a token's scopes are tried and fail clearly.
                if ($repository->gitlabConnection && ($scopes === null || in_array('api', $scopes, true))) {
                    $options['gitlab'] = "GitLab issue in {$repository->full_name}";
                }
            } elseif ($repository->installation) {
                $options['github'] = "GitHub issue in {$repository->full_name}";
            }
        }

        return ['options' => $options, 'link_jira' => $linkJira];
    }

    /**
     * Creates the ticket with the title and description this person has checked (TicketDraft writes the first version).
     *
     * @throws InvalidArgumentException when the destination isn't one this person can use, RuntimeException when the tracker refuses
     */
    public function create(Task $task, User $actor, string $destination, string $title, string $description): Task
    {
        if (! array_key_exists($destination, $this->destinations($task, $actor)['options'])) {
            throw new InvalidArgumentException('Pick where to create the ticket.');
        }

        $title = Str::limit(Str::squish($title), self::MAX_TITLE, '');
        $body = trim(Str::limit(trim($description), self::MAX_BODY, "\n\n(Cut short; the full text is in Pilot.)"))
            ."\n\nCreated from a Pilot task: ".route('projects.tasks.show', [$task->project, $task]);

        try {
            $ticket = match (true) {
                str_starts_with($destination, 'jira:') => $this->createInJira($task, $actor, Str::after($destination, 'jira:'), $title, $body),
                $destination === 'github' => $this->createOnGitHub($task->repository, $title, $body),
                default => $this->createOnGitLab($task->repository, $title, $body),
            };
        } catch (RequestException $e) {
            throw new RuntimeException($this->refusal($destination, $e->response->status()), previous: $e);
        } catch (ConnectionException $e) {
            throw new RuntimeException('The ticket wasn\'t created because the tracker couldn\'t be reached. Please try again.', previous: $e);
        }

        DB::transaction(function () use ($task, $actor, $ticket) {
            $task->update(['source' => $ticket['source'], 'external_id' => $ticket['id'], 'external_url' => $ticket['url']]);
            $this->audit->record($task->project->organisation, $actor, 'task.ticket_created', $task, ['source' => $ticket['source'], 'ticket' => $ticket['id']]);
        });

        // The ticket gets the comments its task has already earned, and the move a picked up ticket would get.
        if ($ticket['source'] === Task::SOURCE_JIRA) {
            $this->followThrough->catchUp($task, $actor);

            if ($task->merged_at === null && $task->archived_at === null) {
                $this->followThrough->reached($task, JiraProjectLink::STAGE_PICKED_UP);
            }
        }

        return $task->fresh();
    }

    /** @return array{source: string, id: string, url: string} */
    private function createInJira(Task $task, User $actor, string $projectKey, string $title, string $body): array
    {
        $organisation = $task->project->organisation;
        $key = $this->jira->createIssue($this->jiraConnections->connectionFor($organisation, $actor), $organisation->jira_cloud_id, ['project' => $projectKey, 'summary' => $title, 'description' => $body]);

        if (! preg_match(JiraIssueImporter::KEY_PATTERN, $key)) {
            throw new RuntimeException('Jira created the ticket but didn\'t say which it was. Check the project in Jira.');
        }

        return ['source' => Task::SOURCE_JIRA, 'id' => $key, 'url' => $organisation->jira_site_url.'/browse/'.$key];
    }

    /** @return array{source: string, id: string, url: string} */
    private function createOnGitHub(ProjectRepository $repository, string $title, string $body): array
    {
        $issue = $this->github->createIssue((int) $repository->installation->installation_id, $repository->full_name, $title, $body);

        return ['source' => Task::SOURCE_GITHUB_ISSUE, 'id' => GitHubIssueImporter::reference($repository, $issue['number']), 'url' => $issue['url']];
    }

    /** @return array{source: string, id: string, url: string} */
    private function createOnGitLab(ProjectRepository $repository, string $title, string $body): array
    {
        $issue = $this->gitlab->createIssue($this->gitlabProvider->connection($repository), $repository->gitlab_project_id, $title, $body);

        return ['source' => Task::SOURCE_GITLAB_ISSUE, 'id' => GitLabIssueImporter::reference($repository, $issue['number']), 'url' => $issue['url']];
    }

    private function refusal(string $destination, int $status): string
    {
        $denied = in_array($status, [401, 403, 404], true);

        return match (true) {
            str_starts_with($destination, 'jira:') => $denied
                ? 'Jira wouldn\'t let you create a ticket in '.Str::after($destination, 'jira:').'. Check you can create tickets there, or link your Atlassian account again.'
                : 'Jira didn\'t create the ticket. Please try again.',
            $destination === 'github' => $denied
                ? 'GitHub wouldn\'t let Pilot create the issue. A GitHub organisation owner may need to accept Pilot\'s request to write issues.'
                : 'GitHub didn\'t create the issue. Please try again.',
            default => $denied
                ? 'GitLab wouldn\'t let Pilot create the issue. The token that linked this repository needs the api scope and access to its issues.'
                : 'GitLab didn\'t create the issue. Please try again.',
        };
    }
}
