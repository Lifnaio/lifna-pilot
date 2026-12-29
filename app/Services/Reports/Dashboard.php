<?php

namespace App\Services\Reports;

use App\Models\Organisation;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\User;
use App\Models\Workflow;
use App\Services\GitHub\GitHubApp;
use App\Services\Repositories\RepositoryAccess;
use App\Services\Tasks\TaskAttention;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Everything the Overview page shows, scoped to one team and to what this person may act on.
 */
class Dashboard
{
    /** Enough to start on; the heading counts them all and links to the rest. */
    private const NEEDS_YOU_LIMIT = 5;

    private const OTHERS_LIMIT = 3;

    public function __construct(
        private readonly SpendReport $spend,
        private readonly TaskAttention $attention,
    ) {}

    /** @return array<string, mixed> */
    public function for(Organisation $organisation, User $user): array
    {
        $projects = $organisation->projects()->get();
        $projectIds = $projects->pluck('id');
        $tasks = fn () => Task::query()->pickedUp()->whereIn('project_id', $projectIds)->with('project:id,name');

        $open = Task::query()->pickedUp()->notArchived()->whereIn('project_id', $projectIds)
            ->openWork()
            ->with(['latestMessage:id,task_id,role,status,error,questions', 'creator:id,name', 'planReviewer:id,name', 'tester:id,name'])->withSharedCount()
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
        $others = $items->where('mine', false);

        return [
            'waiting' => $waiting->take(self::NEEDS_YOU_LIMIT),
            'waitingCount' => $waiting->count(),
            // Everything the person isn't holding: what Pilot is doing, and what sits with a teammate or on GitHub.
            'working' => $others->where('state.group', TaskAttention::WORKING)->take(self::OTHERS_LIMIT)->values(),
            'workingCount' => $others->where('state.group', TaskAttention::WORKING)->count(),
            'withOthers' => $others->whereIn('state.group', [TaskAttention::NEEDS_YOU, TaskAttention::IN_REVIEW])->take(self::OTHERS_LIMIT)->values(),
            // Counted before the lists are cut, so a heading's number is never just the rows shown.
            'withOthersCount' => $others->whereIn('state.group', [TaskAttention::NEEDS_YOU, TaskAttention::IN_REVIEW])->count(),
            'recent' => $this->recent($tasks),
            'pullRequests' => $tasks()->notArchived()->where('status', Task::STATUS_PR_OPEN)->latest('updated_at')->limit(5)->get(),
            'stats' => [
                'pull_requests' => $tasks()->notArchived()->where('status', Task::STATUS_PR_OPEN)->count(),
                'merged' => $tasks()->where('status', Task::STATUS_MERGED)->where('merged_at', '>=', now()->startOfMonth())->count(),
                'overnight' => TaskMessage::query()->where('status', TaskMessage::STATUS_QUEUED)->whereHas('task', fn ($query) => $query->whereIn('project_id', $projectIds))->count(),
            ],
            'spend' => $spend ? [
                'month' => $spend['total']['cost'],
                'daily' => $spend['daily'],
                'budget' => $organisation->monthly_ai_budget ? (float) $organisation->monthly_ai_budget : null,
                'repositories' => $spend['repositories']->take(5)->values(),
            ] : null,
            'setup' => $user->can('manageIntegrations', $organisation) ? $this->setup($organisation, $user, $projects) : [],
            'hasRepositories' => $projects->isNotEmpty() && Project::whereIn('id', $projectIds)->whereHas('repositories')->exists(),
            'pickUp' => $pickUp,
            // Every ticket the team can pick up is listed from its first project, as the repository defaults are.
            'ticketsProject' => $pickUp ? $projects->sortBy('id')->first() : null,
            // A brand-new team sees only the setup list; a team already using Pilot keeps its tasks in view.
            'firstRun' => ! Task::query()->whereIn('project_id', $projectIds)->exists(),
            // Someone who can't change integrations is told whether Pilot is ready, instead of being shown steps they can't do.
            'ready' => $organisation->aiCredentials()->exists() && $projects->isNotEmpty() && Project::whereIn('id', $projectIds)->whereHas('repositories')->exists(),
        ];
    }

    /**
     * Merges and new pull requests from the last two weeks, newest first. Only tasks this person may see are in the
     * query, so a task on a repository they can't read never shows up here.
     *
     * @param  callable(): Builder<Task>  $tasks
     * @return Collection<int, array{icon: string, text: string, title: string, url: string, repository: string, at: CarbonInterface}>
     */
    private function recent(callable $tasks): Collection
    {
        $since = now()->subDays(14);
        $event = fn (Task $task, string $icon, string $text, $at) => [
            'icon' => $icon, 'text' => $text, 'title' => $task->title, 'at' => $at,
            'url' => route('projects.tasks.show', [$task->project_id, $task]),
            'repository' => $task->repository?->shortName() ?? '',
        ];

        $merged = $tasks()->with('repository')->where('status', Task::STATUS_MERGED)->where('merged_at', '>=', $since)->latest('merged_at')->limit(6)->get()
            ->map(fn (Task $task) => $event($task, 'lucide:git-merge', 'Merged'.($task->pull_request_number ? " #{$task->pull_request_number}" : ''), $task->merged_at));
        $opened = $tasks()->with('repository')->notArchived()->where('status', Task::STATUS_PR_OPEN)->where('updated_at', '>=', $since)->latest('updated_at')->limit(6)->get()
            ->map(fn (Task $task) => $event($task, 'lucide:git-pull-request', 'Pull request'.($task->pull_request_number ? " #{$task->pull_request_number}" : '').' open for', $task->updated_at));

        return $merged->concat($opened)->sortByDesc('at')->take(6)->values();
    }

