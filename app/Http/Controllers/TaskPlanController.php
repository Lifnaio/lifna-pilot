<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\Task;
use App\Models\TaskPlan;
use App\Models\User;
use App\Services\Tasks\PlanReviewers;
use App\Services\Tasks\PlanService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class TaskPlanController extends Controller
{
    public function __construct(private readonly PlanService $plans, private readonly PlanReviewers $reviewers) {}

    public function approve(Request $request, Project $project, Task $task, TaskPlan $plan): RedirectResponse
    {
        $this->authorizePlan($project, $task, $plan);
        $data = $request->validate(['pull_request' => ['sometimes', 'integer'], 'branch' => ['required_with:pull_request', 'string', 'max:255']]);
        $confirmed = isset($data['pull_request']) ? ['number' => (int) $data['pull_request'], 'branch' => $data['branch']] : null;

        try {
            $this->plans->approve($plan, $request->user(), confirmed: $confirmed);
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

    /** The plan isn't needed: finish the task, or have Pilot draft a comment for the ticket instead (A65). */
    public function reject(Request $request, Project $project, Task $task, TaskPlan $plan): RedirectResponse
    {
        $this->authorizePlan($project, $task, $plan);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:5000'], 'comment' => ['sometimes', 'boolean']]);
        $comment = (bool) ($data['comment'] ?? false);

        try {
            $this->plans->reject($plan, $request->user(), $data['reason'] ?? null, $comment);
        } catch (InvalidArgumentException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return $comment
            ? redirect()->to(route('projects.tasks.show', [$project, $task]).'#latest')
            : redirect()->route('projects.tasks.show', [$project, $task])->with('status', "Plan v{$plan->version} rejected.");
    }

    public function finish(Request $request, Project $project, Task $task, TaskPlan $plan): RedirectResponse
    {
        $this->authorizePlan($project, $task, $plan);

        try {
            $this->plans->finishWithoutComment($plan, $request->user());
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('projects.tasks.show', [$project, $task])->with('status', 'Task finished without a comment.');
    }

    /** Asks one teammate to review the plan; it shows under their Needs you and they get an email. */
    public function reviewer(Request $request, Project $project, Task $task, TaskPlan $plan): RedirectResponse
    {
        $this->authorizePlan($project, $task, $plan);
        $data = $request->validate(['reviewer_id' => ['required', 'integer']]);
        $reviewer = User::find($data['reviewer_id']);

        try {
            if (! $reviewer) {
                throw new InvalidArgumentException('That person can\'t approve plans on this team.');
            }
            $this->reviewers->ask($plan, $request->user(), $reviewer);
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->to(route('projects.tasks.show', [$project, $task]).'#plan-v'.$plan->version)
            ->with('status', "{$reviewer->name} has been asked to review plan v{$plan->version}.".($reviewer->email_review_requests ? ' They\'ve been emailed.' : ' They\'ll see it under Needs you.'));
    }

    /** Builds the files an approved plan's build left out. */
    public function rest(Request $request, Project $project, Task $task, TaskPlan $plan): RedirectResponse
    {
        $this->authorizePlan($project, $task, $plan);

        try {
            $this->plans->buildRest($plan, $request->user());
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->to(route('projects.tasks.show', [$project, $task]).'#latest');
    }

    /** Goes on to review without the files the build left out. */
    public function asBuilt(Request $request, Project $project, Task $task, TaskPlan $plan): RedirectResponse
    {
        $this->authorizePlan($project, $task, $plan);

        try {
            $this->plans->acceptAsBuilt($plan, $request->user());
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->to(route('projects.tasks.show', [$project, $task]).'#latest')->with('status', 'The pull request is ready to review as it is.');
    }

    private function authorizePlan(Project $project, Task $task, TaskPlan $plan): void
    {
        $this->authorize('view', $project);
        abort_unless($plan->task_id === $task->id, 404);
        $this->authorize('approvePlan', $project);
    }
}
