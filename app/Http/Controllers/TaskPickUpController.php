<?php

namespace App\Http\Controllers;

use App\Http\Requests\PickUpTicketRequest;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\Workflow;
use App\Services\Billing\Billing;
use App\Services\Billing\PlanLimitReached;
use App\Services\CurrentOrganisation;
use App\Services\GitHub\GitHubApp;
use App\Services\Jira\JiraClient;
use App\Services\Tasks\SimilarTasks;
use App\Services\Tasks\TaskRepositories;
use App\Services\Tasks\TicketPicker;
use App\Services\Tasks\TicketReference;
use App\Services\Workflows\WorkflowService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;
use InvalidArgumentException;

/**
 * New task's front door: pick up a ticket from any source the team has set up, or switch to describing the work
 * (TaskStartController). Someone with no linked account is shown how to link one first. A team with no ticket source goes
 * straight to describing the work, unless the person asked for a ticket (connect=1).
 */
class TaskPickUpController extends Controller
{
    public function __construct(
        private readonly CurrentOrganisation $current,
        private readonly TicketPicker $picker,
        private readonly TaskRepositories $repositories,
        private readonly WorkflowService $workflows,
        private readonly Billing $billing,
        private readonly JiraClient $jira,
        private readonly GitHubApp $github,
        private readonly SimilarTasks $similar,
    ) {}

    public function show(Request $request): View|RedirectResponse
    {
        $organisation = $this->organisation($request);
        $project = $this->picker->project($organisation);
        $sources = $this->picker->sources($organisation);

        if (! $project || ($sources === [] && ! $request->boolean('connect'))) {
            return redirect()->route('tasks.create', array_filter(['repository' => $request->integer('repository')]));
        }

        [$text, $source, $repository] = $this->search($request, $project, $sources);
        $accounts = $this->picker->accounts($organisation, $request->user());

        // With no account linked nothing can be assigned to them. Anyone already searching, or following a link, carries on.
        if ($sources === [] || (! in_array(true, $accounts, true) && $text === '' && $source === 'all' && ! $request->boolean('search'))) {
            return view('tasks.connect-tickets', [
                'organisation' => $organisation,
                'sources' => $sources,
                'repository' => $repository,
                'jiraAvailable' => $this->jira->isConfigured(),
                'githubAvailable' => $this->github->isConfigured(),
                'canManage' => $request->user()->can('manageIntegrations', $organisation),
                'planLimit' => $this->billing->taskBlockReason($organisation),
            ]);
        }

        $reference = TicketReference::parse($text);
        $found = match (true) {
            $reference !== null => $this->picker->find($project, $request->user(), $reference, $source),
            TicketReference::isUrl($text) => ['ticket' => null, 'error' => 'That isn\'t a link to a ticket. Paste a link to a Jira ticket, or to a GitHub or GitLab issue.', 'jira' => null],
            default => null,
        };

        if ($found && $found['ticket']) {
            return $this->ticket($request, $organisation, $project, $found['ticket'], $repository);
        }

        return view('tasks.pick-up', [
            'organisation' => $organisation,
            'project' => $project,
            'sources' => $sources,
            'source' => $source,
            'text' => $text,
            'repository' => $repository,
            'problem' => $found['error'] ?? null,
            'linkJira' => ($found['jira'] ?? null) === 'link_account',
            'planLimit' => $this->billing->taskBlockReason($organisation),
            // After a link that led nowhere, the person's own tickets are more use than a search for the link's text.
            'list' => route('tasks.new.tickets', array_filter(['q' => $found ? null : $text, 'source' => $source === 'all' ? null : $source, 'repository' => $repository?->id])),
        ]);
    }

    /** The list itself, loaded after the page because it searches Jira, GitHub and GitLab. */
    public function tickets(Request $request): View
    {
        $organisation = $this->organisation($request);
        $project = $this->picker->project($organisation) ?? abort(404);
        [$text, $source, $repository] = $this->search($request, $project, $this->picker->sources($organisation));

        return view('tasks.partials.pick-up-list', [
            'project' => $project,
            'text' => $text,
            'repository' => $repository,
            'result' => $this->picker->list($project, $request->user(), $source, $text, $repository),
        ]);
    }

