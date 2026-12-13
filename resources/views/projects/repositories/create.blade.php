<x-layouts.app title="Add repository">
    <x-lifna::page-header title="Add repository" :subtitle="$project->name"
        :breadcrumbs="[['label' => 'Projects', 'url' => route('projects.index')], ['label' => $project->name, 'url' => route('projects.show', $project)], ['label' => 'Add repository']]" />

    <div class="max-w-2xl space-y-6">
        @if (! $githubConfigured)
            <x-lifna::card>
                <x-lifna::empty-state icon="lucide:github" title="GitHub isn't set up on this server"
                    description="An administrator of this Pilot installation needs to register a GitHub App first. See docs/github-app.md." />
            </x-lifna::card>
        @else
            @if ($loadError)
                <x-lifna::alert tone="danger">{{ $loadError }}</x-lifna::alert>
            @endif

            @if (count($available) === 0 && ! $loadError)
                <x-lifna::card>
                    <x-lifna::empty-state icon="lucide:github" title="Connect GitHub"
                        description="Install the Pilot GitHub App on your GitHub account or organisation and choose which repositories it can see. You'll be asked to sign in to GitHub to confirm you manage it.">
                        @can('manageIntegrations', $project->organisation)
                            <x-slot:action>
                                <form method="POST" action="{{ route('github.connect', ['project' => $project->id]) }}">
                                    @csrf
                                    <x-lifna::button icon="lucide:github">Connect GitHub</x-lifna::button>
                                </form>
                            </x-slot:action>
                        @endcan
                    </x-lifna::empty-state>
                </x-lifna::card>
            @endif

            @foreach ($available as $group)
                <x-lifna::card :title="$group['installation']->account_login" :subtitle="$group['installation']->account_type === 'User' ? 'Personal account' : 'Organisation'">
                    @if (count($group['repositories']) === 0)
                        <p class="text-sm text-slate-500">Every repository this installation can see is already in the project. Change which repositories Pilot can see in GitHub's settings for the app.</p>
                    @else
                        <form method="POST" action="{{ route('projects.repositories.store', $project) }}" class="flex items-end gap-2">
                            @csrf
                            <input type="hidden" name="installation_id" value="{{ $group['installation']->id }}">
                            <div class="min-w-0 flex-1">
                                <x-lifna::label for="repository-{{ $group['installation']->id }}">Repository</x-lifna::label>
                                <select id="repository-{{ $group['installation']->id }}" name="repository_id" required
                                    class="block w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-purple-700 focus:ring-purple-700">
                                    @foreach ($group['repositories'] as $repo)
                                        <option value="{{ $repo['id'] }}">{{ $repo['full_name'] }}{{ $repo['private'] ? '' : ' (public)' }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <x-lifna::button icon="lucide:plus">Add</x-lifna::button>
                        </form>
                    @endif
                </x-lifna::card>
            @endforeach

            <x-lifna::field-error :messages="$errors->get('repository_id')" />

            @if (count($available) > 0)
                @can('manageIntegrations', $project->organisation)
                    <form method="POST" action="{{ route('github.connect', ['project' => $project->id]) }}">
                        @csrf
                        <button type="submit" class="inline-flex items-center gap-1.5 text-sm font-medium text-purple-700 hover:text-purple-800">
                            <iconify-icon icon="lucide:plus"></iconify-icon> Connect another GitHub account or change repository access
                        </button>
                    </form>
                @endcan
            @endif
        @endif
    </div>
</x-layouts.app>
