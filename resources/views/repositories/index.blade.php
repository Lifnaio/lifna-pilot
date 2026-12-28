<x-layouts.app title="Repositories">
    <x-lifna::page-header title="Repositories" :subtitle="$organisation->name.' · '.trans_choice('{0} no active repositories|{1} :count active repository|[2,*] :count active repositories', $active, ['count' => $active]).($onTeamPlan ? ' on the Team plan' : '')">
        @if ($canManage)
            <x-slot:actions>
                <x-lifna::button icon="lucide:plus" size="sm" :href="route('repositories.add')">Add repository</x-lifna::button>
            </x-slot:actions>
        @endif
    </x-lifna::page-header>

    @if ($followsProvider && ! $gitHubLinked)
        <x-lifna::alert tone="warning" class="mb-4" title="Link your GitHub account to see GitHub repositories" data-link-github>
            This team follows GitHub's permissions, so Pilot shows you only the repositories your own GitHub account can read.
            <a href="{{ route('settings.account') }}#github" class="font-medium underline">Link your account</a> to see them and their tasks.
        </x-lifna::alert>
    @endif

    {{-- Who sees what is decided at the foot of this page, so its answer sits up here with a way to it. --}}
    @unless ($needsReview)
        <p class="mb-4 text-sm text-fg-muted" data-access-summary>
            <iconify-icon icon="lucide:{{ $followsProvider ? 'shield-check' : 'users' }}" class="mr-1 align-[-0.125em]" aria-hidden="true"></iconify-icon>
            {{ $followsProvider ? 'Access follows GitHub and GitLab: people see only what their own account can read.' : 'Everyone in the team sees every repository and its tasks.' }}
            <a href="#repository-access" class="font-medium text-fg underline underline-offset-2">{{ $canManageAccess ? 'Change who can see them' : 'How access works' }}</a>
        </p>
    @endunless

    @if ($needsReview)
        <x-lifna::alert tone="info" class="mb-4" title="Review who can see this team's repositories" data-access-review>
            New teams now follow GitHub and GitLab, so each person sees only what their own account can read there. This team was set up earlier and still shares every repository with all its members.
            Nothing changes until you choose under <a href="#repository-access" class="font-medium underline">Who can see repositories and tasks</a>.
        </x-lifna::alert>
    @endif

    @if ($owners->isNotEmpty())
        <form method="GET" action="{{ route('repositories.index') }}" role="search" aria-label="Filter repositories" class="flex flex-wrap items-center gap-2" data-owner-filter>
            <div class="min-w-0 flex-[1_1_14rem]"><x-lifna::search-input name="q" label="Search repositories" :value="$search" /></div>
            @if ($owners->count() > 1)
                <div class="flex-[1_1_10rem] sm:w-52 sm:flex-none">
                    <label for="repository-owner" class="sr-only">Organisation</label>
                    <x-lifna::select id="repository-owner" name="owner" data-submit-on-change>
                        <option value="">Every organisation</option>
                        @foreach ($owners as $name)
                            <option value="{{ $name }}" @selected($owner === $name)>{{ $name }}</option>
                        @endforeach
                    </x-lifna::select>
                </div>
            @endif
        </form>
    @endif

    @forelse ($groups as $name => $repositories)
        <section class="mt-6" aria-labelledby="owner-{{ $loop->index }}" data-repository-owner="{{ $name }}">
            <div class="mb-2 flex items-baseline gap-2">
                <h2 id="owner-{{ $loop->index }}" class="text-sm font-semibold text-fg">{{ $name }}</h2>
                <span class="font-mono text-xs text-fg-muted">{{ $repositories->count() }}</span>
            </div>
            <ul class="divide-y divide-line rounded-card border border-line bg-surface shadow-surface">
                @foreach ($repositories as $repository)
                    @php
                        $open = (int) ($openTasks[$repository->id] ?? 0);
                        $ownSettings = $own[$repository->id] ?? [];
                    @endphp
                    <li class="flex flex-wrap items-center gap-x-4 gap-y-1.5 px-4 py-3" data-repository="{{ $repository->id }}">
                        <x-lifna::brand-logo :brand="$repository->isGitLab() ? 'gitlab' : 'github'" size="sm" />
                        <div class="min-w-0 flex-[1_1_14rem]">
                            <p class="break-all text-sm font-medium text-fg">{{ $repository->shortName() }} <span class="sr-only">on {{ $repository->providerName() }}</span></p>
                            <p class="mt-0.5 text-xs text-fg-muted">
                                <span class="font-mono">{{ $repository->pullRequestBase() }}</span>
                                · {{ $repository->workflow?->name ?? $defaults['Workflow'] }}
                                · <span data-repository-settings>{{ $ownSettings === [] ? 'Team defaults' : 'Own settings: '.implode(', ', $ownSettings) }}</span>
                                @unless ($repository->private) · Public @endunless
                            </p>
                        </div>
                        @if ($repository->isGitLab() && ! $repository->gitlab_connection_id)
                            <span class="inline-flex items-center gap-1.5 text-xs text-warning-fg"><span aria-hidden="true" class="inline-flex"><x-lifna::status-dot tone="warning" size="sm" /></span>Pilot can't read this repository: the GitLab token that linked it was removed</span>
                        @elseif ($repository->open_findings_count || $repository->open_vulnerabilities_count)
                            @php($serious = $repository->serious_vulnerabilities_count > 0)
                            <a href="{{ route('projects.repositories.index', ['project' => $repository->project_id, 'repository' => $repository->id]) }}#repository-{{ $repository->id }}" @class(['inline-flex items-center gap-1.5 text-xs hover:underline', $serious ? 'text-danger-fg' : 'text-warning-fg']) data-repository-problems><span aria-hidden="true" class="inline-flex"><x-lifna::status-dot :tone="$serious ? 'danger' : 'warning'" size="sm" /></span>{{ collect([
                                $repository->open_vulnerabilities_count ? trans_choice('{1} :count open vulnerability|[2,*] :count open vulnerabilities', $repository->open_vulnerabilities_count).($serious ? ', '.$repository->serious_vulnerabilities_count.' serious' : '') : null,
                                $repository->open_findings_count ? trans_choice('{1} :count site finding|[2,*] :count site findings', $repository->open_findings_count) : null,
                            ])->filter()->join(' · ') }}</a>
                        @else
                            <span class="inline-flex items-center gap-1.5 text-xs text-fg-muted"><span aria-hidden="true" class="inline-flex"><x-lifna::status-dot tone="success" size="sm" /></span>Ready</span>
                        @endif
                        <a href="{{ route('tasks.index', ['scope' => 'all', 'repository' => $repository->id]) }}" class="w-28 text-right text-xs text-fg-muted hover:text-fg max-sm:mr-auto max-sm:pl-[1.75rem] max-sm:text-left">{{ trans_choice('{0} No open tasks|{1} :count open task|[2,*] :count open tasks', $open) }}</a>
                        <x-lifna::dropdown :id="'repository-'.$repository->id" icon="lucide:ellipsis" :ariaLabel="'Actions for '.$repository->full_name" align="right" variant="ghost" size="sm">
                            @if ($canCreateTask)
                                <x-lifna::dropdown-item :href="route('tasks.create', ['repository' => $repository->id])" icon="lucide:plus">New task here</x-lifna::dropdown-item>
                                <x-lifna::dropdown-item :href="route('tasks.new', ['repository' => $repository->id, 'connect' => 1])" icon="lucide:ticket">Pick up a ticket</x-lifna::dropdown-item>
                            @endif
                            <x-lifna::dropdown-item :href="route('projects.repositories.notes', [$repository->project_id, $repository])" icon="lucide:notebook-pen">Repository notes</x-lifna::dropdown-item>
                            <x-lifna::dropdown-item :href="route('projects.repositories.index', ['project' => $repository->project_id, 'repository' => $repository->id]).'#repository-'.$repository->id" icon="lucide:activity">Site and health</x-lifna::dropdown-item>
                            @if ($canManage)
                                <x-lifna::dropdown-item :href="route('projects.repositories.settings', [$repository->project_id, $repository])" icon="lucide:settings-2">Repository settings</x-lifna::dropdown-item>
                            @endif
                            <x-lifna::dropdown-separator />
                            <x-lifna::dropdown-item :href="$repository->webUrl()" icon="lucide:external-link" target="_blank" rel="noopener noreferrer">Open on {{ $repository->providerName() }}</x-lifna::dropdown-item>
                        </x-lifna::dropdown>
                    </li>
                @endforeach
            </ul>
        </section>
    @empty
        <x-lifna::card padding="p-0" class="mt-6">
            @if ($search !== '' || $owner)
                <x-lifna::empty-state icon="lucide:search" title="No repositories match" description="Try another name or organisation." />
            @else
                <x-lifna::empty-state icon="lucide:git-branch" title="No repositories yet"
                    :description="$canManage ? 'Add a GitHub or GitLab repository so Pilot can work on it. Pilot only sees repositories you choose.' : 'An owner or admin can add repositories.'">
                    @if ($canManage)
                        <x-slot:action>
                            <x-lifna::button icon="lucide:plus" :href="route('repositories.add')">Add repository</x-lifna::button>
                        </x-slot:action>
                    @endif
                </x-lifna::empty-state>
            @endif
        </x-lifna::card>
    @endforelse

    @if ($projects->isNotEmpty())
        <section class="mt-8" aria-labelledby="team-defaults" data-team-defaults>
            <div class="mb-2 flex items-baseline justify-between gap-3">
                <h2 id="team-defaults" class="text-sm font-semibold text-fg">Team defaults</h2>
                @if ($canManage)
                    <a href="{{ route('settings.defaults') }}" class="text-sm font-medium text-accent-fg hover:text-fg">Edit team defaults</a>
                @endif
            </div>
            <p class="mb-2 max-w-2xl text-sm text-fg-muted">Every repository follows these unless its own settings say otherwise. Changing a default changes every repository that follows it.</p>
            <dl class="grid overflow-hidden rounded-card border border-line bg-surface shadow-surface sm:grid-cols-2">
                @foreach ($defaults as $label => $value)
                    <div class="border-line px-4 py-3 max-sm:border-t max-sm:first:border-t-0 sm:odd:border-r sm:[&:nth-child(n+3)]:border-t">
                        <dt class="text-xs text-fg-muted">{{ $label }}</dt>
                        <dd class="mt-0.5 text-sm text-fg">{{ $value }}</dd>
                    </div>
                @endforeach
            </dl>
        </section>
    @endif

    <x-lifna::card :level="2" title="Who can see repositories and tasks" class="mt-8 scroll-mt-20" id="repository-access" data-repository-access
        subtitle="A task is shown only to people who can see every repository it works on.">
        @if ($canManageAccess)
            <form method="POST" action="{{ route('repositories.access') }}" class="space-y-3">
                @csrf
                @method('PUT')
                <fieldset class="space-y-2">
                    <legend class="sr-only">Who can see repositories and tasks</legend>
                    <label class="flex cursor-pointer items-start gap-3 rounded-control border border-line p-3 has-[:checked]:border-fg">
                        <input type="radio" name="repository_access" value="team" @checked(! $followsProvider) class="mt-0.5 border-line-control text-accent focus:ring-accent">
                        <span class="min-w-0 text-sm">
                            <span class="block font-medium text-fg">Everyone in the team</span>
                            <span class="block text-fg-muted">Every member sees every repository added to Pilot and the tasks on them.</span>
                        </span>
                    </label>
                    <label class="flex cursor-pointer items-start gap-3 rounded-control border border-line p-3 has-[:checked]:border-fg">
                        <input type="radio" name="repository_access" value="provider" @checked($followsProvider) class="mt-0.5 border-line-control text-accent focus:ring-accent">
                        <span class="min-w-0 text-sm">
                            <span class="block font-medium text-fg">Follow GitHub and GitLab</span>
                            <span class="block text-fg-muted">Each person sees a repository only while their own GitHub or GitLab account can read it. Someone who hasn't linked an account sees none. Nobody can override this in Pilot, owners and admins included.</span>
                        </span>
                    </label>
                </fieldset>
                <x-lifna::button size="sm" variant="secondary">{{ $needsReview ? 'Confirm' : 'Save' }}</x-lifna::button>
            </form>
        @else
            <p class="text-sm text-fg-muted">
                {{ $followsProvider
                    ? 'This team follows GitHub and GitLab: you see a repository only while your own account can read it there. Pilot can\'t grant access; ask an administrator of the repository.'
                    : 'Everyone in the team sees every repository added to Pilot. An owner or admin can change this to follow GitHub and GitLab.' }}
            </p>
        @endif
    </x-lifna::card>
</x-layouts.app>
