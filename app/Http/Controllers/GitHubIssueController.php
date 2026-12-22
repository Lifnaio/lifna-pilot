<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Services\Tasks\GitHubIssueImporter;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;

class GitHubIssueController extends Controller
{
    private const PERMISSION_ERROR = 'GitHub refused to list issues. The Pilot GitHub App needs read access to Issues on this repository; an owner of the GitHub account can accept the updated permissions.';

    public function __construct(private readonly GitHubIssueImporter $importer) {}

    public function index(Request $request, Project $project): View
    {
        $this->authorize('view', $project);
        $this->authorize('createTask', $project);

        $repositories = $project->repositories()->onGitHub()->with('installation', 'project')->orderBy('full_name')->get();
        $repository = $repositories->firstWhere('id', (int) $request->query('repository')) ?? $repositories->first();
        $page = max(1, min(20, (int) $request->query('page', 1)));
        $result = ['issues' => [], 'more' => false];
        $error = null;

        if ($repository) {
            try {
                $result = $this->importer->list($repository, $page);
            } catch (RequestException $e) {
                $error = in_array($e->response->status(), [403, 404], true) ? self::PERMISSION_ERROR : 'GitHub could not be reached. Please try again.';
            } catch (ConnectionException) {
                $error = 'GitHub could not be reached. Please try again.';
            }
        }

        return view('issues.index', [
            'project' => $project,
            'repositories' => $repositories,
            'repository' => $repository,
            'issues' => $result['issues'],
            'more' => $result['more'],
            'page' => $page,
            'error' => $error,
        ]);
    }

    public function store(Request $request, Project $project): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('createTask', $project);

        $data = $request->validate([
            'repository_id' => ['required', 'integer'],
            'number' => ['required', 'integer', 'min:1', 'max:100000000'],
            'overnight' => ['sometimes', 'boolean'],
        ]);

        $repository = $project->repositories()->onGitHub()->with('installation', 'project')->findOrFail($data['repository_id']);

        try {
            $task = $this->importer->import($project, $request->user(), $repository, (int) $data['number'], $request->boolean('overnight'));
        } catch (RequestException $e) {
            return back()->with('error', in_array($e->response->status(), [403, 404], true) ? self::PERMISSION_ERROR : 'GitHub could not be reached. Please try again.');
        } catch (ConnectionException) {
            return back()->with('error', 'GitHub could not be reached. Please try again.');
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        if (! $task) {
            return back()->with('error', "Issue #{$data['number']} wasn't found in {$repository->full_name}, or it's a pull request.");
        }

        // Picking up a ticket that is already a task opens that task rather than making a second one; say so.
        return redirect()->route('projects.tasks.show', [$project, $task])
            ->with('status', $task->wasRecentlyCreated ? null : 'This ticket is already a task in Pilot, so here it is.'.($task->archived_at ? ' It is archived; restore it to carry on.' : ''));
    }
}
