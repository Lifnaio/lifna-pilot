<?php

namespace App\Http\Controllers;

use App\Http\Requests\PickUpTicketRequest;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Services\Billing\Billing;
use App\Services\Billing\PlanLimitReached;
use App\Services\CurrentOrganisation;
use App\Services\Tasks\TicketPicker;
use App\Services\Tasks\TicketReference;
use App\Services\Workflows\WorkflowService;
use App\Services\Workflows\WorkflowSettings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;
use InvalidArgumentException;

/**
 * New task's front door: pick up a ticket from any source the team has set up, or switch to describing the work
 * (TaskStartController). A team with no ticket source goes straight to describing it.
 */
class TaskPickUpController extends Controller
{
    public function __construct(
        private readonly CurrentOrganisation $current,
        private readonly TicketPicker $picker,
        private readonly WorkflowService $workflows,
        private readonly Billing $billing,
    ) {}

    public function show(Request $request): View|RedirectResponse
    {
        $organisation = $this->organisation($request);
        $project = $this->picker->project($organisation);
        $sources = $this->picker->sources($organisation);

        if (! $project || $sources === []) {
            return redirect()->route('tasks.create', array_filter(['repository' => $request->integer('repository')]));
        }

        [$text, $source, $repository] = $this->search($request, $project, $sources);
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

        if (! $found['ticket']) {
            return back()->withInput()->with('error', $found['error']);
        }

        // Looked up inside the team, and only among repositories this person can open, so any other id is simply not found.
        $repository = filled($data['repository_id'] ?? null) ? $project->repositories()->findOrFail($data['repository_id']) : null;
        $also = $project->repositories()->whereKey($data['also'] ?? [])->get();
        $workflow = filled($data['workflow_id'] ?? null) ? $organisation->workflows()->findOrFail($data['workflow_id']) : null;
        $existing = $found['ticket']['task'];
        $already = $existing && ! $existing->isWaitingForPickup();

        try {
            $task = $this->picker->pickUp($project, $request->user(), $found['ticket'], $repository, $also, $workflow, $request->boolean('overnight'));
        } catch (PlanLimitReached $e) {
            throw $e;
        } catch (RequestException|ConnectionException) {
            return back()->withInput()->with('error', 'The ticket could not be read. Please try again.');
        } catch (InvalidArgumentException $e) {
            return str_contains($e->getMessage(), 'plan approvals')
                ? back()->withInput()->withErrors(['workflow_id' => $e->getMessage()])
                : back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('projects.tasks.show', [$project, $task])
            ->with('status', $already ? 'This ticket is already a task in Pilot, so here it is.'.($task->archived_at ? ' It is archived; restore it to carry on.' : '') : null);
    }

    /** @param  array<string, mixed>  $ticket */
    private function ticket(Request $request, Organisation $organisation, Project $project, array $ticket, ?ProjectRepository $preferred): View
    {
        // An issue's repository is fixed: only others can be added to it. A Jira ticket can go to any of them.
        $main = $ticket['repository_model'];
        $repositories = $project->repositories()->with(['project.organisation', 'workflow'])->orderBy('full_name')->get();
        $suggested = $main ?? $ticket['suggested']['repository'] ?? $preferred;
        $workflows = $organisation->workflows()->with('latestVersion')->orderByDesc('is_default')->orderBy('name')->get();
        $chosen = $request->session()->hasOldInput('ticket')
            ? collect([$main?->id ?? old('repository_id'), ...(array) old('also', [])])
            : collect([$suggested?->id]);
        $chosen = $chosen->filter()->map(fn ($id) => $repositories->firstWhere('id', (int) $id))->filter()->unique('id')->values();
        $move = $ticket['source'] === 'jira' ? $this->picker->jiraMove($project, $request->user(), $ticket['reference']) : null;

        return view('tasks.pick-up-ticket', [
            'organisation' => $organisation,
            'project' => $project,
            'ticket' => $ticket,
            'main' => $main,
            'repositories' => $repositories,
            'chosen' => $chosen,
            'reason' => $ticket['suggested']['repository'] ? $ticket['suggested']['reason'] : null,
            'workflows' => $workflows,
            'policies' => $this->workflows->policies($repositories, $workflows),
            // A ticket that already has the status it would move to stays where it is.
            'move' => $move !== null && strcasecmp($move, $ticket['status']) !== 0 ? $move : null,
            'suggestsMove' => $chosen->isNotEmpty() && $this->workflows->versionForTask($chosen->first(), $chosen->slice(1))->settings()->ticketUpdates === WorkflowSettings::TICKETS_SUGGEST,
            'planLimit' => $this->billing->taskBlockReason($organisation),
            'hasKey' => $organisation->aiCredentials()->exists(),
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
