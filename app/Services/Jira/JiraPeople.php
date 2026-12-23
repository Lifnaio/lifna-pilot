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
     * The person's own Atlassian link says for certain who they are. Without it, they are looked for among the people on
     * the Jira project's latest tickets: by email where Jira shares it, otherwise by a full name that only one person has.
     * Null when nobody is a sure match, so a ticket is never given to a guess.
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

        $people = collect($this->jira->peopleOn($connection, $organisation->jira_cloud_id, (string) strstr($task->external_id, '-', true)));
        $byEmail = $people->first(fn (array $one) => $one['email'] !== null && strcasecmp($one['email'], (string) $person->email) === 0);

        if ($byEmail) {
            return $byEmail['id'];
        }

        $same = fn (?string $name) => mb_strtolower(trim((string) $name)) === mb_strtolower(trim((string) $person->name));
        // Someone whose email Jira does share, and isn't this person's, only has the same name.
        $named = $people->filter(fn (array $one) => $one['email'] === null && $same($one['name']));
        $members = $organisation->members()->get(['users.id', 'users.name'])->filter(fn (User $member) => $same($member->name));

        return $named->count() === 1 && $members->count() === 1 ? $named->first()['id'] : null;
    }
}
