<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\Task;
use App\Models\TaskDesign;
use App\Models\TaskDesignSnapshot;
use App\Models\TaskPlan;
use App\Services\Figma\FigmaException;
use App\Services\Figma\FigmaNeedsReconnect;
use App\Services\Tasks\DesignChanges;
use App\Services\Tasks\TaskDesigns;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;

/** Figma designs on a task. */
class TaskDesignController extends Controller
{
    public function __construct(private readonly TaskDesigns $designs, private readonly DesignChanges $changes) {}

    /** A link pasted in the message box, opened so the person sees the design before they send it. */
    public function preview(Request $request, Project $project, Task $task): JsonResponse
    {
        $this->authorizeEdit($project, $task);
        $data = $request->validate(['url' => ['required', 'string', 'max:2000']]);

        try {
            $design = $this->designs->preview($task, $request->user(), $data['url']);
        } catch (InvalidArgumentException|FigmaException $e) {
            return response()->json(['message' => $e->getMessage(), 'connect' => $e instanceof FigmaNeedsReconnect ? route('settings.figma') : null], 422);
        } catch (RequestException|ConnectionException) {
            return response()->json(['message' => TaskDesigns::UNREACHABLE], 422);
        }

        return response()->json([
            'id' => $design->id,
            'name' => $design->label(),
            'file' => $design->file_name,
            'image' => route('projects.tasks.designs.image', [$project, $task, $design, $design->latestSnapshot]),
        ]);
    }

    public function store(Request $request, Project $project, Task $task): RedirectResponse
    {
        $this->authorizeEdit($project, $task);
        $data = $request->validate(['url' => ['required', 'string', 'max:2000']]);
        $page = redirect()->route('projects.tasks.show', [$project, $task]);

        try {
            $design = $this->designs->add($task, $request->user(), $data['url']);
        } catch (InvalidArgumentException|FigmaException $e) {
            return $page->withInput()->with('design_error', $e->getMessage());
        } catch (RequestException|ConnectionException) {
            return $page->withInput()->with('design_error', TaskDesigns::UNREACHABLE);
        }

        return $page->with('status', "{$design->label()} is on this task.");
    }

    /** Tries the designs nobody could open with this person's own account. */
    public function open(Request $request, Project $project, Task $task): RedirectResponse
    {
        $this->authorizeEdit($project, $task);
        $problem = $this->designs->openWith($task, $request->user());

        return redirect()->route('projects.tasks.show', [$project, $task])->with($problem ? 'error' : 'status', $problem ?? 'The design is open.');
    }

    public function destroy(Request $request, Project $project, Task $task, TaskDesign $design): RedirectResponse
    {
        $this->authorizeEdit($project, $task);
        abort_if($design->attached_at === null || $design->removed_at !== null, 404);
        $this->designs->remove($design, $request->user());

        return redirect()->route('projects.tasks.show', [$project, $task])->with('status', "{$design->label()} is off this task. It's still in Figma.");
    }

    /** Asked by the page once it has loaded, so nobody waits for Figma to see their task. Says nothing when all is as it was. */
    public function check(Request $request, Project $project, Task $task, TaskController $page): Response
    {
        $this->authorize('view', $project);

        if (! $this->changes->check($task)) {
            return response()->noContent();
        }

        return response()->view('tasks.partials.designs-refresh', $page->designData($request, $project, $task->fresh()));
    }

    public function updatePlan(Request $request, Project $project, Task $task, TaskPlan $plan): RedirectResponse
    {
        $this->authorizeEdit($project, $task);

        return $this->answer($project, $task, fn () => $this->changes->update($plan, $request->user()), 'Pilot is updating the plan to match the design.');
    }

    public function keepPlan(Request $request, Project $project, Task $task, TaskPlan $plan): RedirectResponse
    {
        $this->authorizeEdit($project, $task);
        // Saying the plan still stands is part of approving it.
        $this->authorize('approvePlan', $project);

        return $this->answer($project, $task, fn () => $this->changes->keep($plan, $request->user()), "Plan v{$plan->version} stays as it is. Pilot asks again only if the design changes again.");
    }

    /** Serves a saved copy to members of the task's team, never from a public URL. */
    public function image(Request $request, Project $project, Task $task, TaskDesign $design, TaskDesignSnapshot $snapshot): Response
    {
        $this->authorize('view', $project);
        // Until it is sent, only the person who pasted it has seen it.
        abort_if($design->attached_at === null && $design->task_message_id === null && $design->user_id !== $request->user()->id, 404);
        $bytes = $snapshot->contents();
        abort_if($bytes === null, 404);

        return response($bytes, 200, [
            'Content-Type' => $snapshot->mime_type,
            'Content-Disposition' => 'inline',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox",
            // A saved copy never changes; a new version of the design is a new address.
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }

    private function answer(Project $project, Task $task, callable $do, string $done): RedirectResponse
    {
        try {
            $do();
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->to(route('projects.tasks.show', [$project, $task]).'#latest')->with('status', $done);
    }

    private function authorizeEdit(Project $project, Task $task): void
    {
        $this->authorize('view', $project);
        $this->authorize('chat', $task);
        abort_if($task->isWaitingForPickup(), 403);
    }
}
