<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\Task;
use App\Services\Jira\JiraClient;
use App\Services\Jira\JiraConnectionService;
use App\Services\Jira\JiraNeedsReconnect;
use App\Services\Tasks\AttachmentPreview;
use App\Services\Tasks\JiraIssueImporter;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\HeaderUtils;

class JiraIssueController extends Controller
{
    public function __construct(
        private readonly JiraClient $jira,
        private readonly JiraConnectionService $connections,
        private readonly JiraIssueImporter $importer,
        private readonly AttachmentPreview $attachments,
    ) {}

    public function index(Request $request, Project $project): View
    {
        $this->authorize('view', $project);
        $this->authorize('createTask', $project);

        $organisation = $project->organisation;
        $canSeeAll = $request->user()->can('manageMembers', $organisation);
        $filters = [
            'scope' => $canSeeAll && $request->query('scope') === 'all' ? 'all' : 'mine',
            'status' => $this->status($request->query('status')),
            // No jira_project in the query means "use this project's default"; an empty one means all projects.
            'jira_project' => Str::upper(Str::limit(trim((string) ($request->query->has('jira_project') ? $request->query('jira_project') : $project->jiraLinks()->value('jira_project_key'))), 50, '')),
            'label' => Str::limit(trim((string) $request->query('label')), 100, ''),
            'sprint' => $request->boolean('sprint'),
            'text' => Str::limit((string) $request->query('text'), 100, ''),
            // Saved filters apply unless someone turns them off for this search.
            'use_saved' => ! $request->query->has('use_saved') || $request->boolean('use_saved'),
        ];
        $savedLinks = $project->jiraLinks()->get()->filter->hasSavedFilters()->values();
        $repositories = $project->repositories()->orderBy('full_name')->get();
        $repository = $repositories->firstWhere('id', (int) $request->query('repository')) ?? $repositories->firstWhere('jira_default', true) ?? $repositories->first();
        $connection = $organisation->hasJiraSite() ? $this->connections->connectionFor($organisation, $request->user()) : null;
        $page = is_string($request->query('page')) && strlen($request->query('page')) <= 2000 ? $request->query('page') : null;
        $result = ['issues' => [], 'next' => null];
        $jiraProjects = [];
        $statuses = [];
        $error = null;

        if ($connection && $repository) {
            try {
                $jiraProjects = $this->importer->jiraProjects($organisation, $connection);
                $statuses = $filters['jira_project'] !== '' ? $this->importer->jiraStatuses($project, $connection, $filters['jira_project']) : [];

                // A status from another Jira project's workflow means nothing here, so fall back to "Not done".
                if (str_starts_with($filters['status'], 'status:') && ! in_array(substr($filters['status'], 7), array_column($statuses, 'id'), true)) {
                    $filters['status'] = 'open';
                }

                $result = $this->importer->list($project, $connection, [
                    ...$filters,
                    'saved' => $filters['use_saved'] ? $savedLinks->mapWithKeys(fn ($link) => [$link->jira_project_key => $link->savedFilters()])->all() : [],
                ], $page);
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
            'jiraProjects' => $jiraProjects,
            'statuses' => $statuses,
            'canSeeAll' => $canSeeAll,
            'linkedKeys' => $project->jiraLinks()->pluck('jira_project_key')->all(),
            'savedLinks' => $savedLinks,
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
            'repository_id' => ['sometimes', 'integer'],
            'key' => ['required', 'string', 'max:61', Rule::regex(JiraIssueImporter::KEY_PATTERN)],
            'overnight' => ['sometimes', 'boolean'],
        ]);

        $organisation = $project->organisation;
        $repository = isset($data['repository_id']) ? $project->repositories()->findOrFail($data['repository_id']) : null;
        $connection = $organisation->hasJiraSite() ? $this->connections->connectionFor($organisation, $request->user()) : null;

        if (! $connection) {
            return redirect()->route('settings.jira')->with('error', 'Link your Atlassian account first.');
        }

        $startedAt = now()->subSecond();

        try {
            $repository ??= $this->importer->repositoryFor($project, $connection, $data['key']);

            if (! $repository) {
                return redirect()->route('tasks.new', ['source' => 'jira', 'q' => strtoupper($data['key'])])->with('error', "Choose which repository {$data['key']} belongs to, then pick it up. An owner or admin can set a default in Jira settings.");
            }

            $task = $this->importer->import($project, $request->user(), $connection, $repository, $data['key'], $request->boolean('overnight'));
        } catch (JiraNeedsReconnect $e) {
            $this->connections->unlink($organisation, $request->user());

            return redirect()->route('settings.jira')->with('error', $e->getMessage());
        } catch (RequestException|ConnectionException) {
            return back()->with('error', 'Jira could not be reached. Please try again.');
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        if (! $task) {
            return back()->with('error', "{$data['key']} wasn't found, or your Jira account can't see it.");
        }

        // Picking up a ticket that is already a task opens that task rather than making a second one; say so.
        return redirect()->route('projects.tasks.show', [$project, $task])
            ->with('status', $task->wasRecentlyCreated || $task->picked_up_at?->gte($startedAt) ? null : 'This ticket is already a task in Pilot, so here it is.'.($task->archived_at ? ' It is archived; restore it to carry on.' : ''));
    }

    /** Checks the task's Jira ticket again for files added since it was picked up. */
    public function refreshFiles(Request $request, Project $project, Task $task): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('createTask', $project);
        abort_unless($task->source === Task::SOURCE_JIRA, 404);

        $organisation = $project->organisation;
        $connection = $organisation->hasJiraSite() ? $this->connections->connectionFor($organisation, $request->user()) : null;

        if (! $connection) {
            return back()->with('error', 'Link your Atlassian account under Jira settings to check the ticket for files.');
        }

        try {
            $found = $this->importer->refreshFiles($task, $connection);
        } catch (JiraNeedsReconnect $e) {
            $this->connections->unlink($organisation, $request->user());

            return back()->with('error', $e->getMessage());
        } catch (RequestException|ConnectionException) {
            return back()->with('error', 'Jira could not be reached. Please try again.');
        }

        return back()->with(...($found
            ? ['status', 'Checked Jira for files.']
            : ['error', "{$task->external_id} wasn't found, or your Jira account can't see it."]));
    }