    /** Whether this person is still working through the first-run list, so a finished step can lead back to it. */
    public function settingUp(Organisation $organisation, User $user): bool
    {
        $projects = $organisation->projects()->get();

        return $user->can('manageIntegrations', $organisation)
            && ! Task::query()->whereIn('project_id', $projects->pluck('id'))->exists()
            && $this->setup($organisation, $user, $projects) !== [];
    }

    /**
     * First-run steps, in order: five that Pilot needs before it can plan a first task, then optional ones listed
     * apart. Each opens the page that already does it, so there is no separate wizard, and because every step is
     * read from what the team has actually set up, leaving and coming back resumes where it stopped.
     *
     * A step whose prerequisites aren't done yet ('needs') offers no action, so nobody is sent to a page that can't work.
     *
     * @return list<array{key: string, label: string, description: string, done: bool, url: string, action: string, optional: bool, form?: string, more?: list<array{0: string, 1: string}>, needs?: list<string>}>
     */
    private function setup(Organisation $organisation, User $user, Collection $projects): array
    {
        $projectIds = $projects->pluck('id');
        // Counted for the team: one this person can't see yet is still added.
        $repositories = RepositoryAccess::unrestricted(fn () => $projectIds->isNotEmpty() && Project::whereIn('id', $projectIds)->whereHas('repositories')->exists());
        $git = $organisation->githubInstallations()->exists() || $organisation->gitlabConnections()->exists();
        $key = $organisation->aiCredentials()->exists();
        $steps = [
            // Both providers are offered by name, each opening its own place on the repositories page.
            ['key' => 'git', 'label' => 'Connect GitHub or GitLab', 'description' => 'Pilot works on the repositories your Git provider lets it reach.', 'done' => $git, 'url' => route('repositories.add').(app(GitHubApp::class)->isConfigured() ? '#github' : '#gitlab'), 'action' => app(GitHubApp::class)->isConfigured() ? 'Connect GitHub' : 'Connect GitLab', 'brand' => app(GitHubApp::class)->isConfigured() ? 'github' : 'gitlab', 'optional' => false,
                'more' => app(GitHubApp::class)->isConfigured() ? [['Connect GitLab', route('repositories.add').'#gitlab', 'gitlab']] : []],
            ['key' => 'repository', 'label' => 'Add a repository', 'description' => 'Choose the first repository Pilot should work on.', 'done' => $repositories, 'url' => route('repositories.add'), 'action' => 'Add a repository', 'optional' => false, 'needs' => ['git']],
            ['key' => 'ai', 'label' => 'Add an AI provider key', 'description' => 'Pilot uses your own key to plan and write changes. It is stored encrypted and never shown again.', 'done' => $key, 'url' => route('settings.ai'), 'action' => 'Add a key', 'brand' => 'claude', 'optional' => false],
            ['key' => 'workflow', 'label' => 'Choose a workflow', 'description' => 'How tasks run: plan approvals, testing, and how often Pilot may fix failing checks. The '.Workflow::DEFAULT_NAME.' workflow suits most teams.', 'done' => $this->workflowChosen($organisation), 'url' => route('settings.workflows'), 'action' => 'Review workflows', 'optional' => false, 'form' => route('onboarding.workflow')],
            ['key' => 'task', 'label' => 'Start your first task', 'description' => 'From a Jira ticket, a GitHub issue or your own words. Pilot plans first and waits for your approval before it writes anything.', 'done' => Task::query()->whereIn('project_id', $projectIds)->exists(), 'url' => route('tasks.new'), 'action' => 'New task', 'optional' => false, 'needs' => ['repository', 'ai']],
            ['key' => 'jira', 'label' => 'Connect Jira', 'description' => 'Lets Pilot pick up tickets and suggest updates to them.', 'done' => $organisation->hasJiraSite(), 'url' => route('settings.jira'), 'action' => 'Connect Jira', 'brand' => 'jira', 'optional' => true],
        ];

        // A team that follows GitHub shows people only what their own account can read. Connecting GitHub links it, but not
        // when someone else connected it, so without this step the repositories would stay hidden and the setup stuck.
        if (! $user->hasLinkedGitHub() && $organisation->repository_access === RepositoryAccess::MODE_PROVIDER && $organisation->githubInstallations()->exists()) {
            array_splice($steps, 1, 0, [['key' => 'account', 'label' => 'Link your own GitHub account', 'description' => 'This team follows GitHub\'s permissions, so you see the repositories your account can read.', 'done' => false, 'url' => route('settings.account').'#github', 'action' => 'Link account', 'brand' => 'github', 'optional' => false]]);
        }

        // A personal workspace has no one to invite.
        if (! $organisation->personal) {
            $steps[] = ['key' => 'invite', 'label' => 'Invite your team', 'description' => 'People see tasks only on repositories they can access.', 'done' => $organisation->members()->count() > 1 || $organisation->invitations()->pending()->exists(), 'url' => route('members.index'), 'action' => 'Invite people', 'optional' => true];
        }

        // Once the required steps are done, the list gets out of the way.
        return collect($steps)->reject->optional->every('done') ? [] : $steps;
    }

    /** Keeping the default counts, and so does any sign the team has already shaped its workflows. */
    private function workflowChosen(Organisation $organisation): bool
    {
        return $organisation->workflow_chosen_at !== null
            || $organisation->workflows()->where('is_default', false)->exists()
            || $organisation->workflows()->where('is_default', true)->withCount('versions')->get()->contains(fn (Workflow $workflow) => $workflow->versions_count > 1);
    }
}
