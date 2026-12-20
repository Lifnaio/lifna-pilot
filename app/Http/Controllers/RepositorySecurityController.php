<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\RepositoryVulnerability;
use App\Services\Security\SecurityUpdates;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class RepositorySecurityController extends Controller
{
    public function __construct(private readonly SecurityUpdates $security) {}

    public function scan(Request $request, Project $project, ProjectRepository $repository): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('createTask', $project);

        try {
            $new = $this->security->scan($repository, $request->user());
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        $open = $repository->vulnerabilities()->open()->count();

        return back()->with('status', $open === 0
            ? "No open vulnerabilities in {$repository->full_name}."
            : "{$open} open ".($open === 1 ? 'vulnerability' : 'vulnerabilities')." in {$repository->full_name}".($new > 0 ? ", {$new} new." : '.'));
    }

    public function start(Request $request, Project $project, ProjectRepository $repository, RepositoryVulnerability $vulnerability): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('createTask', $project);

        try {
            $task = $this->security->start($vulnerability, $request->user());
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('projects.tasks.show', [$project, $task]);
    }

    public function ticket(Request $request, Project $project, ProjectRepository $repository, RepositoryVulnerability $vulnerability): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('createTask', $project);

        if ($request->input('decision') === 'decline') {
            $this->security->declineTicket($vulnerability, $request->user());

            return back()->with('status', 'No ticket will be made for this vulnerability.');
        }

        try {
            $key = $this->security->createTicket($vulnerability, $request->user());
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', "Ticket {$key} created.");
    }
}
