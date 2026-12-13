<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Services\Jira\JiraClient;
use App\Services\Jira\JiraConnectionService;
use App\Services\Jira\JiraNeedsReconnect;
use App\Services\Tasks\JiraIssueImporter;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use InvalidArgumentException;

class JiraIssueController extends Controller
{
    public function __construct(
        private readonly JiraClient $jira,
        private readonly JiraConnectionService $connections,
        private readonly JiraIssueImporter $importer,
    ) {}

    public function index(Request $request, Project $project): View
    {
        $this->authorize('view', $project);
        $this->authorize('createTask', $project);

        $organisation = $project->organisation;
        $canSeeAll = $request->user()->can('manageMembers', $organisation);
        $filters = [
            'scope' => $canSeeAll && $request->query('scope') === 'all' ? 'all' : 'mine',
            'status' => array_key_exists((string) $request->query('status'), JiraIssueImporter::STATUSES) ? $request->query('status') : 'open',
            'jira_project' => Str::upper(Str::limit(trim((string) $request->query('jira_project')), 50, '')),
            'sprint' => $request->boolean('sprint'),
            'text' => Str::limit((string) $request->query('text'), 100, ''),
        ];
        $repositories = $project->repositories()->orderBy('full_name')->get();
        $repository = $repositories->firstWhere('id', (int) $request->query('repository')) ?? $repositories->first();
        $connection = $organisation->hasJiraSite() ? $this->connections->connectionFor($organisation, $request->user()) : null;
        $page = is_string($request->query('page')) && strlen($request->query('page')) <= 2000 ? $request->query('page') : null;
        $result = ['issues' => [], 'next' => null];
        $error = null;

        if ($connection && $repository) {
            try {
                $result = $this->importer->list($project, $connection, $filters, $page);
            } catch (InvalidArgumentException $e) {
                $error = $e->getMessage();
            } catch (JiraNeedsReconnect $e) {
                $this->connections->unlink($organisation, $request->user());
                $connection = null;
                $error = $e->getMessage();
            } catch (RequestException $e) {
                $error = $e->response->status() === 400
                    ? 'Jira could not run that search. Check the project key, and note that the sprint filter needs Jira Software.'
                    : 'Jira could not be reached. Please try again.';
            } catch (ConnectionException) {
                $error = 'Jira could not be reached. Please try again.';
            }
        }

        return view('jira.index', [
            'project' => $project,
            'organisation' => $organisation,
            'configured' => $this->jira->isConfigured(),
            'connection' => $connection,
            'repositories' => $repositories,
            'repository' => $repository,
            'filters' => $filters,
            'canSeeAll' => $canSeeAll,
            'issues' => $result['issues'],
            'next' => $result['next'],
            'error' => $error,
        ]);
    }

    public function store(Request $request, Project $project): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('createTask', $project);

        $data = $request->validate([
            'repository_id' => ['required', 'integer'],
            'key' => ['required', 'string', 'max:61', Rule::regex(JiraIssueImporter::KEY_PATTERN)],
            'overnight' => ['sometimes', 'boolean'],
        ]);

        $organisation = $project->organisation;
        $repository = $project->repositories()->findOrFail($data['repository_id']);
        $connection = $organisation->hasJiraSite() ? $this->connections->connectionFor($organisation, $request->user()) : null;

        if (! $connection) {
            return redirect()->route('settings.jira')->with('error', 'Link your Atlassian account first.');
        }

        try {
            $task = $this->importer->import($project, $request->user(), $connection, $repository, $data['key'], $request->boolean('overnight'));
        } catch (JiraNeedsReconnect $e) {
            $this->connections->unlink($organisation, $request->user());

            return redirect()->route('settings.jira')->with('error', $e->getMessage());
        } catch (RequestException|ConnectionException) {
            return back()->with('error', 'Jira could not be reached. Please try again.');
        }

        if (! $task) {
            return back()->with('error', "{$data['key']} wasn't found, or your Jira account can't see it.");
        }

        return redirect()->route('projects.tasks.show', [$project, $task]);
    }
}
