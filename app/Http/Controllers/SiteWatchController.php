<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\SiteFinding;
use App\Services\Hosting\SiteWatch\SiteWatcher;
use App\Services\Hosting\SiteWatch\SiteWatchRules;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

class SiteWatchController extends Controller
{
    public function update(Request $request, Project $project, ProjectRepository $repository, SiteWatcher $watcher): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('update', $project);

        $data = $request->validate([
            'watch_site' => ['required', 'boolean'],
            'watch_log_level' => ['required', Rule::in(SiteWatchRules::LEVELS)],
            'watch_sensitivity' => ['required', Rule::in(SiteWatchRules::SENSITIVITIES)],
        ]);

        try {
            $watcher->updateSettings($repository, $request->user(), [
                'watch_site' => (bool) $data['watch_site'],
                'watch_log_level' => $data['watch_log_level'],
                'watch_sensitivity' => $data['watch_sensitivity'],
            ]);
        } catch (InvalidArgumentException $e) {
            return back()->withInput()->withErrors(['watch_site' => $e->getMessage()]);
        }

        return redirect()->to(route('projects.settings', $project).'#site-watch')
            ->with('status', $repository->watch_site ? 'Site watching is on. Pilot checks the live site every 15 minutes.' : 'Site watching is off.');
    }

    public function check(Project $project, ProjectRepository $repository, SiteWatcher $watcher): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('createTask', $project);
        abort_unless($repository->watch_site, 404);

        $opened = $watcher->check($repository)->count();

        return back()->with($repository->watch_error ? 'error' : 'status', $repository->watch_error
            ?? ($opened > 0 ? "Checked the live site: {$opened} new ".($opened === 1 ? 'problem' : 'problems').'.' : 'Checked the live site: nothing new.'));
    }

    public function startTask(Request $request, Project $project, SiteFinding $finding, SiteWatcher $watcher): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('createTask', $project);
        $this->ensureBelongs($project, $finding);

        $task = $watcher->startTask($finding, $request->user());

        return redirect()->route('projects.tasks.show', [$project, $task]);
    }

    public function dismiss(Request $request, Project $project, SiteFinding $finding, SiteWatcher $watcher): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('createTask', $project);
        $this->ensureBelongs($project, $finding);
        abort_unless($finding->isOpen(), 404);

        $watcher->dismiss($finding, $request->user());

        return back()->with('status', 'Dismissed. Pilot raises it again only if it comes back after a quiet day.');
    }

    private function ensureBelongs(Project $project, SiteFinding $finding): void
    {
        abort_unless($finding->organisation_id === $project->organisation_id && $finding->repository?->project_id === $project->id, 404);
    }
}
