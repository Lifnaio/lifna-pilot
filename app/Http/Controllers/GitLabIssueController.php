<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\ProjectRepository;
use App\Services\Repositories\RepositoryUnavailable;
use App\Services\Tasks\GitLabIssueImporter;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class GitLabIssueController extends Controller
{
    public function __construct(private readonly GitLabIssueImporter $importer) {}

    public function store(Request $request, Project $project): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('createTask', $project);

        $data = $request->validate([
            'repository_id' => ['required', 'integer'],
            'number' => ['required', 'integer', 'min:1', 'max:100000000'],
            'overnight' => ['sometimes', 'boolean'],
        ]);

        $repository = $project->repositories()->where('provider', ProjectRepository::PROVIDER_GITLAB)->findOrFail($data['repository_id']);

        try {
            $task = $this->importer->import($project, $request->user(), $repository, (int) $data['number'], $request->boolean('overnight'));
        } catch (RepositoryUnavailable $e) {
            return back()->with('error', $e->getMessage());
        } catch (RequestException|ConnectionException) {
            return back()->with('error', "{$repository->gitlab_host} could not be reached. Please try again.");
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        if (! $task) {
            return back()->with('error', "Issue #{$data['number']} wasn't found in {$repository->full_name}.");
        }

        // Picking up a ticket that is already a task opens that task rather than making a second one; say so.
        return redirect()->route('projects.tasks.show', [$project, $task])
            ->with('status', $task->wasRecentlyCreated ? null : 'This ticket is already a task in Pilot, so here it is.'.($task->archived_at ? ' It is archived; restore it to carry on.' : ''));
    }
}