    public function store(PickUpTicketRequest $request): RedirectResponse
    {
        $organisation = $this->organisation($request);
        $project = $this->picker->project($organisation) ?? abort(404);
        $this->authorize('createTask', $project);

        $data = $request->validated();
        $reference = TicketReference::parse($data['ticket']) ?? abort(422);
        $found = $this->picker->find($project, $request->user(), $reference, $data['source']);

        // Back to this ticket, with everything that was typed, whichever page the form was sent from.
        $again = fn () => redirect()->route('tasks.new', ['q' => $data['ticket'], 'source' => $data['source']])->withInput();

        if (! $found['ticket']) {
            return $again()->with('error', $found['error']);
        }

        $ticket = $found['ticket'];
        $existing = $ticket['task'];

        if ($existing && ! $existing->isWaitingForPickup()) {
            return $this->opened($project, $existing);
        }

        // An issue's own repository always comes first; everything else chosen is added to it.
        $ids = collect([$ticket['repository_model']?->id, $data['repository_id'] ?? null, ...($data['also'] ?? [])])->filter();

        try {
            $chosen = $this->repositories->chosen($organisation, $request->user(), $ids);
        } catch (InvalidArgumentException $e) {
            return $again()->withErrors(['repository_id' => $e->getMessage()]);
        }

        if ($existing && $ids->diff($existing->repositories->modelKeys())->isNotEmpty()) {
            return $again()->with('error', 'Pilot started planning this ticket while you were choosing, in its own repositories. Check them below before you pick it up.');
        }

        $workflow = filled($data['workflow_id'] ?? null) ? $organisation->workflows()->find($data['workflow_id']) : null;

        if (filled($data['workflow_id'] ?? null) && ! $workflow) {
            return $again()->withErrors(['workflow_id' => WorkflowService::UNAVAILABLE]);
        }

        try {
            $task = $this->picker->pickUp($project, $request->user(), $ticket, $chosen->first(), $chosen->slice(1), $workflow, $request->boolean('overnight'));
        } catch (PlanLimitReached $e) {
            throw $e;
        } catch (RequestException|ConnectionException) {
            return $again()->with('error', 'The ticket could not be read. Please try again.');
        } catch (InvalidArgumentException $e) {
            return str_contains($e->getMessage(), 'plan approvals')
                ? $again()->withErrors(['workflow_id' => $e->getMessage()])
                : $again()->with('error', $e->getMessage());
        }

        // Someone else picked it up in the moment since it was read: theirs is the task, with the repositories they chose.
        return $existing || $task->wasRecentlyCreated
            ? redirect()->route('projects.tasks.show', [$project, $task])
            : $this->opened($project, $task);
    }

    private function opened(Project $project, Task $task): RedirectResponse
    {
        return redirect()->route('projects.tasks.show', [$project, $task])
            ->with('status', 'This ticket is already a task in Pilot, so here it is.'.($task->archived_at ? ' It is archived; restore it to carry on.' : ''));
    }

    /** @param  array<string, mixed>  $ticket */
    private function ticket(Request $request, Organisation $organisation, Project $project, array $ticket, ?ProjectRepository $preferred): View
    {
        // An issue's repository is fixed: only others can be added to it. A Jira ticket can go to any of them.
        $main = $ticket['repository_model'];
        $repositories = $project->repositories()->with(['project.organisation', 'workflow'])->orderBy('full_name')->get();
        $suggested = $main ?? $ticket['suggested']['repository'] ?? $preferred;
        // A team that has never opened its workflows gets its default one here, so the page can say what it does.
        $this->workflows->defaultFor($organisation);
        $workflows = $organisation->workflows()->with('latestVersion')->orderByDesc('is_default')->orderBy('name')->get();
        $chosen = $request->session()->hasOldInput('ticket')
            ? collect([$main?->id, old('repository_id'), ...(array) old('also', [])])
            : collect([$suggested?->id]);
        $chosen = $chosen->filter()->map(fn ($id) => $repositories->firstWhere('id', (int) $id))->filter()->unique('id')->values();
        $policies = $this->workflows->policies($repositories, $workflows);
        $waiting = $ticket['task']?->isWaitingForPickup() ? $ticket['task'] : null;
        // A plan made ahead keeps the workflow it was planned with; anything else follows the repository or a choice made here.
        $effects = $ticket['source'] !== 'jira' ? [] : $this->picker->pickupEffects($project, $request->user(), $ticket, $waiting
            ? ['task' => $this->workflows->settingsFor($waiting)]
            : $workflows->filter->latestVersion->mapWithKeys(fn (Workflow $workflow) => [$workflow->id => $workflow->latestVersion->settings()])->all());

        return view('tasks.pick-up-ticket', [
            'organisation' => $organisation,
            'project' => $project,
            'ticket' => $ticket,
            'main' => $main,
            'repositories' => $repositories,
            'chosen' => $chosen,
            'reason' => $ticket['suggested']['repository'] ? $ticket['suggested']['reason'] : null,
            'workflows' => $workflows,
            'policies' => [...$policies, 'pickup' => $effects],
            'effect' => $effects === [] ? null : ($effects['task'] ?? $effects[$policies['repositories'][$chosen->first()?->id]['workflow_id'] ?? 0] ?? null),
            // Shown beside the form, never in its way: only the ticket's own reference says whether it is already a task.
            'similar' => $ticket['task'] === null && ! $ticket['pickup_blocked'] ? $this->similar->to($project, $ticket['title']) : collect(),
            'planLimit' => $this->billing->taskBlockReason($organisation),
            'hasKey' => $organisation->aiCredentials()->exists(),
            // Ticked for someone who chose "Plan overnight" in a ticket list. Only pressing Pick up starts anything.
            'overnight' => $request->session()->hasOldInput('ticket') ? (bool) old('overnight') : $request->boolean('overnight'),
        ]);
    }

    /**
     * @param  array<string, string>  $sources
     * @return array{string, string, ?ProjectRepository}
     */
    private function search(Request $request, Project $project, array $sources): array
    {
        $source = (string) $request->query('source');

        return [
            Str::limit(Str::squish((string) $request->query('q')), 500, ''),
            array_key_exists($source, $sources) ? $source : 'all',
            $request->filled('repository') ? $project->repositories()->find($request->integer('repository')) : null,
        ];
    }

    private function organisation(Request $request): Organisation
    {
        $organisation = $this->current->for($request->user());
        abort_unless($organisation, 404);
        abort_unless((bool) $organisation->roleOf($request->user())?->canCreateTasks(), 403);

        return $organisation;
    }
}
