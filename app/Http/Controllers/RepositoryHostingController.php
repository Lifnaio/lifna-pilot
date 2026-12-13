<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\ProjectRepository;
use App\Services\Hosting\HostingConnectionService;
use App\Services\Hosting\HostingProviders;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class RepositoryHostingController extends Controller
{
    public function update(Request $request, Project $project, ProjectRepository $repository, HostingProviders $providers, HostingConnectionService $connections): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('update', $project);

        $data = $request->validate([
            'provider' => ['required', 'string', Rule::in(array_keys($providers->all()))],
            'site_id' => ['nullable', 'string', 'max:64'],
        ]);

        $siteId = trim((string) ($data['site_id'] ?? '')) ?: null;
        $provider = $providers->find($data['provider']);
        $connections->link($repository, $request->user(), $provider, $siteId === null ? null : strtolower($siteId));

        return redirect()->route('projects.repositories.settings', [$project, $repository])
            ->with('status', $siteId === null ? $provider->name().' project unlinked.' : 'Linked to '.$repository->hosting_site_name.' on '.$provider->name().'.');
    }
}
