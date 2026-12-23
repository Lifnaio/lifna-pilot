<?php

namespace App\Services\Jira;

use App\Models\JiraAppInstallation;
use App\Models\JiraConnection;
use App\Models\Task;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;

/**
 * Finds a team member's Jira account from ticket data, because Jira's own people search needs a permission
 * (read:jira-user) that every linked account would have to grant again.
 */
class JiraPeople
{
    public function __construct(private readonly JiraClient $jira, private readonly JiraConnectionService $connections) {}

    /**
     * The person's own Atlassian link says for certain who they are. Without it, their email decides: confirmed in Pilot,
     * and the one that exactly one person on the Jira project's latest tickets has. A name never does, because two people can share one.
     * Null when nobody is certain, so a ticket is never given to a guess.
     */
    public function accountId(Task $task, User $person, JiraConnection|JiraAppInstallation $connection): ?string
    {
        $organisation = $task->project->organisation;
        $own = $this->connections->connectionFor($organisation, $person);

        if ($own) {
            try {
                if ($id = $this->jira->ownAccountId($own, $organisation->jira_cloud_id)) {
                    return $id;
                }
            } catch (JiraNeedsReconnect|RequestException|ConnectionException) {
                // Their link has lapsed, which says nothing about the ticket: look for them the other way.
            }
        }

        // Checked directly: hasVerifiedEmail() also passes an address nobody confirmed, where an operator turned confirmation off.
        if ($person->email_verified_at === null) {
            return null;
        }

        $ids = collect($this->jira->peopleOn($connection, $organisation->jira_cloud_id, (string) strstr($task->external_id, '-', true)))
            ->filter(fn (array $one) => $one['email'] !== null && strcasecmp($one['email'], (string) $person->email) === 0)
            ->pluck('id')->unique();

        return $ids->count() === 1 ? $ids->first() : null;
    }
}
