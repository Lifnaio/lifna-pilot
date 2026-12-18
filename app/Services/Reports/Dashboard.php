<?php

namespace App\Services\Reports;

use App\Models\Organisation;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\User;
use App\Services\Tasks\TaskAttention;
use Illuminate\Support\Collection;

/**
 * Everything the Overview page shows, scoped to one team and to what this person may act on.
 */
class Dashboard
{
    public function __construct(
        private readonly SpendReport $spend,
        private readonly TaskAttention $attention,
        private readonly DashboardLayout $layout,
    ) {}

    /** @return array<string, mixed> */
    public function for(Organisation $organisation, User $user): array
    {
        $projects = $organisation->projects()->get();
        $projectIds = $projects->pluck('id');
        $tasks = fn () => Task::query()->pickedUp()->whereIn('project_id', $projectIds)->with('project:id,name');

        $open = Task::query()->pickedUp()->notArchived()->whereIn('project_id', $projectIds)
            ->whereNotIn('status', [...Task::FINISHED, Task::STATUS_COMMENT_POSTED])
            ->with(['latestMessage:id,task_id,role,status', 'creator:id,name'])->withSharedCount()
            ->latest('updated_at')->limit(500)->get()
            ->each(fn (Task $task) => $task->setRelation('project', $projects->firstWhere('id', $task->project_id)));
        $items = $this->attention->forUser($user, $open);

        // Of the tasks waiting on this person, the ones they started or were added to come first.
        $sharedWithYou = $open->isEmpty() ? collect() : Task::query()->whereIn('id', $open->pluck('id'))
            ->whereHas('collaborators', fn ($query) => $query->whereKey($user->id))->pluck('id');
        $waiting = $items->where('mine', true)
            ->map(fn (array $item) => [...$item, 'yours' => $item['task']->created_by === $user->id || $sharedWithYou->contains($item['task']->id)])
            ->sortByDesc('yours')->values();

        $canSeeSpend = $user->can('viewReports', $organisation);
        $spend = $canSeeSpend ? $this->spend->for($organisation, now()->startOfMonth(), now()) : null;

        $pickUp = $projects->isNotEmpty() && $user->can('createTask', $projects->first());
        $available = array_keys(array_filter([
            ...array_fill_keys(array_keys(DashboardLayout::CARDS), true),
            'pick-up-next' => $pickUp,
            'spend-chart' => $spend !== null,
            'spend-by-project' => $spend !== null,
        ]));

        return [
            'waiting' => $waiting->take(8),
            'waitingCount' => $waiting->count(),
            'active' => $items->where('mine', false)->take(8)->groupBy(fn ($item) => $item['state']['group']),
            'merged' => $tasks()->where('status', Task::STATUS_MERGED)->where('merged_at', '>=', now()->subDays(14))->latest('merged_at')->limit(5)->get(),
            'pullRequests' => $tasks()->notArchived()->where('status', Task::STATUS_PR_OPEN)->latest('updated_at')->limit(5)->get(),
            'stats' => [
                'active' => $tasks()->notArchived()->whereNotIn('status', [...Task::FINISHED, Task::STATUS_COMMENT_POSTED])->count(),
                'pull_requests' => $tasks()->notArchived()->where('status', Task::STATUS_PR_OPEN)->count(),
                'merged' => $tasks()->where('status', Task::STATUS_MERGED)->where('merged_at', '>=', now()->startOfMonth())->count(),
                'overnight' => TaskMessage::query()->where('status', TaskMessage::STATUS_QUEUED)->whereHas('task', fn ($query) => $query->whereIn('project_id', $projectIds))->count(),
            ],
            'spend' => $spend ? [
                'month' => $spend['total']['cost'],
                'daily' => $spend['daily'],
                'budget' => $organisation->monthly_ai_budget ? (float) $organisation->monthly_ai_budget : null,
                'projects' => $spend['projects']->take(5)->values(),
            ] : null,
            'setup' => $user->can('manageIntegrations', $organisation) ? $this->setup($organisation, $projects) : [],
            'projects' => $projects->sortByDesc('updated_at')->take(5)->values(),
            'pickUp' => $pickUp,
            'layout' => $this->layout->for($user, $available),
        ];
    }

    /** @return list<array{label: string, done: bool, url: string}> */
    private function setup(Organisation $organisation, Collection $projects): array
    {
        $first = $projects->first();
        $steps = [
            ['label' => 'Add an AI provider key', 'done' => $organisation->aiCredentials()->exists(), 'url' => route('settings.ai')],
            ['label' => 'Create a project', 'done' => $first !== null, 'url' => route('projects.create')],
            [
                'label' => 'Connect GitHub and add a repository',
                'done' => $organisation->githubInstallations()->exists() && Project::whereIn('id', $projects->pluck('id'))->whereHas('repositories')->exists(),
                'url' => $first ? route('projects.repositories.create', $first) : route('projects.create'),
            ],
            ['label' => 'Connect Jira (optional)', 'done' => $organisation->hasJiraSite(), 'url' => route('settings.jira')],
        ];

        // Once everything that matters is done, the checklist gets out of the way.
        return collect($steps)->take(3)->every('done') ? [] : $steps;
    }
}
