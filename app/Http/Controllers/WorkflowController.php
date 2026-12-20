<?php

namespace App\Http\Controllers;

use App\Models\Organisation;
use App\Models\Workflow;
use App\Services\CurrentOrganisation;
use App\Services\Workflows\WorkflowService;
use App\Services\Workflows\WorkflowSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use InvalidArgumentException;

class WorkflowController extends Controller
{
    public function __construct(
        private readonly CurrentOrganisation $current,
        private readonly WorkflowService $workflows,
    ) {}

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
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $organisation = $this->organisation($request);
        $this->authorize('manageWorkflows', $organisation);

        $data = $request->validateWithBag('newWorkflow', [
            'name' => ['required', 'string', 'max:80', Rule::unique('workflows')->where('organisation_id', $organisation->id)],
        ]);

        $workflow = $this->workflows->create($organisation, $request->user(), trim($data['name']));

        return redirect()->to(route('settings.workflows').'#workflow-'.$workflow->id)->with('status', "{$workflow->name} added. It starts as a copy of the team default.");
    }

    public function update(Request $request, Workflow $workflow): RedirectResponse
    {
        $organisation = $this->owned($request, $workflow);
        $this->authorize('manageWorkflows', $organisation);

        $data = $request->validateWithBag('workflow'.$workflow->id, [
            'name' => ['required', 'string', 'max:80', Rule::unique('workflows')->where('organisation_id', $organisation->id)->ignore($workflow->id)],
            'live_site' => ['boolean'],
            'answer_reviews' => ['boolean'],
            'fix_failed_checks' => ['boolean'],
            'resolve_conflicts' => ['boolean'],
            'check_fix_limit' => ['sometimes', 'integer', 'min:1', 'max:'.WorkflowSettings::MAX_CHECK_FIX_LIMIT],
            'ticket_updates' => ['sometimes', Rule::in([WorkflowSettings::TICKETS_SUGGEST, WorkflowSettings::TICKETS_AUTOMATIC])],
            'uat' => ['boolean'],
            'uat_before_merge' => ['required', 'boolean'],
        ]);

        $this->workflows->update($workflow, $request->user(), trim($data['name']), new WorkflowSettings(
            answerReviews: $request->boolean('answer_reviews'),
            fixFailedChecks: $request->boolean('fix_failed_checks'),
            resolveConflicts: $request->boolean('resolve_conflicts'),
            uat: $request->boolean('uat'),
            uatBeforeMerge: $request->boolean('uat_before_merge'),
            liveSite: $request->boolean('live_site'),
            checkFixLimit: (int) ($data['check_fix_limit'] ?? $workflow->latestVersion->settings()->checkFixLimit),
            ticketUpdates: $data['ticket_updates'] ?? $workflow->latestVersion->settings()->ticketUpdates,
        ));

        return redirect()->to(route('settings.workflows').'#workflow-'.$workflow->id)->with('status', "{$workflow->name} saved. New tasks follow it; tasks already under way keep the rules they started with.");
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
