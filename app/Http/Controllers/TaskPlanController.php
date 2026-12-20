<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\Task;
use App\Models\TaskPlan;
use App\Services\Tasks\PlanService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class TaskPlanController extends Controller
{
    public function __construct(private readonly PlanService $plans) {}

    public function approve(Request $request, Project $project, Task $task, TaskPlan $plan): RedirectResponse
    {
        $this->authorizePlan($project, $task, $plan);

        try {
            $this->plans->approve($plan, $request->user());
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        // A workflow can ask for more than one approver; say so rather than claim the plan is approved.
        $approved = $plan->fresh()->status === TaskPlan::STATUS_APPROVED;

        return redirect()->route('projects.tasks.show', [$project, $task])->with('status', $approved
            ? "Plan v{$plan->version} approved."
            : "Your approval of plan v{$plan->version} is recorded. It needs another approver before Pilot starts.");
    }

    public function requestChanges(Request $request, Project $project, Task $task, TaskPlan $plan): RedirectResponse
    {
        $this->authorizePlan($project, $task, $plan);
        $data = $request->validate(['note' => ['required', 'string', 'max:5000']]);

        try {
            $this->plans->requestChanges($plan, $request->user(), $data['note']);
        } catch (InvalidArgumentException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->to(route('projects.tasks.show', [$project, $task]).'#latest');
    }

    private function authorizePlan(Project $project, Task $task, TaskPlan $plan): void
    {
        $this->authorize('view', $project);
        abort_unless($plan->task_id === $task->id, 404);
        $this->authorize('approvePlan', $project);
    }
}
