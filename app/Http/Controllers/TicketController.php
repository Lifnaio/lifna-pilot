<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Services\Tasks\TicketBacklog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class TicketController extends Controller
{
    public function __construct(private readonly TicketBacklog $backlog) {}

    public function index(Request $request, Project $project): View
    {
        $this->authorize('view', $project);
        $this->authorize('createTask', $project);

        $canSeeAll = $request->user()->can('manageMembers', $project->organisation);
        $sources = $this->backlog->connectedSources($project);
        $source = (string) $request->query('source');
        $filters = [
            'source' => array_key_exists($source, $sources) ? $source : 'all',
            // Matches the Jira picker: only owners and admins can browse tickets assigned to other people.
            'scope' => $canSeeAll && $request->query('scope') === 'all' ? 'all' : 'mine',
            'status' => (string) $request->query('status'),
            'label' => Str::limit(trim((string) $request->query('label')), 100, ''),
            'text' => Str::limit(Str::squish((string) $request->query('text')), 100, ''),
            'hide_imported' => $request->boolean('hide_imported'),
            'use_saved' => ! $request->query->has('use_saved') || $request->boolean('use_saved'),
            'can_see_all' => $canSeeAll,
        ];
        $repositories = $project->repositories()->orderBy('full_name')->get();
        $jiraStatuses = $repositories->isEmpty() ? [] : $this->backlog->jiraStatuses($project, $request->user());
        $workflowIds = collect($jiraStatuses)->flatten(1)->pluck('id')->map(fn ($id) => "status:{$id}")->all();

        if (! array_key_exists($filters['status'], TicketBacklog::STATUSES) && ! in_array($filters['status'], $workflowIds, true)) {
            $filters['status'] = 'open';
        }

        return view('projects.tickets', [
            'project' => $project,
            'filters' => $filters,
            'sources' => $sources,
            // An old link or bookmark can name a source that was never connected, or has been removed since.
            'missingSource' => array_key_exists($source, $sources) ? null : (TicketBacklog::SOURCES[$source] ?? null),
            'canSeeAll' => $canSeeAll,
            'jiraStatuses' => $jiraStatuses,
            'repositories' => $repositories,
            'repository' => $repositories->firstWhere('id', (int) $request->query('repository')) ?? $repositories->firstWhere('jira_default', true) ?? $repositories->first(),
            'canCreateTask' => true,
            'savedLinks' => $project->jiraLinks()->get()->filter->hasSavedFilters()->values(),
            ...($repositories->isEmpty() ? ['tickets' => [], 'errors' => [], 'more' => [], 'jira' => null, 'github' => null, 'gitlab' => null] : $this->backlog->list($project, $request->user(), $filters)),
        ]);
    }

    public function updateGitHubUsername(Request $request, Project $project): RedirectResponse
    {
        $this->authorize('view', $project);

        // A linked account's username came from GitHub; typing a different one would undo that proof.
        if ($request->user()->hasLinkedGitHub()) {
            return redirect()->route('projects.tickets', $project)->with('error', 'Your GitHub account is linked. Change it from Your account.');
        }

        $data = $request->validate([
            'github_username' => ['nullable', 'string', 'max:39', Rule::regex(TicketBacklog::GITHUB_USERNAME_PATTERN)],
        ], ['github_username.regex' => 'A GitHub username is letters, numbers and single dashes.']);

        $request->user()->update(['github_username' => $data['github_username'] ?: null]);

        return redirect()->route('projects.tickets', $project)->with('status', 'Saved your GitHub username.');
    }
}
