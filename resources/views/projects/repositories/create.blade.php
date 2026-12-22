<x-layouts.app title="Add repository">
    <x-lifna::page-header title="Add repository"
        :breadcrumbs="[['label' => 'Repositories', 'url' => route('repositories.index')], ['label' => 'Add repository']]" />

    @php($canConnectGitHub = $githubConfigured && auth()->user()->can('manageIntegrations', $project->organisation))
    @php($choices = collect($available)->filter(fn ($group) => count($group['repositories']) > 0)->isNotEmpty() || collect($gitlabSites)->contains(fn ($site) => count($site['projects']) > 0))

    <div class="max-w-2xl space-y-6">
        @if ($planLimit && ! session('plan_limit'))
            <x-plan-limit :message="$planLimit" :organisation="$project->organisation" />
        @endif
        @if ($loadError)
            <x-lifna::alert tone="danger">{{ $loadError }}</x-lifna::alert>
        @endif

        <x-lifna::card :level="2" title="Choose a repository" subtitle="Pilot only sees the repositories you add." data-repository-picker>
            @if ($choices)
                <form method="POST" action="{{ route('projects.repositories.store', $project) }}" class="flex items-end gap-2">
                    @csrf
                    <div class="min-w-0 flex-1">
                        <x-lifna::label for="source">Repository</x-lifna::label>
                        <x-lifna::select id="source" name="source" required>
                            @foreach ($available as $group)
                                @if (count($group['repositories']) > 0)
                                    <optgroup label="GitHub · {{ $group['installation']->account_login }}">
                                        @foreach ($group['repositories'] as $repo)
                                            <option value="github:{{ $group['installation']->id }}:{{ $repo['id'] }}" @selected(old('source') === 'github:'.$group['installation']->id.':'.$repo['id'])>{{ $repo['full_name'] }}{{ $repo['private'] ? '' : ' (public)' }}</option>
                                        @endforeach
                                    </optgroup>
                                @endif
                            @endforeach
                            @foreach ($gitlabSites as $site)
                                @if (count($site['projects']) > 0)
                                    <optgroup label="GitLab · {{ $site['host'] }}">
                                        @foreach ($site['projects'] as $repo)
                                            <option value="gitlab:{{ $site['host'] }}:{{ $repo['id'] }}" @selected(old('source') === 'gitlab:'.$site['host'].':'.$repo['id'])>{{ $repo['full_name'] }}{{ $repo['private'] ? '' : ' (public)' }}</option>
                                        @endforeach
                                    </optgroup>
                                @endif
                            @endforeach
                        </x-lifna::select>
                    </div>
                    <x-lifna::button icon="lucide:plus">Add</x-lifna::button>
                </form>
                <x-lifna::field-error :messages="[...$errors->get('source'), ...$errors->get('repository_id'), ...$errors->get('gitlab_project_id')]" />
            @else
                <p class="text-sm text-fg-muted">There's nothing to add yet. Connect a GitHub or GitLab account below, and its repositories appear here.</p>
            @endif
        </x-lifna::card>

        <x-lifna::card :level="2" title="Accounts" subtitle="Where Pilot finds repositories. GitLab tokens are yours: Pilot works in GitLab as you." padding="p-0" data-repository-accounts>
            <ul class="divide-y divide-line">
                @foreach ($available as $group)
                    <li class="flex items-center gap-3 px-6 py-3">
                        <x-lifna::brand-logo brand="github" />
                        <div class="min-w-0 flex-1 text-sm">
                            <p class="font-medium text-fg">{{ $group['installation']->account_login }}</p>
                            <p class="text-xs text-fg-muted">GitHub {{ $group['installation']->account_type === 'User' ? 'personal account' : 'organisation' }} · {{ count($group['repositories']) }} more {{ count($group['repositories']) === 1 ? 'repository' : 'repositories' }} to add</p>
                        </div>
                        <x-lifna::status-dot tone="success" />
                    </li>
                @endforeach

                <li id="github" class="flex scroll-mt-20 items-center gap-3 px-6 py-3">
                    <x-lifna::brand-logo brand="github" />
                    <div class="min-w-0 flex-1 text-sm">
                        @if (! $githubConfigured)
                            <p class="text-fg-muted">GitHub isn't set up on this Pilot. Whoever runs it can follow <code>docs/github-app.md</code>.</p>
                        @elseif (count($available) === 0)
                            <p class="font-medium text-fg">GitHub</p>
                            <p class="text-xs text-fg-muted">Install the Pilot GitHub App and choose which repositories it can see.</p>
                        @else
                            <p class="text-fg-muted">Another GitHub account, or different repositories</p>
                        @endif
                    </div>
                    @if ($canConnectGitHub)
                        <form method="POST" action="{{ route('github.connect', ['project' => $project->id]) }}">
                            @csrf
                            <x-lifna::button variant="secondary" size="sm" icon="lucide:plug">{{ count($available) === 0 ? 'Connect' : 'Manage' }}</x-lifna::button>
                        </form>
                    @endif
                </li>

                @foreach ($gitlabSites as $site)
                    @php($showForm = old('host') === $site['host'] && $errors->has('token'))
                    @php($readOnly = $site['connection'] && $site['connection']->scopes !== null && ! in_array('api', $site['connection']->scopes, true))
                    <li @if ($loop->first) id="gitlab" @endif class="scroll-mt-20 px-6 py-3" data-gitlab-site="{{ $site['host'] }}">
                        <div class="flex items-center gap-3">
                            <x-lifna::brand-logo brand="gitlab" />
                            <div class="min-w-0 flex-1 text-sm">
                                <p class="font-medium text-fg">{{ $site['host'] }}</p>
                                @if ($site['connection'])
                                    <p class="text-xs text-fg-muted">
                                        {{ $site['connection']->gitlab_username }} · token ending <span class="font-mono">{{ $site['connection']->token_hint }}</span>
                                        @if ($site['connection']->expires_at) · expires {{ $site['connection']->expires_at->format('j M Y') }} @endif
                                        @if ($readOnly) · read only, so no merge requests @endif
                                    </p>
                                @else
                                    <p class="text-xs text-fg-muted">{{ $site['host'] === 'git.drupalcode.org' ? 'Drupal.org projects you maintain' : 'GitLab projects you can push to' }}</p>
                                @endif
                            </div>
                            @if ($site['connection'])
                                <x-lifna::status-dot :tone="$site['error'] ? 'warning' : 'success'" />
                                <form method="POST" action="{{ route('projects.gitlab.disconnect', $project) }}">
                                    @csrf
                                    @method('DELETE')
                                    <input type="hidden" name="host" value="{{ $site['host'] }}">
                                    <x-lifna::button variant="ghost" size="sm" icon="lucide:trash-2" aria-label="Remove your {{ $site['host'] }} token">Remove</x-lifna::button>
                                </form>
                            @endif
                        </div>

                        @if ($site['error'])
                            <p class="mt-2 text-xs text-warning-fg">{{ $site['error'] }}</p>
                        @endif

                        @if (! $site['connection'] || $site['error'] || $readOnly)
                            <details class="group mt-2 ml-8" @if ($showForm) open @endif>
                                <summary class="inline-flex cursor-pointer list-none items-center gap-1.5 text-sm font-medium text-accent-fg hover:text-fg">
                                    <iconify-icon icon="lucide:key-round"></iconify-icon> {{ $site['connection'] ? 'Replace token' : 'Add your token' }}
                                    <iconify-icon icon="lucide:chevron-down" class="transition group-open:rotate-180"></iconify-icon>
                                </summary>
                                <form method="POST" action="{{ route('projects.gitlab.connect', $project) }}" class="mt-3 space-y-3">
                                    @csrf
                                    @method('PUT')
                                    <input type="hidden" name="host" value="{{ $site['host'] }}">
                                    <div>
                                        <x-lifna::label for="gitlab-token-{{ $loop->index }}">Personal access token</x-lifna::label>
                                        <x-lifna::input id="gitlab-token-{{ $loop->index }}" name="token" type="password" required autocomplete="off" spellcheck="false" :invalid="$showForm" />
                                        @if (old('host') === $site['host'])
                                            <x-lifna::field-error :messages="$errors->get('token')" />
                                        @endif
                                        @if (\App\Services\Demo\DemoMode::active())
                                            <p class="mt-1 text-xs text-warning-fg" data-demo-hint>Demo: GitLab is simulated, so enter <span class="font-mono">demo-token</span>. A token that looks real (<span class="font-mono">glpat-…</span>) is refused.</p>
                                        @endif
                                        <p class="mt-1 text-xs text-fg-muted">On {{ $site['host'] }}, go to Preferences, then Access tokens, and generate a legacy token with an expiry date. Tick the api scope so Pilot can open draft merge requests as you, or only read_api if Pilot should just read. Pilot stores the token encrypted and never shows it again.</p>
                                    </div>
                                    <x-lifna::button size="sm" icon="lucide:check">Save and verify</x-lifna::button>
                                </form>
                            </details>
                        @endif
                    </li>
                @endforeach
            </ul>
        </x-lifna::card>
    </div>
</x-layouts.app>
