<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\ProjectRepository;
use App\Services\Logs\LogConnectionService;
use App\Services\Logs\LogProviders;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class RepositoryLogsController extends Controller
{
    public function update(Request $request, Project $project, ProjectRepository $repository, LogProviders $providers, LogConnectionService $connections): RedirectResponse
    {
        $this->authorize('view', $project);
        // These filters decide which log lines can reach the AI provider, so they are a team-level decision.
        $this->authorize('manageIntegrations', $project->organisation);

        $data = $request->validate([
            'provider' => ['required', 'string', Rule::in(array_keys($providers->all()))],
            'enabled' => ['required', 'boolean'],
            'log_scope' => ['nullable', 'required_if:enabled,1', 'string', 'max:500'],
            'log_errors' => ['nullable', 'string', 'max:500'],
        ]);

        $provider = $providers->find($data['provider']);
        $enabled = (bool) $data['enabled'];
        $warning = $connections->link($repository, $request->user(), $provider,
            $enabled ? trim($data['log_scope']) : null,
            $enabled ? (trim((string) ($data['log_errors'] ?? '')) ?: null) : null);

        return redirect()->to(route('projects.settings', $project).'#logs')
            ->with('status', $enabled
                ? trim('Filters saved. Turn on live server logs in a task when the agent should search them. '.$warning)
                : $provider->name().' filters removed.');
    }
}