    /** One of the task's ticket files, for the task page to show in a dialog. Failures come back as text to show there. */
    public function attachment(Request $request, Project $project, Task $task, string $attachment): Response
    {
        $this->authorize('view', $project);
        abort_unless($task->source === Task::SOURCE_JIRA, 404);
        $file = $task->attachment($attachment) ?? abort(404);

        try {
            $preview = $this->attachments->fetch($task, $file, $request->user());
        } catch (InvalidArgumentException $e) {
            return response($e->getMessage(), 422, ['Content-Type' => 'text/plain; charset=utf-8', 'X-Content-Type-Options' => 'nosniff']);
        }

        $name = str_replace(['/', '\\'], '-', $file['filename']);
        $headers = [
            'Content-Type' => $preview['type'],
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_INLINE, $name, Str::ascii(str_replace('%', '-', $name)) ?: 'file'),
            'X-Content-Type-Options' => 'nosniff',
            // Pilot never keeps a copy of ticket files, and neither should the browser.
            'Cache-Control' => 'private, no-store',
        ];

        // Browsers' PDF viewers need to run their own scripts; images and text never need any.
        if ($preview['type'] !== 'application/pdf') {
            $headers['Content-Security-Policy'] = "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'";
        }

        return response($preview['bytes'], 200, $headers);
    }

    /** The ticket preview the Tickets tab opens in a dialog: an HTML fragment, fetched as the person each time. */
    public function preview(Request $request, Project $project, string $key): View
    {
        $this->authorize('view', $project);
        $this->authorize('createTask', $project);

        $organisation = $project->organisation;
        $connection = $this->jira->isConfigured() && $organisation->hasJiraSite() ? $this->connections->connectionFor($organisation, $request->user()) : null;
        $repositories = $project->repositories()->orderBy('full_name')->get();
        $repository = $repositories->firstWhere('id', (int) $request->query('repository')) ?? $this->importer->defaultRepositoryFor($project, $key);
        $issue = null;
        $error = null;

        if (! $connection) {
            $error = 'Link your Atlassian account to preview Jira tickets.';
        } elseif ($repositories->isEmpty()) {
            $error = 'Add a GitHub repository to this project first.';
        } else {
            try {
                $issue = $this->importer->preview($project, $connection, $key);
                $error = $issue ? null : "{$key} wasn't found, or your Jira account can't see it.";
            } catch (JiraNeedsReconnect $e) {
                $this->connections->unlink($organisation, $request->user());
                $error = $e->getMessage();
            } catch (RequestException|ConnectionException) {
                $error = 'Jira could not be reached. Please try again.';
            }
        }

        return view('jira.preview', [
            'project' => $project,
            'key' => $key,
            'issue' => $issue,
            'repository' => $repository,
            'error' => $error,
        ]);
    }

    private function status(mixed $value): string
    {
        $value = (string) $value;

        return array_key_exists($value, JiraIssueImporter::STATUSES) || preg_match(JiraIssueImporter::STATUS_ID_PATTERN, $value) ? $value : 'open';
    }
}
