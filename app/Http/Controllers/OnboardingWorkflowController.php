<?php

namespace App\Http\Controllers;

use App\Services\CurrentOrganisation;
use App\Services\Workflows\WorkflowService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class OnboardingWorkflowController extends Controller
{
    public function __invoke(Request $request, CurrentOrganisation $current, WorkflowService $workflows): RedirectResponse
    {
        $organisation = $current->for($request->user());
        abort_unless($organisation, 404);
        $this->authorize('manageWorkflows', $organisation);

        $workflow = $workflows->keepDefault($organisation, $request->user());

        return redirect()->route('dashboard')->with('status', "Tasks will follow {$workflow->name}. You can change it under Workflows at any time.");
    }
}
