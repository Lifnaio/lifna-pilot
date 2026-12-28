<?php

namespace App\Services\Jira;

use App\Models\JiraAccountMatch;
use App\Models\JiraAppInstallation;
use App\Models\JiraConnection;
use App\Models\Organisation;
use App\Models\Task;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Finds a team member's Jira account from ticket data, because Jira's own people search needs a permission
 * (read:jira-user) that every linked account would have to grant again.
 */
class JiraPeople
{
    private const MAX_CHOICES = 8;

    public function __construct(private readonly JiraClient $jira, private readonly JiraConnectionService $connections, private readonly AuditLogger $audit) {}

    /**
     * The person's own Atlassian link says for certain who they are. Without it, their email decides: confirmed in Pilot,
     * and the one that exactly one person on the Jira project's latest tickets has. A name never does, because two people can share one.
     * Last comes the account a teammate confirmed by hand. Null when nobody is certain, so a ticket is never given to a guess.
     */
    public function accountId(Task $task, User $person, JiraConnection|JiraAppInstallation $connection): ?string
    {
        $organisation = $task->project->organisation;
        $own = $this->connections->connectionFor($organisation, $person);
        // Offered again only if this look finds nobody.
        Cache::forget($this->choicesKey($task, $person));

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
        // Checked directly: hasVerifiedEmail() also passes an address nobody confirmed, where an operator turned confirmation off.
        $ids = $people->filter(fn (array $one) => $one['email'] !== null && strcasecmp($one['email'], (string) $person->email) === 0 && $person->email_verified_at !== null)
            ->pluck('id')->unique();

        if ($ids->count() === 1) {
            return $ids->first();
        }

        $confirmed = $organisation->jiraAccountMatches()->where('user_id', $person->id)->where('cloud_id', $organisation->jira_cloud_id)->value('account_id');

        if ($confirmed === null) {
            // Kept for the task page to offer, which must not call Jira itself each time it refreshes.
            Cache::put($this->choicesKey($task, $person), $people->map(fn (array $one) => Arr::except($one, 'email'))->all(), now()->addDay());
        }

        return $confirmed;
    }

    /**
     * The team member a ticket is assigned to, by email where Jira shares it, otherwise by a name only one member has.
     * Only for reading who holds a ticket: giving one to somebody needs accountId(), which never goes by name.
     *
     * @param  array{name: string, email: ?string}  $assignee
     */
    public function teammate(Organisation $organisation, array $assignee): ?User
    {
        $members = $organisation->members()->get(['users.id', 'users.name', 'users.email']);

        if ($assignee['email'] !== null && ($match = $members->first(fn (User $user) => strcasecmp((string) $user->email, $assignee['email']) === 0))) {
            return $match;
        }

        $named = $members->filter(fn (User $user) => mb_strtolower(trim((string) $user->name)) === mb_strtolower(trim($assignee['name'])));

        return $named->count() === 1 ? $named->first() : null;
    }

    /**
     * The Jira accounts a teammate can choose from for this person, those with a name most like theirs first. Empty once
     * a day has passed since Pilot last looked, until someone retries.
     *
     * @return Collection<int, array{id: string, name: string, on: string, as: string, updated: ?string}>
     */
    public function choices(Task $task, User $person): Collection
    {
        $taken = $task->project->organisation->jiraAccountMatches()->where('user_id', '!=', $person->id)->pluck('account_id');

        return collect(Cache::get($this->choicesKey($task, $person), []))->whereNotIn('id', $taken)
            ->sortByDesc(function (array $one) use ($person): float {
                similar_text(mb_strtolower($one['name']), mb_strtolower((string) $person->name), $alike);

                return $alike;
            })->take(self::MAX_CHOICES)->values();
    }

    /** A teammate said which account is this person's. Only one that was offered, so nobody can point a ticket at an id of their own. */
    public function confirm(Task $task, User $person, User $actor, string $accountId): void
    {
        $organisation = $task->project->organisation;
        $choice = $this->choices($task, $person)->firstWhere('id', $accountId)
            ?? throw new InvalidArgumentException('That Jira account can\'t be chosen any more. Retry to see the latest ones.');

        try {
            DB::transaction(function () use ($organisation, $person, $actor, $choice): void {
                $match = $organisation->jiraAccountMatches()->updateOrCreate(['user_id' => $person->id], [
                    'cloud_id' => $organisation->jira_cloud_id, 'account_id' => $choice['id'], 'account_name' => mb_substr($choice['name'], 0, 255), 'confirmed_by' => $actor->id,
                ]);
                $this->audit->record($organisation, $actor, 'jira.account_confirmed', $person, ['account_id' => $match->account_id, 'name' => $match->account_name]);
            });
        } catch (UniqueConstraintViolationException) {
            throw new InvalidArgumentException('Someone has just confirmed that. Reload the page and look again.');
        }
    }

    public function remove(JiraAccountMatch $match, User $actor): void
    {
        DB::transaction(function () use ($match, $actor): void {
            $match->delete();
            $this->audit->record($match->organisation, $actor, 'jira.account_unconfirmed', $match->user, ['account_id' => $match->account_id, 'name' => $match->account_name]);
        });
    }

    private function choicesKey(Task $task, User $person): string
    {
        return "pilot:jira-people:{$task->id}:{$person->id}:{$task->project->organisation->jira_cloud_id}";
    }
}
