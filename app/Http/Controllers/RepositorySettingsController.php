<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\ProjectRepository;
use App\Services\AuditLogger;
use App\Services\Repositories\BranchNamer;
use App\Services\Repositories\RepositorySetup;
use App\Services\Workflows\WorkflowService;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class RepositorySettingsController extends Controller
{
    public function edit(Project $project, ProjectRepository $repository, WorkflowService $workflows, RepositorySetup $setup): View
    {
        $this->authorize('view', $project);
        $this->authorize('update', $project);

        return view('projects.repositories.settings', [
            'project' => $project,
            'repository' => $repository,
            'own' => $setup->own($repository),
            'shared' => $setup->shared($repository),
            'defaultWorkflow' => $workflows->defaultFor($project->organisation),
            'workflows' => $project->organisation->workflows()->orderBy('name')->get(),
        ]);
    }

    public function update(Request $request, Project $project, ProjectRepository $repository, AuditLogger $audit): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('update', $project);

        $data = $request->validate([
            'branch_pattern' => ['nullable', 'string', 'max:120', $this->tokens(BranchNamer::BRANCH_TOKENS), function (string $attribute, string $value, Closure $fail) {
                $sample = preg_replace('/\{[a-z]+\}/', 'x', $value);
                if (! BranchNamer::isValidBranch($sample)) {
                    $fail('That pattern would not make a valid git branch name. Avoid spaces, "..", and the characters ~ ^ : ? * [ \\.');
                }
            }],
            'base_branch' => ['nullable', 'string', 'max:200', function (string $attribute, string $value, Closure $fail) {
                if (! BranchNamer::isValidBranch($value)) {
                    $fail('That is not a valid branch name.');
                }
            }],
            'open_as_draft' => ['required', 'boolean'],
            'close_issue_on_merge' => ['sometimes', 'boolean'],
            'workflow_id' => ['nullable', 'integer', Rule::exists('workflows', 'id')->where('organisation_id', $project->organisation_id)->where('is_default', false)],
            'pr_title_format' => ['nullable', 'string', 'max:120', $this->tokens(BranchNamer::TITLE_TOKENS), function (string $attribute, string $value, Closure $fail) {
                if (! str_contains($value, '{title}')) {
                    $fail('Include {title} so the pull request says what it does.');
                }
            }],
        ]);

        $data['close_issue_on_merge'] = $request->boolean('close_issue_on_merge');
        $data['workflow_id'] = $data['workflow_id'] ?? null;
        $before = $repository->only(array_keys($data));
        $repository->update($data);

        $audit->record($project->organisation, $request->user(), 'repository.settings_updated', $repository, [
            'changed' => array_keys(array_diff_assoc(array_map('strval', $repository->only(array_keys($data))), array_map('strval', $before))),
        ]);

        return redirect()->route('projects.repositories.settings', [$project, $repository])->with('status', 'Repository settings saved.');
    }

    /** Hands one setting back, so the repository follows the default again, now and when the default changes. */
    public function restore(Request $request, Project $project, ProjectRepository $repository, string $setting, AuditLogger $audit): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('update', $project);
        abort_unless(in_array($setting, RepositorySetup::RESTORABLE, true), 404);

        if ($repository->{$setting} !== null) {
            $repository->update([$setting => null]);
            $audit->record($project->organisation, $request->user(), 'repository.settings_updated', $repository, ['changed' => [$setting]]);
        }

        return redirect()->route('projects.repositories.settings', [$project, $repository])->with('status', 'This repository follows the default again.');
    }

    public function updateTickets(Request $request, Project $project, ProjectRepository $repository, AuditLogger $audit): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('update', $project);

        $data = $request->validate([
            'show_issues' => ['required', 'boolean'],
            'issue_labels' => ['nullable', 'string', 'max:1000'],
        ]);

        $labels = array_values(array_unique(array_filter(array_map('trim', explode(',', (string) ($data['issue_labels'] ?? ''))), 'strlen')));

        // GitHub and GitLab labels can hold spaces and scoped "::" names, but a comma would split one label into two.
        foreach ($labels as $label) {
            if (mb_strlen($label) > 100 || ! preg_match('/^[\p{L}\p{N} _.:\/&+()-]+$/u', $label)) {
                return back()->withInput()->withErrors(['issue_labels' => "\"{$label}\" isn't a label Pilot can search for. Use letters, numbers, spaces and . _ - : / & + ( )."]);
            }
        }

        if (count($labels) > 10) {
            return back()->withInput()->withErrors(['issue_labels' => 'Use at most 10 labels.']);
        }

        $repository->update(['show_issues' => (bool) $data['show_issues'], 'issue_labels' => $labels === [] ? null : $labels]);

        $audit->record($project->organisation, $request->user(), 'repository.ticket_settings_updated', $repository, [
            'show_issues' => $repository->show_issues,
            'issue_labels' => $labels,
        ]);

        return redirect()->to(route('projects.settings', $project).'#tickets')->with('status', 'Ticket settings saved.');
    }

    /** @param  list<string>  $allowed */
    private function tokens(array $allowed): Closure
    {
        return function (string $attribute, string $value, Closure $fail) use ($allowed) {
            if ($unknown = BranchNamer::unknownTokens($value, $allowed)) {
                $fail('Unknown placeholder {'.implode('}, {', $unknown).'}. You can use {'.implode('}, {', $allowed).'}.');
            }
        };
    }
}
