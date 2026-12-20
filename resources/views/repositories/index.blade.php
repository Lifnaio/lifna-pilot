<x-layouts.app title="Repositories">
    <x-lifna::page-header title="Repositories" subtitle="The GitHub and GitLab repositories Pilot may work on. Pilot only sees the ones you add.">
        @if ($canManage)
            <x-slot:actions>
                @if ($projects->count() > 1)
                    <x-lifna::dropdown id="add-repository" label="Add repository" icon="lucide:plus" align="right" variant="secondary">
                        <x-slot:header><p class="px-2.5 py-1.5 text-xs font-medium text-fg-muted">Add to group</p></x-slot:header>
                        @foreach ($projects as $project)
                            <x-lifna::dropdown-item :href="route('projects.repositories.create', $project)">{{ $project->name }}</x-lifna::dropdown-item>
                        @endforeach
                    </x-lifna::dropdown>
                @else
                    <x-lifna::button icon="lucide:plus" :href="route('repositories.add')">Add repository</x-lifna::button>
                @endif
            </x-slot:actions>
        @endif
    </x-lifna::page-header>

    @if ($followsProvider && ! $gitHubLinked)
        <x-lifna::alert tone="warning" class="mb-4" title="Link your GitHub account to see GitHub repositories" data-link-github>
            This team follows GitHub's permissions, so Pilot shows you only the repositories your own GitHub account can read.
            <a href="{{ route('settings.account') }}#github" class="font-medium underline">Link your account</a> to see them and their tasks.
        </x-lifna::alert>
    @endif

    @if ($needsReview)
        <x-lifna::alert tone="info" class="mb-4" title="Review who can see this team's repositories" data-access-review>
            New teams now follow GitHub and GitLab, so each person sees only what their own account can read there. This team was set up earlier and still shares every repository with all its members.
            Nothing changes until you choose under <a href="#repository-access" class="font-medium underline">Who can see repositories and tasks</a>.
        </x-lifna::alert>
    @endif

    @if ($owners->count() > 1)
        <nav aria-label="Filter by organisation" class="mb-4 flex flex-wrap gap-1.5" data-owner-filter>
            <a href="{{ route('repositories.index') }}" @if (! $owner) aria-current="true" @endif
                @class(['inline-flex min-h-8 items-center rounded-control border px-2.5 text-sm transition-colors', 'border-line-strong bg-surface font-medium text-fg shadow-surface' => ! $owner, 'border-transparent text-fg-muted hover:bg-subtle hover:text-fg' => $owner])>All</a>
            @foreach ($owners as $name)
                <a href="{{ route('repositories.index', ['owner' => $name]) }}" @if ($owner === $name) aria-current="true" @endif
                    @class(['inline-flex min-h-8 items-center rounded-control border px-2.5 font-mono text-sm transition-colors', 'border-line-strong bg-surface font-medium text-fg shadow-surface' => $owner === $name, 'border-transparent text-fg-muted hover:bg-subtle hover:text-fg' => $owner !== $name])>{{ $name }}</a>
            @endforeach
        </nav>
    @endif

    @forelse ($groups as $name => $repositories)
        <x-lifna::card :level="2" padding="p-0" class="mb-6" data-repository-owner="{{ $name }}">
            <x-slot:title><span class="font-mono text-sm">{{ $name }}</span></x-slot:title>
            @foreach ($repositories as $repository)
                @php($open = (int) ($openTasks[$repository->id] ?? 0))
                <div class="flex flex-wrap items-center gap-x-3 gap-y-2 border-t border-line px-4 py-3 sm:px-5" data-repository="{{ $repository->id }}">
                    <iconify-icon icon="{{ $repository->isGitLab() ? 'lucide:gitlab' : 'lucide:github' }}" class="text-base text-fg-muted" aria-hidden="true"></iconify-icon>
                    <div class="min-w-0 flex-[1_1_14rem]">
                        <p class="break-all text-sm font-medium text-fg">{{ $repository->shortName() }} <span class="sr-only">on {{ $repository->providerName() }}</span></p>
                        <p class="mt-0.5 flex flex-wrap items-center gap-x-2 text-xs text-fg-muted">
                            <span class="font-mono">{{ $repository->pullRequestBase() }}</span>
                            <span>{{ $repository->private ? 'Private' : 'Public' }}</span>
                            <span>{{ $repository->workflow?->name ?? 'Team workflow' }}</span>
                            @if ($projects->count() > 1)
                                <span>{{ $repository->project->name }}</span>
                            @endif
                        </p>
                        @if ($repository->isGitLab() && ! $repository->gitlab_connection_id)
                            <p class="mt-1 text-xs text-warning-fg">Pilot can't read this repository: the GitLab token that linked it was removed.</p>
                        @endif
                    </div>
                    <div class="flex flex-wrap items-center gap-1.5">
                        @if ($repository->open_findings_count)
                            <x-lifna::badge tone="warning">{{ trans_choice('{1} :count site finding|[2,*] :count site findings', $repository->open_findings_count) }}</x-lifna::badge>
                        @endif
                        <x-lifna::button size="sm" variant="ghost" :href="route('tasks.index', ['scope' => 'all', 'repository' => $repository->id])">{{ trans_choice('{0} No open tasks|{1} :count open task|[2,*] :count open tasks', $open) }}</x-lifna::button>
                        <x-lifna::dropdown :id="'repository-'.$repository->id" icon="lucide:ellipsis" :ariaLabel="'Actions for '.$repository->full_name" align="right" variant="ghost" size="sm">
                            @if ($canCreateTask)
                                <x-lifna::dropdown-item :href="route('tasks.create', ['repository' => $repository->id])" icon="lucide:plus">New task here</x-lifna::dropdown-item>
                                <x-lifna::dropdown-item :href="route('projects.tickets', $repository->project_id)" icon="lucide:ticket">Pick up a ticket</x-lifna::dropdown-item>
                            @endif
                            <x-lifna::dropdown-item :href="route('projects.repositories.notes', [$repository->project_id, $repository])" icon="lucide:notebook-pen">Repository notes</x-lifna::dropdown-item>
                            <x-lifna::dropdown-item :href="route('projects.repositories.index', $repository->project_id)" icon="lucide:activity">Live site and health</x-lifna::dropdown-item>
                            @if ($canManage)
                                <x-lifna::dropdown-item :href="route('projects.repositories.settings', [$repository->project_id, $repository])" icon="lucide:settings-2">Repository settings</x-lifna::dropdown-item>
                                <x-lifna::dropdown-item :href="route('projects.settings', $repository->project_id)" icon="lucide:plug">Tickets, hosting and logs</x-lifna::dropdown-item>
                            @endif
                            <x-lifna::dropdown-separator />
                            <x-lifna::dropdown-item :href="$repository->webUrl()" icon="lucide:external-link" target="_blank" rel="noopener noreferrer">Open on {{ $repository->providerName() }}</x-lifna::dropdown-item>
                        </x-lifna::dropdown>
                    </div>
                </div>
            @endforeach
        </x-lifna::card>
    @empty
        <x-lifna::card padding="p-0">
            <x-lifna::empty-state icon="lucide:git-branch" title="No repositories yet"
                :description="$canManage ? 'Add a GitHub or GitLab repository so Pilot can work on it. Pilot only sees repositories you choose.' : 'An owner or admin can add repositories.'">
                @if ($canManage)
                    <x-slot:action>
                        <x-lifna::button icon="lucide:plus" :href="route('repositories.add')">Add repository</x-lifna::button>
                    </x-slot:action>
                @endif
            </x-lifna::empty-state>
        </x-lifna::card>
    @endforelse

    @if ($projects->count() > 1 || $emptyProjects->isNotEmpty())
        <x-lifna::card :level="2" title="Groups" subtitle="Repositories that share tickets, hosting and log settings sit in a group." padding="p-0" data-repository-groups>
            @if ($canManage)
                <x-slot:actions>
                    <x-lifna::button size="sm" variant="secondary" icon="lucide:plus" :href="route('projects.create')">New group</x-lifna::button>
                </x-slot:actions>
            @endif
            @foreach ($projects as $project)
                <a href="{{ route('projects.show', $project) }}" class="flex min-h-11 items-center gap-3 border-t border-line px-4 py-2 text-sm hover:bg-subtle sm:px-5">
                    <iconify-icon icon="lucide:folder" class="text-base text-fg-muted" aria-hidden="true"></iconify-icon>
                    <span class="min-w-0 flex-1 truncate font-medium text-fg">{{ $project->name }}</span>
                    @if ($emptyProjects->contains($project))
                        <span class="text-xs text-fg-muted">No repositories</span>
                    @endif
                    <iconify-icon icon="lucide:chevron-right" class="text-fg-muted" aria-hidden="true"></iconify-icon>
                </a>
            @endforeach
        </x-lifna::card>
    @endif

    <x-lifna::card :level="2" title="Who can see repositories and tasks" class="mt-6" id="repository-access" data-repository-access
        subtitle="A task is shown only to people who can see every repository it works on.">
        @if ($canManageAccess)
            <form method="POST" action="{{ route('repositories.access') }}" class="space-y-3">
                @csrf
                @method('PUT')
                <fieldset class="space-y-2">
                    <legend class="sr-only">Who can see repositories and tasks</legend>
                    <label class="flex cursor-pointer items-start gap-3 rounded-control border border-line p-3 has-[:checked]:border-line-strong has-[:checked]:bg-subtle">
                        <input type="radio" name="repository_access" value="team" @checked(! $followsProvider) class="mt-0.5 border-line-control text-accent focus:ring-accent">
                        <span class="min-w-0 text-sm">
                            <span class="block font-medium text-fg">Everyone in the team</span>
                            <span class="block text-fg-muted">Every member sees every repository added to Pilot and the tasks on them.</span>
                        </span>
                    </label>
                    <label class="flex cursor-pointer items-start gap-3 rounded-control border border-line p-3 has-[:checked]:border-line-strong has-[:checked]:bg-subtle">
                        <input type="radio" name="repository_access" value="provider" @checked($followsProvider) class="mt-0.5 border-line-control text-accent focus:ring-accent">
                        <span class="min-w-0 text-sm">
                            <span class="block font-medium text-fg">Follow GitHub and GitLab</span>
                            <span class="block text-fg-muted">Each person sees a repository only while their own account can read it there, and a task only when that is true of every repository it works on. GitHub is asked about the account a person linked, and GitLab with the token they connected, so someone who has done neither sees none. Nobody in Pilot can override this, owners and admins included.</span>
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
