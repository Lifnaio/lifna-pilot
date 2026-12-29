<?php

namespace App\Http\Controllers;

use App\Models\JiraProjectLink;
use App\Models\Organisation;
use App\Models\ProjectRepository;
use App\Models\Workflow;
use App\Services\CurrentOrganisation;
use App\Services\Jira\JiraStatusCheck;
use App\Services\Workflows\JiraSteps;
use App\Services\Workflows\WorkflowOverview;
use App\Services\Workflows\WorkflowService;
use App\Services\Workflows\WorkflowSettings;
use App\Services\Workflows\WorkflowTemplates;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use InvalidArgumentException;

class WorkflowController extends Controller
{
    /** The wizard's steps, so saving a draft comes back to the one that was open. */
    private const STEPS = ['plan', 'build', 'followups', 'uat', 'merge', 'scan', 'check'];

    public function __construct(
        private readonly CurrentOrganisation $current,
        private readonly WorkflowService $workflows,
        private readonly JiraStatusCheck $jira,
    ) {}

    /** The workflow library: the team's workflows, and for people who manage them the templates to start another from. */
    public function index(Request $request): View
    {
        $organisation = $this->organisation($request);
        $this->workflows->defaultFor($organisation);

        return view('settings.workflows', [
            'organisation' => $organisation,
            'workflows' => $organisation->workflows()
                ->with(['latestVersion', 'repositories.project'])
                ->orderByDesc('is_default')->orderBy('name')->get(),
            'defaultRepositories' => $organisation->projects()->with('repositories')->get()
                ->flatMap->repositories->whereNull('workflow_id')->values(),
            'templates' => WorkflowTemplates::all(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $organisation = $this->organisation($request);
        $this->authorize('manageWorkflows', $organisation);

        $data = $request->validateWithBag('newWorkflow', [
            'name' => ['required', 'string', 'max:80', Rule::unique('workflows')->where('organisation_id', $organisation->id)],
            'template' => ['sometimes', 'string', Rule::in(array_keys(WorkflowTemplates::all()))],
        ]);

        $workflow = $this->workflows->createFromTemplate($organisation, $request->user(), trim($data['name']), $data['template'] ?? WorkflowTemplates::CUSTOM);

        return redirect()->route('settings.workflows.edit', $workflow)->with('status', isset($data['template']) && $data['template'] !== WorkflowTemplates::CUSTOM
            ? "{$workflow->name} added from the ".WorkflowTemplates::all()[$data['template']]['name'].' template. Change any step, then point repositories at it.'
            : "{$workflow->name} added. It starts as a copy of the team default.");
    }

    /** Everything the published workflow does, for everyone in the team. Changing it is a separate page. */
    public function show(Request $request, Workflow $workflow): View
    {
        $organisation = $this->owned($request, $workflow);
        $workflow->load(['latestVersion', 'repositories', 'draftAuthor']);
        $settings = $workflow->latestVersion->settings();
        $links = $this->jira->links($organisation);
        $statuses = $this->jira->statuses($organisation, $request->user(), $links);
        $usual = $this->usual($workflow, $links);

        return view('settings.workflow-summary', [
            ...$this->overview($request, $workflow, $settings, $links, $statuses),
            'workflow' => $workflow,
            'settings' => $settings,
            'glance' => WorkflowOverview::glance($settings),
            'jiraProjects' => WorkflowOverview::projects($settings, $usual, $statuses),
            'otherLinks' => $links->diff($usual)->values(),
            'problems' => $this->jira->problems($settings, $usual, $statuses),
            'versions' => $workflow->versions()->with('creator:id,name')->orderByDesc('version')->limit(10)->get(),
            'repositories' => $this->repositories($organisation, $workflow),
        ]);
    }

    /** The wizard, for owners and admins. */
    public function edit(Request $request, Workflow $workflow): View
    {
        $organisation = $this->owned($request, $workflow);
        $this->authorize('manageWorkflows', $organisation);
        $workflow->load(['latestVersion', 'repositories', 'draftAuthor']);
        $published = $workflow->latestVersion->settings();
        $settings = $workflow->draft() ?? $published;
        $links = $this->jira->links($organisation);
        $statuses = $this->jira->statuses($organisation, $request->user(), $links);

        return view('settings.workflow', [
            ...$this->overview($request, $workflow, $settings, $links, $statuses),
            'editing' => true,
            'statuses' => $statuses,
            'usualLinks' => $this->usual($workflow, $links),
            'jira' => JiraSteps::effective($settings, $links),
            'publishedJira' => JiraSteps::effective($published, $links),
            'problems' => [...$settings->problems(), ...$this->jira->problems($settings, $links, $statuses)],
            'organisation' => $organisation,
            'workflow' => $workflow,
            'published' => $published,
            'settings' => $settings,
            'isDraft' => $workflow->draft() !== null,
            'repositories' => $this->repositories($organisation, $workflow),
        ]);
    }

    /** @return Collection<int, ProjectRepository> */
    private function repositories(Organisation $organisation, Workflow $workflow): Collection
    {
        return $workflow->is_default
            ? $organisation->projects()->with('repositories')->get()->flatMap->repositories->filter(fn ($repository) => $repository->workflow_id === null || $repository->workflow_id === $workflow->id)->values()
            : $workflow->repositories;
    }

    public function update(Request $request, Workflow $workflow): RedirectResponse
    {
        $organisation = $this->owned($request, $workflow);
        $this->authorize('manageWorkflows', $organisation);

        $data = $request->validateWithBag('workflow'.$workflow->id, [
            'name' => ['required', 'string', 'max:80', Rule::unique('workflows')->where('organisation_id', $organisation->id)->ignore($workflow->id)],
            'action' => ['sometimes', Rule::in(['draft', 'publish'])],
            'step' => ['sometimes', 'nullable', Rule::in(self::STEPS)],
            ...$this->settingRules(),
        ]);
        $links = $this->jira->links($organisation);
        $settings = $this->settingsFrom($request, $workflow, $data, $links);
        $name = trim($data['name']);
        $back = redirect()->route('settings.workflows.edit', $workflow);

        // Pressed with nothing changed: say so, rather than claim something was saved or published.
        if (isset($data['action']) && $workflow->draft() === null && $name === $workflow->name && $settings->equals($workflow->latestVersion->settings())) {
            return $back->with('status', "Nothing has changed, so version {$workflow->latestVersion->version} stays in use.");
        }

        // The builder saves a draft or publishes one; a plain save (no action) puts the change into effect at once.
        if (($data['action'] ?? null) === 'draft') {
            $workflow->update(['name' => $name]);
            $this->workflows->saveDraft($workflow, $request->user(), $settings);

            return (filled($data['step'] ?? null) ? $back->withFragment('step-'.$data['step']) : $back)->with('status', 'Draft saved. Nothing changes for tasks or repositories until you publish it.');
        }

        // Checked only against what Jira says now; when it can't be read, the choices stand.
        if ($problems = [...$settings->problems(), ...$this->jira->problems($settings, $links, $this->jira->statuses($organisation, $request->user(), $links))]) {
            if (($data['action'] ?? null) === 'publish') {
                $workflow->update(['name' => $name]);
                $this->workflows->saveDraft($workflow, $request->user(), $settings);
            }

            return $back->withFragment('step-check')->withInput()->with('error', 'This workflow can\'t be published yet. '.implode(' ', $problems));
        }

        $this->workflows->update($workflow, $request->user(), $name, $settings);
        $this->workflows->discardDraft($workflow, $request->user());

        return redirect()->to(route('settings.workflows').'#workflow-'.$workflow->id)
            ->with('status', "{$workflow->name} saved. New tasks follow it; tasks already under way keep the rules they started with.");
    }

    /**
     * What the workflow would do to an example task, as the form stands. It reads settings and, when asked, Jira: nothing is saved and no
     * ticket, task or comment is touched.
     */
    public function preview(Request $request, Workflow $workflow): View
    {
        $organisation = $this->owned($request, $workflow);
        // The summary shows the version in use and sends no form; only people who can change the workflow have one to send.
        $asSaved = $request->boolean('published') || ! $request->user()->can('manageWorkflows', $organisation);
        $data = $request->validate([...($asSaved ? [] : $this->settingRules()), 'example' => ['nullable', 'string', 'max:50'], 'check_moves' => ['sometimes', 'boolean']]);
        $links = $this->jira->links($organisation);

        $settings = $asSaved ? $workflow->latestVersion->settings() : $this->settingsFrom($request, $workflow, $data, $links);

        return view('settings.partials.workflow-overview', [
            ...$this->overview($request, $workflow, $settings, $links, $this->jira->statuses($organisation, $request->user(), $links), checkMoves: $request->boolean('check_moves')),
            'editing' => ! $asSaved,
        ]);
    }

    /**
     * @param  Collection<int, JiraProjectLink>  $links
     * @param  array<string, list<array{id: string, name: string, category: string}>>  $statuses
     * @return array<string, mixed>
     */
    private function overview(Request $request, Workflow $workflow, WorkflowSettings $settings, Collection $links, array $statuses, bool $checkMoves = false): array
    {
        $asked = $request->input('example');
        $link = $asked === 'none' ? null : ($links->firstWhere('jira_project_key', $asked) ?? $this->usual($workflow, $links)->first() ?? $links->first());
        $known = $link ? $statuses[$link->jira_project_key] ?? null : null;

        return [
            'lanes' => WorkflowOverview::compared(WorkflowOverview::lanes($settings, $link, $known), WorkflowOverview::lanes($workflow->latestVersion->settings(), $link, $known)),
            'example' => $link?->jira_project_key,
            'links' => $links,
            'moves' => $checkMoves && $link && $known ? $this->jira->moves($settings, $link, $request->user(), $known) : null,
            'checkable' => $known !== null && collect(JiraSteps::order($settings))->contains(fn (string $event) => $link->following($settings)->statusFor($event) !== null),
            'canManage' => $request->user()->can('manageWorkflows', $workflow->organisation),
            'editing' => false,
        ];
    }

    /**
     * The Jira projects whose tickets normally go to a repository that follows this workflow. Labels can still send others here.
     *
     * @param  Collection<int, JiraProjectLink>  $links
     * @return Collection<int, JiraProjectLink>
     */
    private function usual(Workflow $workflow, Collection $links): Collection
    {
        return $links->filter(fn (JiraProjectLink $link) => ($repository = $link->repositoryForTickets()) && $this->workflows->workflowFor($repository)->is($workflow))->values();
    }

    /** @return array<string, list<mixed>> */
    private function settingRules(): array
    {
        return [
            'live_site' => ['boolean'],
            'answer_reviews' => ['boolean'],
            'fix_failed_checks' => ['boolean'],
            'resolve_conflicts' => ['boolean'],
            'check_fix_limit' => ['sometimes', 'integer', 'min:1', 'max:'.WorkflowSettings::MAX_CHECK_FIX_LIMIT],
            'ticket_updates' => ['sometimes', Rule::in([WorkflowSettings::TICKETS_SUGGEST, WorkflowSettings::TICKETS_AUTOMATIC])],
            'plan_approvals' => ['sometimes', 'integer', 'min:1', 'max:'.WorkflowSettings::MAX_PLAN_APPROVALS],
            'build' => ['sometimes', 'boolean'],
            'security_tickets' => ['sometimes', Rule::in(array_keys(WorkflowSettings::SECURITY_TICKETS))],
            'security_scan' => ['sometimes', Rule::in(array_keys(WorkflowSettings::SECURITY_SCANS))],
            'security_ticket_project' => ['sometimes', 'nullable', 'string', 'max:20'],
            'security_ticket_type' => ['sometimes', 'nullable', 'string', 'max:60'],
            'security_ticket_labels' => ['sometimes', 'nullable', 'string', 'max:190'],
            'security_ticket_priority' => ['sometimes', 'nullable', 'string', 'max:60'],
            'security_ticket_assignee' => ['sometimes', 'nullable', 'string', 'max:128'],
            // The wizard asks one question about testing; uat and uat_before_merge say the same as two.
            'testing' => ['sometimes', Rule::in(['before', 'after', 'none'])],
            'uat' => ['boolean'],
            'uat_before_merge' => ['required_without:testing', 'boolean'],
            'jira' => ['sometimes', 'array:'.implode(',', JiraSteps::EVENTS)],
            'jira.*.moves' => ['sometimes', Rule::in(array_keys(JiraSteps::MODES))],
            'jira.*.comments' => ['sometimes', Rule::in(array_keys(JiraSteps::MODES))],
            'jira.*.assign' => ['sometimes', 'boolean'],
            'jira.*.projects' => ['sometimes', 'array', 'max:50'],
            'jira.*.projects.*.status' => ['sometimes', 'nullable', 'string', 'regex:/^[1-9][0-9]{0,17}$/'],
            'jira.*.projects.*.comment' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  Collection<int, JiraProjectLink>  $links
     */
    private function settingsFrom(Request $request, Workflow $workflow, array $data, Collection $links): WorkflowSettings
    {
        $current = $workflow->draft() ?? $workflow->latestVersion->settings();
        $build = $request->has('build') ? $request->boolean('build') : $current->build;
        $testing = $data['testing'] ?? ($request->boolean('uat') ? ($request->boolean('uat_before_merge') ? 'before' : 'after') : 'none');

        // The wizard leaves these questions out when the workflow stops at the plan, so they are off whatever was sent.
        return new WorkflowSettings(
            answerReviews: $build && $request->boolean('answer_reviews'),
            fixFailedChecks: $build && $request->boolean('fix_failed_checks'),
            resolveConflicts: $build && $request->boolean('resolve_conflicts'),
            uat: $build && $testing !== 'none',
            uatBeforeMerge: match ($data['testing'] ?? null) {
                'before' => true,
                'after' => false,
                'none' => $current->uatBeforeMerge,
                default => $request->boolean('uat_before_merge'),
            },
            liveSite: $request->boolean('live_site'),
            checkFixLimit: (int) ($data['check_fix_limit'] ?? $current->checkFixLimit),
            ticketUpdates: $data['ticket_updates'] ?? $current->ticketUpdates,
            planApprovals: (int) ($data['plan_approvals'] ?? $current->planApprovals),
            build: $build,
            securityTickets: $data['security_tickets'] ?? $current->securityTickets,
            securityScan: $build ? ($data['security_scan'] ?? $current->securityScan) : 'off',
            securityTicketProject: array_key_exists('security_ticket_project', $data) ? strtoupper(trim((string) $data['security_ticket_project'])) : $current->securityTicketProject,
            securityTicketType: array_key_exists('security_ticket_type', $data) ? (trim((string) $data['security_ticket_type']) ?: 'Task') : $current->securityTicketType,
            securityTicketLabels: array_key_exists('security_ticket_labels', $data) ? trim((string) $data['security_ticket_labels']) : $current->securityTicketLabels,
            securityTicketPriority: array_key_exists('security_ticket_priority', $data) ? trim((string) $data['security_ticket_priority']) : $current->securityTicketPriority,
            securityTicketAssignee: array_key_exists('security_ticket_assignee', $data) ? trim((string) $data['security_ticket_assignee']) : $current->securityTicketAssignee,
            jira: $this->jiraFrom($data, $current, $links),
        );
    }

    /**
     * The Jira choices as sent, for this team's own Jira projects only. A form that sends what already happens leaves the workflow as it
     * was, so opening and saving one from before it held these doesn't make a new version.
     *
     * @param  array<string, mixed>  $data
     * @param  Collection<int, JiraProjectLink>  $links
     * @return array<string, mixed>|null
     */
    private function jiraFrom(array $data, WorkflowSettings $current, Collection $links): ?array
    {
        if (! isset($data['jira'])) {
            return $current->jira;
        }

        $steps = $before = JiraSteps::effective($current, $links);

        foreach ($data['jira'] as $event => $step) {
            foreach (['moves', 'comments', 'assign'] as $field) {
                $steps[$event][$field] = $step[$field] ?? $steps[$event][$field];
            }
            foreach (array_intersect_key($step['projects'] ?? [], $links->keyBy('jira_project_key')->all()) as $key => $choice) {
                $steps[$event]['projects'][$key] = [...$steps[$event]['projects'][$key], ...$choice];
            }
        }

        $steps = JiraSteps::clean($steps);

        return $steps == JiraSteps::clean($before) ? $current->jira : $steps;
    }

    public function discardDraft(Request $request, Workflow $workflow): RedirectResponse
    {
        $organisation = $this->owned($request, $workflow);
        $this->authorize('manageWorkflows', $organisation);

        $this->workflows->discardDraft($workflow, $request->user());

        return redirect()->route('settings.workflows.show', $workflow)->with('status', 'Draft discarded. The workflow is as it was last published.');
    }

    public function makeDefault(Request $request, Workflow $workflow): RedirectResponse
    {
        $organisation = $this->owned($request, $workflow);
        $this->authorize('manageWorkflows', $organisation);

        $this->workflows->makeDefault($workflow, $request->user());

        return redirect()->route('settings.workflows')->with('status', "{$workflow->name} is now the team default.");
    }

    public function destroy(Request $request, Workflow $workflow): RedirectResponse
    {
        $organisation = $this->owned($request, $workflow);
        $this->authorize('manageWorkflows', $organisation);

        try {
            $this->workflows->delete($workflow, $request->user());
        } catch (InvalidArgumentException $e) {
            return redirect()->to(route('settings.workflows').'#workflow-'.$workflow->id)->with('error', $e->getMessage());
        }

        return redirect()->route('settings.workflows')->with('status', "{$workflow->name} removed.");
    }

    private function organisation(Request $request): Organisation
    {
        $organisation = $this->current->for($request->user());
        abort_unless($organisation, 404);

        return $organisation;
    }

    /** Only the current team's workflows; anyone else's is a 404 so ids can't be probed. */
    private function owned(Request $request, Workflow $workflow): Organisation
    {
        $organisation = $this->organisation($request);
        abort_unless($workflow->organisation_id === $organisation->id, 404);

        return $organisation;
    }
}
