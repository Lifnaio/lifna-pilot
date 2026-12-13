<x-layouts.app title="Import a GitHub issue">
    <x-lifna::page-header title="Import a GitHub issue" :subtitle="$project->name"
        :breadcrumbs="[['label' => 'Projects', 'url' => route('projects.index')], ['label' => $project->name, 'url' => route('projects.show', $project)], ['label' => 'GitHub issues']]" />

    @if (! $repository)
        <x-lifna::card class="max-w-4xl">
            <x-lifna::empty-state icon="lucide:github" title="No repositories yet"
                description="Add a GitHub repository to this project first, then import its issues as tasks." />
        </x-lifna::card>
    @else
        <div class="max-w-4xl space-y-4">
            @if ($repositories->count() > 1)
                <form method="GET" action="{{ route('projects.issues.index', $project) }}" class="flex items-center gap-2">
                    <x-lifna::label for="repository" class="mb-0">Repository</x-lifna::label>
                    <select id="repository" name="repository" onchange="this.form.submit()" class="rounded-lg border-slate-300 text-sm shadow-sm focus:border-purple-700 focus:ring-purple-700">
                        @foreach ($repositories as $option)
                            <option value="{{ $option->id }}" @selected($option->id === $repository->id)>{{ $option->full_name }}</option>
                        @endforeach
                    </select>
                    <noscript><x-lifna::button size="sm" variant="secondary">Show</x-lifna::button></noscript>
                </form>
            @endif

            <x-lifna::card :title="'Open issues · '.$repository->full_name" subtitle="Importing an issue starts a task with the issue as its first message. The agent then asks questions and proposes a plan for approval." padding="p-0">
                @if ($error)
                    <div class="px-6 py-4"><x-lifna::alert tone="danger">{{ $error }}</x-lifna::alert></div>
                @endif

                @forelse ($issues as $issue)
                    <div class="flex items-center gap-3 border-t border-slate-100 px-6 py-3 first:border-t-0">
                        <iconify-icon icon="lucide:circle-dot" class="text-emerald-600"></iconify-icon>
                        <div class="min-w-0 flex-1">
                            <a href="{{ $issue['url'] }}" target="_blank" rel="noopener" class="block truncate text-sm font-medium text-slate-800 hover:text-purple-700">{{ $issue['title'] }}</a>
                            <p class="text-xs text-slate-500">
                                #{{ $issue['number'] }} by {{ $issue['author'] }}
                                @if ($issue['comments'] > 0) · {{ $issue['comments'] }} {{ \Illuminate\Support\Str::plural('comment', $issue['comments']) }} @endif
                                @foreach (array_slice($issue['labels'], 0, 3) as $label)
                                    · <span class="text-slate-600">{{ $label }}</span>
                                @endforeach
                            </p>
                        </div>
                        @if ($issue['task_id'])
                            <x-lifna::button size="sm" variant="secondary" icon="lucide:message-square-text" :href="route('projects.tasks.show', [$project, $issue['task_id']])">Open task</x-lifna::button>
                        @else
                            <form method="POST" action="{{ route('projects.issues.store', $project) }}" class="flex items-center gap-1">
                                @csrf
                                <input type="hidden" name="repository_id" value="{{ $repository->id }}">
                                <input type="hidden" name="number" value="{{ $issue['number'] }}">
                                <x-lifna::button size="sm" icon="lucide:download">Import</x-lifna::button>
                                <x-lifna::button size="sm" variant="ghost" icon="lucide:moon" name="overnight" value="1" title="Import and plan overnight at half price" aria-label="Import and plan overnight at half price"></x-lifna::button>
                            </form>
                        @endif
                    </div>
                @empty
                    @unless ($error)
                        <x-lifna::empty-state icon="lucide:circle-check" title="No open issues" description="This repository has no open issues on GitHub." />
                    @endunless
                @endforelse
            </x-lifna::card>

            @if ($page > 1 || $more)
                <div class="flex justify-between">
                    @if ($page > 1)
                        <x-lifna::button size="sm" variant="ghost" icon="lucide:chevron-left" :href="route('projects.issues.index', [$project, 'repository' => $repository->id, 'page' => $page - 1])">Newer</x-lifna::button>
                    @else
                        <span></span>
                    @endif
                    @if ($more)
                        <x-lifna::button size="sm" variant="ghost" :href="route('projects.issues.index', [$project, 'repository' => $repository->id, 'page' => $page + 1])">Older <iconify-icon icon="lucide:chevron-right"></iconify-icon></x-lifna::button>
                    @endif
                </div>
            @endif
        </div>
    @endif
</x-layouts.app>
