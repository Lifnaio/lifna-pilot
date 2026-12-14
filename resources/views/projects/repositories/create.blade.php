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

        @foreach ($gitlabSites as $site)
            <x-lifna::card :title="'GitLab · '.$site['host']" :subtitle="$site['host'] === 'git.drupalcode.org' ? 'Drupal.org projects you maintain' : 'Projects you can push to'" data-gitlab-site="{{ $site['host'] }}">
                @if ($site['error'])
                    <x-lifna::alert tone="danger" class="mb-4">{{ $site['error'] }}</x-lifna::alert>
                @endif

                @if ($site['connection'])
                    <div class="flex items-center gap-3 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3">
                        <x-lifna::status-dot tone="success" />
                        <div class="min-w-0 flex-1 text-sm">
                            <p class="font-medium text-emerald-900">Your token · {{ $site['connection']->gitlab_username }} · ending <span class="font-mono">{{ $site['connection']->token_hint }}</span></p>
                            <p class="text-emerald-800">{{ $site['connection']->expires_at ? 'Expires '.$site['connection']->expires_at->format('j F Y') : 'Verified '.$site['connection']->verified_at->diffForHumans() }}</p>
                        </div>
                        <form method="POST" action="{{ route('projects.gitlab.disconnect', $project) }}">
                            @csrf
                            @method('DELETE')
                            <input type="hidden" name="host" value="{{ $site['host'] }}">
                            <x-lifna::button variant="ghost" size="sm" icon="lucide:trash-2">Remove</x-lifna::button>
                        </form>
                    </div>

                    @if (! $site['error'])
                        @if (count($site['projects']) === 0)
                            <p class="mt-4 text-sm text-slate-500">There are no more projects on {{ $site['host'] }} that you can push to. Pilot lists projects where you have at least the Developer role.</p>
                        @else
                            <form method="POST" action="{{ route('projects.gitlab.repositories.store', $project) }}" class="mt-4 flex items-end gap-2">
                                @csrf
                                <input type="hidden" name="host" value="{{ $site['host'] }}">
                                <div class="min-w-0 flex-1">
                                    <x-lifna::label for="gitlab-project-{{ $loop->index }}">Repository</x-lifna::label>
                                    <select id="gitlab-project-{{ $loop->index }}" name="gitlab_project_id" required
                                        class="block w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-purple-700 focus:ring-purple-700">
                                        @foreach ($site['projects'] as $repo)
                                            <option value="{{ $repo['id'] }}">{{ $repo['full_name'] }}{{ $repo['private'] ? '' : ' (public)' }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <x-lifna::button icon="lucide:plus">Add</x-lifna::button>
                            </form>
                            <x-lifna::field-error :messages="$errors->get('gitlab_project_id')" />
                        @endif
                    @endif
                @endif

                @if (! $site['connection'] || $site['error'])
                    <form method="POST" action="{{ route('projects.gitlab.connect', $project) }}" class="{{ $site['connection'] ? 'mt-5' : '' }} space-y-4">
                        @csrf
                        @method('PUT')
                        <input type="hidden" name="host" value="{{ $site['host'] }}">
                        <div>
                            <x-lifna::label for="gitlab-token-{{ $loop->index }}">Your personal access token</x-lifna::label>
                            <x-lifna::input id="gitlab-token-{{ $loop->index }}" name="token" type="password" required autocomplete="off" spellcheck="false" :invalid="old('host') === $site['host'] && $errors->has('token')" />
                            @if (old('host') === $site['host'])
                                <x-lifna::field-error :messages="$errors->get('token')" />
                            @endif
                            <p class="mt-1 text-xs text-slate-500">
                                Create one on {{ $site['host'] }} under Preferences, then Access tokens, with the read_api scope and an expiry date.
                                Pilot reads GitLab as you, so it only sees what you can see. It stores the token encrypted, never shows it again, and stops using it if you leave this team.
                                For now Pilot only reads: it plans against the code but doesn't open merge requests yet.
                            </p>
                        </div>
                        <x-lifna::button icon="lucide:key-round">Save and verify</x-lifna::button>
                    </form>
                @endif
            </x-lifna::card>
        @endforeach
    </div>
</x-layouts.app>
