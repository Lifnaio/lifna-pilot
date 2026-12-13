<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\ProjectRepository;
use App\Services\AuditLogger;
use App\Services\Hosting\HostingProviders;
use App\Services\Repositories\BranchNamer;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class RepositorySettingsController extends Controller
{
    public function edit(Project $project, ProjectRepository $repository, HostingProviders $providers): View
    {
        $this->authorize('view', $project);
        $this->authorize('update', $project);

        return view('projects.repositories.settings', [
            'project' => $project,
            'repository' => $repository,
            'hostingProviders' => $providers->all(),
            'hostingConnections' => $project->organisation->hostingConnections()->get()->keyBy('provider'),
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
            'uat_before_merge' => ['sometimes', 'boolean'],
            'pr_title_format' => ['nullable', 'string', 'max:120', $this->tokens(BranchNamer::TITLE_TOKENS), function (string $attribute, string $value, Closure $fail) {
                if (! str_contains($value, '{title}')) {
                    $fail('Include {title} so the pull request says what it does.');
                }
            }],
        ]);

        $data['close_issue_on_merge'] = $request->boolean('close_issue_on_merge');
        $data['uat_before_merge'] = $request->boolean('uat_before_merge', $repository->uat_before_merge);
        $before = $repository->only(array_keys($data));
        $repository->update($data);

        $audit->record($project->organisation, $request->user(), 'repository.settings_updated', $repository, [
            'changed' => array_keys(array_diff_assoc(array_map('strval', $repository->only(array_keys($data))), array_map('strval', $before))),
        ]);

        return redirect()->route('projects.repositories.settings', [$project, $repository])->with('status', 'Repository settings saved.');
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
