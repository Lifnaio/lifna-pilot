<x-layouts.app :title="'Settings · '.$project->name">
    <x-lifna::page-header :title="$project->name" :subtitle="$project->description" icon="lucide:folder-git-2"
        :breadcrumbs="[['label' => 'Projects', 'url' => route('projects.index')], ['label' => $project->name, 'url' => route('projects.show', $project)], ['label' => 'Settings']]" />

    @include('projects.partials.tabs', ['current' => 'settings'])

    @php
        $sections = [
            ['id' => 'jira', 'label' => 'Jira', 'icon' => 'lucide:ticket'],
            ['id' => 'tickets', 'label' => 'Issues', 'icon' => 'lucide:circle-dot'],
            ['id' => 'hosting', 'label' => 'Hosting', 'icon' => 'lucide:server'],
            ['id' => 'logs', 'label' => 'Error logs', 'icon' => 'lucide:scroll-text'],
            ['id' => 'repositories', 'label' => 'Branches', 'icon' => 'lucide:git-pull-request'],
            ['id' => 'delete', 'label' => 'Delete project', 'icon' => 'lucide:trash-2'],
        ];
    @endphp

    <div class="grid gap-8 lg:grid-cols-[12rem_minmax(0,1fr)]">
        <nav class="hidden lg:block" aria-label="Settings sections">
            <ul class="sticky top-6 space-y-0.5 text-sm" data-settings-sections>
                @foreach ($sections as $section)
                    <li>
                        <a href="#{{ $section['id'] }}" @class([
                            'flex items-center gap-2 rounded-lg px-3 py-2 font-medium',
                            'text-slate-600 hover:bg-slate-100 hover:text-slate-900' => $section['id'] !== 'delete',
                            'text-red-700 hover:bg-red-50' => $section['id'] === 'delete',
                        ])>
                            <iconify-icon icon="{{ $section['icon'] }}" class="shrink-0"></iconify-icon>{{ $section['label'] }}
                        </a>
                    </li>
                @endforeach
            </ul>
        </nav>

        <div class="max-w-3xl min-w-0 space-y-10">
            @include('projects.partials.settings.jira')

            @if ($repositories->isEmpty())
                <x-lifna::card title="No repositories yet" id="tickets">
                    <p class="text-sm text-slate-600">Add a repository to choose which issues to pick up, link preview sites and let the agent search error logs.</p>
                    <x-lifna::button icon="lucide:plus" class="mt-4" :href="route('projects.repositories.create', $project)">Add repository</x-lifna::button>
                </x-lifna::card>
            @else
                @include('projects.partials.settings.tickets')
                @include('projects.partials.settings.hosting')
                @include('projects.partials.settings.logs')
                @include('projects.partials.settings.repositories')
            @endif

            <section id="delete" class="scroll-mt-6">
                <x-lifna::card tone="danger" title="Delete project" subtitle="Removes this project for everyone in the team.">
                    <div class="space-y-3 text-sm text-slate-600">
                        <p>
                            Its {{ trans_choice('{0} tasks|{1} :count task|[2,*] :count tasks', $taskCount, ['count' => $taskCount]) }}
                            and {{ trans_choice('{0} repositories|{1} :count repository|[2,*] :count repositories', $repositories->count(), ['count' => $repositories->count()]) }}
                            go with it, and Pilot stops picking up Jira tickets, planning ahead and following up on pull requests here.
                        </p>
                        <p>
                            Nothing changes on GitHub, GitLab, Jira or your hosting: open pull requests, branches, tickets and previews stay where they are.
                            Pilot keeps a copy for the site operator, so ask them if you delete a project by mistake.
                        </p>
                    </div>

                    <form method="POST" action="{{ route('projects.destroy', $project) }}" class="mt-5 space-y-3">
                        @csrf
                        @method('DELETE')
                        <div>
                            <x-lifna::label for="confirm_name">Type <span class="font-semibold text-slate-900">{{ $project->name }}</span> to confirm</x-lifna::label>
                            <x-lifna::input id="confirm_name" name="confirm_name" required autocomplete="off" maxlength="100" :invalid="$errors->has('confirm_name')" />
                            <x-lifna::field-error :messages="$errors->get('confirm_name')" />
                        </div>
                        <x-lifna::button variant="danger" icon="lucide:trash-2">Delete project</x-lifna::button>
                    </form>
                </x-lifna::card>
            </section>
        </div>
    </div>
</x-layouts.app>
