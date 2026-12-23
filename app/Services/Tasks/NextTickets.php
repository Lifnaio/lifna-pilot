<?php

namespace App\Services\Tasks;

use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * The tickets assigned to this person, across the team's projects, that nobody has picked up yet: the
 * Overview's "Pick up next". Each project is searched as the person, just like its own overview.
 */
class NextTickets
{
    /** Each project searches Jira, GitHub and GitLab, so a big team's Overview would otherwise make dozens of calls. */
    public const MAX_PROJECTS = 5;

    public function __construct(private readonly TicketBacklog $backlog) {}

    /**
     * @return array{tickets: list<array<string, mixed>>, total: int, errors: list<string>, jira: ?string, github: ?Project, projects: int}
     */
    public function for(Organisation $organisation, User $user, int $limit): array
    {
        $result = ['tickets' => [], 'total' => 0, 'errors' => [], 'jira' => null, 'github' => null, 'projects' => 0];

        $projects = $organisation->projects()->whereHas('repositories')->latest('updated_at')
            ->with(['repositories' => fn ($query) => $query->orderBy('full_name')])->limit(self::MAX_PROJECTS)->get()
            ->filter(fn (Project $project) => $user->can('createTask', $project->setRelation('organisation', $organisation)));
        $tickets = collect();

        foreach ($projects as $project) {
            $backlog = $this->backlog->list($project, $user, [
                'source' => 'all', 'scope' => 'mine', 'status' => 'open', 'label' => '', 'hide_imported' => false, 'use_saved' => true,
            ]);
            $tickets = $tickets->merge(array_map(fn (array $ticket) => [
                ...$ticket,
                'details' => $ticket['details'],
                'project' => $project,
                // Nobody sees a repository in this list, so none is picked for them: the ticket's own Jira project and labels decide.
                'repository' => null,
            ], $backlog['tickets']));

            $result['errors'] = [...$result['errors'], ...array_values($backlog['errors'])];
            $result['jira'] ??= $backlog['jira'];
            $result['github'] ??= $backlog['github'] === 'needs_username' ? $project : null;
        }

        // Two projects can link the same Jira project. A ticket picked up in either is left out; otherwise it shows
        // once, under the most recently active project, or the one that planned it ahead overnight.
        $tickets = $tickets->groupBy(fn (array $ticket) => $ticket['source'].':'.$ticket['reference'])
            ->reject(fn (Collection $copies) => $copies->contains(fn (array $ticket) => ($ticket['task'] !== null && ! $ticket['task']->isWaitingForPickup()) || $ticket['hidden_task'] || $ticket['pickup_blocked'] !== null))
            ->map(fn (Collection $copies) => $copies->firstWhere('task', '!==', null) ?? $copies->first())
            ->sortByDesc(fn (array $ticket) => $ticket['updated']?->getTimestamp() ?? 0)->values();

        return [
            ...$result,
            'tickets' => $tickets->take($limit)->all(),
            'total' => $tickets->count(),
            'errors' => array_values(array_unique($result['errors'])),
            'projects' => $projects->count(),
            'more' => $projects->first() ? route('projects.tickets', $projects->first()) : null,
        ];
    }
}
