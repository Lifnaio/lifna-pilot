<?php

namespace App\Services\Reports;

use App\Models\JiraComment;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\TaskPlan;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Everything the Overview page shows, scoped to one team and to what this person may act on.
 */
class Dashboard
{
    public function __construct(private readonly SpendReport $spend) {}

    /** @return array<string, mixed> */
    public function for(Organisation $organisation, User $user): array
    {
        $projects = $organisation->projects()->get();
        $projectIds = $projects->pluck('id');
        $approvable = $projects->filter(fn (Project $project) => $user->can('approvePlan', $project))->pluck('id');
        $tasks = fn () => Task::query()->whereIn('project_id', $projectIds)->with('project:id,name');

        $canSeeSpend = $user->can('viewReports', $organisation);
        $spend = $canSeeSpend ? $this->spend->for($organisation, now()->startOfMonth(), now()) : null;

        return [
            'waiting' => $this->waiting($approvable, $tasks),
            'active' => $tasks()->whereNotIn('status', [...Task::FINISHED, Task::STATUS_COMMENT_POSTED])->latest('updated_at')->limit(6)->get(),
            'merged' => $tasks()->where('status', Task::STATUS_MERGED)->where('merged_at', '>=', now()->subDays(14))->latest('merged_at')->limit(5)->get(),
            'stats' => [
                'active' => $tasks()->whereNotIn('status', [...Task::FINISHED, Task::STATUS_COMMENT_POSTED])->count(),
                'pull_requests' => $tasks()->where('status', Task::STATUS_PR_OPEN)->count(),
                'merged' => $tasks()->where('status', Task::STATUS_MERGED)->where('merged_at', '>=', now()->startOfMonth())->count(),
                'overnight' => TaskMessage::query()->where('status', TaskMessage::STATUS_QUEUED)->whereHas('task', fn ($query) => $query->whereIn('project_id', $projectIds))->count(),
            ],
            'spend' => $spend ? [
                'month' => $spend['total']['cost'],
                'daily' => $spend['daily'],
                'budget' => $organisation->monthly_ai_budget ? (float) $organisation->monthly_ai_budget : null,
            ] : null,
            'setup' => $user->can('manageIntegrations', $organisation) ? $this->setup($organisation, $projects) : [],
            'projects' => $projects->sortByDesc('updated_at')->take(5)->values(),
        ];
    }

    /**
     * Work that is waiting on this person: plans and support comments they can approve.
     *
     * @param  Collection<int, int>  $approvable
     * @return Collection<int, array{task: Task, label: string, icon: string}>
     */
    private function waiting(Collection $approvable, callable $tasks): Collection
    {
        $plans = $tasks()->whereIn('project_id', $approvable)
            ->whereHas('plans', fn ($query) => $query->where('status', TaskPlan::STATUS_PROPOSED))
            ->get()->map(fn (Task $task) => ['task' => $task, 'label' => 'Plan to approve', 'icon' => 'lucide:clipboard-check']);

        $comments = $tasks()->whereIn('project_id', $approvable)
            ->whereHas('jiraComments', fn ($query) => $query->where('status', JiraComment::STATUS_PROPOSED))
            ->get()->map(fn (Task $task) => ['task' => $task, 'label' => 'Jira comment to post', 'icon' => 'lucide:message-square-quote']);

        return $plans->concat($comments)->sortByDesc(fn ($item) => $item['task']->updated_at)->take(8)->values();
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
