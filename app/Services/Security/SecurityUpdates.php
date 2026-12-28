<?php

namespace App\Services\Security;

use App\Models\ProjectRepository;
use App\Models\RepositoryVulnerability;
use App\Models\Task;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\GitHub\GitHubApp;
use App\Services\GitHub\TooManyAlerts;
use App\Services\Jira\JiraApp;
use App\Services\Jira\JiraClient;
use App\Services\Jira\JiraConnectionService;
use App\Services\Tasks\TaskService;
use App\Services\Workflows\WorkflowService;
use App\Services\Workflows\WorkflowSettings;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * The security update workflow's intake (A48): reads the vulnerable dependencies GitHub's
 * Dependabot reports for a repository, keeps one record of each, and starts a task to update the
 * package. The task then runs like any other: plan, approval, change, checks, preview, review.
 * Pilot never merges or deploys the fix.
 *
 * Tickets are optional. One is made, or offered, only when the workflow says so and names a Jira
 * project, and never twice for the same vulnerability in the same repository.
 */
class SecurityUpdates
{
    public function __construct(
        private readonly GitHubApp $github,
        private readonly TaskService $tasks,
        private readonly WorkflowService $workflows,
        private readonly JiraClient $jira,
        private readonly JiraApp $jiraApp,
        private readonly JiraConnectionService $jiraConnections,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Reads the repository's open alerts. Ones seen before are updated, not repeated; ones GitHub
     * no longer reports are marked resolved.
     *
     * @return int vulnerabilities seen for the first time
     *
     * @throws InvalidArgumentException saying why the repository can't be scanned
     */
    public function scan(ProjectRepository $repository, ?User $actor = null): int
    {
        if ($repository->isGitLab() || ! $repository->installation) {
            throw new InvalidArgumentException('Security scans read GitHub\'s Dependabot alerts, so they work on GitHub repositories only for now.');
        }

        try {
            $alerts = $this->github->dependabotAlerts($repository->installation->installation_id, $repository->full_name);
        } catch (Throwable $e) {
            $why = match ($e instanceof RequestException ? $e->response->status() : 0) {
                403 => 'Pilot\'s GitHub App can\'t read Dependabot alerts here. Give the App the "Dependabot alerts" read permission, or turn alerts on for the repository.',
                404 => 'Dependabot alerts are turned off for this repository on GitHub.',
                default => $e instanceof TooManyAlerts
                    ? 'This repository has more open Dependabot alerts than Pilot can read in one scan, so nothing was changed. Fix or dismiss some on GitHub, then scan again.'
                    : 'GitHub couldn\'t be asked for this repository\'s alerts. Pilot will try again at the next scan.',
            };
            $repository->update(['security_scan_error' => $why]);

            throw new InvalidArgumentException($why, previous: $e);
        }

        $new = DB::transaction(function () use ($repository, $alerts): int {
            $new = 0;
            $seen = [];

            foreach ($alerts as $alert) {
                $vulnerability = $repository->vulnerabilities()->firstOrNew(['advisory_id' => $alert['advisory_id'], 'package' => mb_substr($alert['package'], 0, 190)]);
                $new += (int) ! $vulnerability->exists;
                $vulnerability->fill([
                    'alert_number' => $alert['number'],
                    'cve_id' => $alert['cve_id'],
                    'ecosystem' => $alert['ecosystem'],
                    'manifest_path' => $alert['manifest_path'] ? mb_substr($alert['manifest_path'], 0, 500) : null,
                    'severity' => in_array($alert['severity'], RepositoryVulnerability::SEVERITIES, true) ? $alert['severity'] : 'unknown',
                    'summary' => mb_substr($alert['summary'], 0, 500),
                    'patched_version' => $alert['patched_version'] ? mb_substr($alert['patched_version'], 0, 100) : null,
                    'vulnerable_range' => $alert['vulnerable_range'] ? mb_substr($alert['vulnerable_range'], 0, 190) : null,
                    // Shown as a link, so only GitHub's own https address is kept.
                    'url' => str_starts_with($alert['url'], 'https://') ? mb_substr($alert['url'], 0, 500) : $repository->webUrl().'/security/dependabot',
                    'state' => RepositoryVulnerability::STATE_OPEN,
                    'first_seen_at' => $vulnerability->first_seen_at ?? now(),
                    'last_seen_at' => now(),
                ])->save();
                $seen[] = $vulnerability->id;
            }

            $repository->vulnerabilities()->open()->whereNotIn('id', $seen)->update(['state' => RepositoryVulnerability::STATE_RESOLVED]);
            $repository->update(['security_scanned_at' => now(), 'security_scan_error' => null]);

            return $new;
        });

        $this->audit->record($repository->project->organisation, $actor, 'security.repository_scanned', $repository, ['open' => count($alerts), 'new' => $new]);

        return $new;
    }

    /**
     * The scheduled run: scans every repository whose workflow asks for it, then starts tasks for
     * the worst vulnerabilities that have none, a few at a time so a long backlog can't spend a
     * team's budget overnight. Tasks start in the name of whoever published the workflow.
     *
     * @return int tasks started
     */
    public function runScheduled(): int
    {
        $started = 0;

        ProjectRepository::query()->onGitHub()->whereNotNull('github_installation_id')->with('project.organisation', 'installation')
            ->chunkById(100, function ($repositories) use (&$started) {
                foreach ($repositories as $repository) {
                    $version = $this->workflows->currentVersionFor($repository);
                    $scan = $version->settings()->securityScan;

                    if ($scan !== 'daily') {
                        continue;
                    }

                    try {
                        $this->scan($repository);
                    } catch (InvalidArgumentException) {
                        continue;
                    }

                    $actor = $version->creator;
                    if (! $actor?->can('createTask', $repository->project)) {
                        continue;
                    }

                    $waiting = $repository->vulnerabilities()->open()->whereNull('task_id')->get()
                        ->sortBy(fn (RepositoryVulnerability $each) => array_search($each->severity, RepositoryVulnerability::SEVERITIES, true))
                        ->take((int) config('pilot.security.tasks_per_scan', 3));

                    foreach ($waiting as $vulnerability) {
                        try {
                            $this->start($vulnerability, $actor);
                            $started++;
                        } catch (Throwable $e) {
                            // Over the plan's task limit, no AI key, and so on: the finding stays listed for a person to start.
                            Log::info('Security task not started', ['vulnerability_id' => $vulnerability->id, 'reason' => $e->getMessage()]);

                            break;
                        }
                    }
                }
            });

        return $started;
    }

    /** Starts the task that fixes a vulnerability, or returns the one it already has. */
    public function start(RepositoryVulnerability $vulnerability, User $actor): Task
    {
        $repository = $vulnerability->repository;
        $project = $repository->project;

        if ($vulnerability->task_id && $vulnerability->task) {
            return $vulnerability->task;
        }

        $reference = $vulnerability->reference();
        $fix = $vulnerability->patched_version ? "The first patched version is {$vulnerability->patched_version}." : 'GitHub lists no patched version yet.';

        $task = $this->tasks->import(
            $project, $actor, $repository, Task::SOURCE_SECURITY,
            // One task for each vulnerability in each repository, however it is started.
            "{$repository->id}:{$vulnerability->advisory_id}:{$vulnerability->package}",
            $vulnerability->url,
            "Update {$vulnerability->package} ({$reference})",
            "GitHub's Dependabot reports a {$vulnerability->severity} severity vulnerability, {$reference}, in the {$vulnerability->ecosystem} package {$vulnerability->package}"
                .($vulnerability->manifest_path ? ", declared in {$vulnerability->manifest_path}" : '').'. '
                .($vulnerability->vulnerable_range ? "Affected versions: {$vulnerability->vulnerable_range}. " : '').$fix."\n\n"
                ."Advisory summary: {$vulnerability->summary}\n\n"
                .'Plan the smallest update that removes the vulnerability: move the package to a patched version, change other packages only where they have to move with it, and say how to check the site still works.',
        );

        $vulnerability->update(['task_id' => $task->id]);
        $this->audit->record($project->organisation, $actor, 'security.task_started', $task, ['advisory' => $vulnerability->advisory_id, 'package' => $vulnerability->package]);

        $settings = $this->workflows->settingsFor($task);

        if ($vulnerability->ticket_key === null && $vulnerability->ticket_state === null && $this->destination($settings) !== null) {
            if ($settings->securityTickets === 'create') {
                try {
                    $this->createTicket($vulnerability, $actor);
                } catch (InvalidArgumentException $e) {
                    // The task matters more than its ticket: leave the ticket as an offer a person can retry.
                    $vulnerability->update(['ticket_state' => RepositoryVulnerability::TICKET_SUGGESTED]);
                }
            } elseif ($settings->securityTickets === 'suggest') {
                $vulnerability->update(['ticket_state' => RepositoryVulnerability::TICKET_SUGGESTED]);
            }
        }

        return $task;
    }

    /**
     * Opens the Jira ticket for a vulnerability, in the project its workflow names. A vulnerability
     * that already has a ticket keeps it.
     *
     * @throws InvalidArgumentException when there is nowhere to make it, or Jira refuses
     */
    public function createTicket(RepositoryVulnerability $vulnerability, User $actor): string
    {
        if ($vulnerability->ticket_key !== null) {
            return $vulnerability->ticket_key;
        }

        $repository = $vulnerability->repository;
        $organisation = $repository->project->organisation;
        $settings = $vulnerability->task ? $this->workflows->settingsFor($vulnerability->task) : $this->workflows->currentVersionFor($repository)->settings();

        if ($settings->securityTickets === 'none' || $this->destination($settings) === null) {
            throw new InvalidArgumentException('This repository\'s workflow doesn\'t say where security tickets go.');
        }

        $connection = $organisation->usesJiraApp() ? $this->jiraApp->actor($organisation, null) : $this->jiraConnections->connectionFor($organisation, $actor);

        if (! $connection || ! $organisation->jira_cloud_id) {
            throw new InvalidArgumentException('Jira isn\'t connected, so the ticket can\'t be created. The task carries on without one.');
        }

        try {
            $key = DB::transaction(function () use ($vulnerability, $connection, $organisation, $settings, $repository): string {
                // Locked, so two people pressing at once still make one ticket.
                $locked = RepositoryVulnerability::whereKey($vulnerability->id)->lockForUpdate()->firstOrFail();

                if ($locked->ticket_key !== null) {
                    return $locked->ticket_key;
                }

                $key = $this->jira->createIssue($connection, $organisation->jira_cloud_id, [
                    'project' => $settings->securityTicketProject,
                    'issue_type' => $settings->securityTicketType,
                    'summary' => "{$locked->reference()}: update {$locked->package} in {$repository->full_name}",
                    'description' => ucfirst($locked->severity)." severity vulnerability {$locked->reference()} in {$locked->package}, found in {$repository->full_name}.\n\n{$locked->summary}\n\n"
                        .($locked->patched_version ? "First patched version: {$locked->patched_version}.\n\n" : '')."Advisory: {$locked->url}",
                    'labels' => $settings->securityTicketLabelList(),
                    'priority' => $settings->securityTicketPriority,
                    'assignee' => $settings->securityTicketAssignee,
                ]);

                $locked->update([
                    'ticket_state' => RepositoryVulnerability::TICKET_CREATED, 'ticket_key' => $key,
                    'ticket_url' => $organisation->jira_site_url ? rtrim($organisation->jira_site_url, '/').'/browse/'.$key : null,
                ]);

                return $key;
            });
        } catch (RequestException $e) {
            Log::warning('Jira refused a security ticket', ['vulnerability_id' => $vulnerability->id, 'status' => $e->response->status()]);

            throw new InvalidArgumentException('Jira didn\'t accept the ticket. Check the project key, issue type, priority and assignee in the workflow\'s security settings.');
        }

        $this->audit->record($organisation, $actor, 'security.ticket_created', $vulnerability->task ?? $repository, ['key' => $key, 'advisory' => $vulnerability->advisory_id, 'package' => $vulnerability->package]);

        return $key;
    }

    public function declineTicket(RepositoryVulnerability $vulnerability, User $actor): void
    {
        if ($vulnerability->ticket_state !== RepositoryVulnerability::TICKET_SUGGESTED) {
            return;
        }

        $vulnerability->update(['ticket_state' => RepositoryVulnerability::TICKET_DECLINED]);
        $this->audit->record($vulnerability->repository->project->organisation, $actor, 'security.ticket_declined', $vulnerability->task ?? $vulnerability->repository, ['advisory' => $vulnerability->advisory_id, 'package' => $vulnerability->package]);
    }

    /** The Jira project security tickets go to, or null when the workflow names none. */
    private function destination(WorkflowSettings $settings): ?string
    {
        return $settings->securityTicketProject !== '' ? $settings->securityTicketProject : null;
    }
}
