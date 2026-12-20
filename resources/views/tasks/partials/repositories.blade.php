@php
    $verdict = match (true) {
        $repositoryRows->contains(fn ($row) => $row['checks'] === \App\Models\Task::CHECKS_FAILING) => ['danger', 'A check is failing'],
        $repositoryRows->contains(fn ($row) => $row['closed']) => ['neutral', 'Closed without merging'],
        $repositoryRows->contains(fn ($row) => $row['merged']) && $repositoryRows->every(fn ($row) => $row['merged'] || $row['unchanged']) => ['success', 'Merged'],
        $repositoryRows->contains(fn ($row) => $row['merged']) => ['neutral', $repositoryRows->where('merged', true)->count().' of '.$repositoryRows->where('number', '!==', null)->count().' merged'],
        $repositoryRows->isNotEmpty() && $repositoryRows->every(fn ($row) => $row['checks'] === \App\Models\Task::CHECKS_PASSING) => ['success', 'Checks passing'],
        $repositoryRows->contains(fn ($row) => $row['number'] !== null) => ['neutral', 'In review'],
        default => null,
    };
@endphp
<x-lifna::card padding="p-0" id="task-repositories" data-task-repositories>
    <div class="flex items-center justify-between gap-2 px-4 pt-4">
        <h3 class="text-sm font-semibold text-fg">{{ $repositoryRows->count() === 1 ? 'Repository' : 'Repositories' }}</h3>
        @if ($verdict)
            <x-lifna::badge :tone="$verdict[0]">{{ $verdict[1] }}</x-lifna::badge>
        @endif
    </div>
    @forelse ($repositoryRows as $row)
        @php
            $repository = $row['repository'];
            $gitlab = $repository->isGitLab();
            [$dot, $word] = match (true) {
                $row['merged'] => ['success', 'Merged'],
                $row['closed'] => ['danger', 'Closed without merging'],
                $row['unchanged'] => ['neutral', 'No change needed'],
                $row['checks'] === \App\Models\Task::CHECKS_FAILING => ['danger', 'Checks failing'],
                $row['checks'] === \App\Models\Task::CHECKS_PASSING => ['success', 'Checks passing'],
                $row['checks'] === \App\Models\Task::CHECKS_PENDING => ['running', 'Checks running'],
                $row['checks'] === \App\Models\Task::CHECKS_UNREADABLE => ['neutral', 'Checks can\'t be read'],
                $row['number'] !== null => ['neutral', $gitlab ? 'Merge request open' : 'Pull request open'],
                $row['branch'] !== null => ['neutral', 'Branch created'],
                default => ['pending', 'Not started'],
            };
        @endphp
        <div class="border-t border-line px-4 py-3 first:border-t-0 [&:nth-child(2)]:mt-3" data-task-repository="{{ $repository->id }}" data-checks="{{ $row['checks'] ?? 'none' }}">
            <p class="flex items-start gap-2 text-sm">
                <iconify-icon icon="{{ $gitlab ? 'lucide:gitlab' : 'lucide:github' }}" class="mt-0.5 flex-shrink-0 text-base text-fg-muted" aria-hidden="true"></iconify-icon>
                <a href="{{ $repository->webUrl() }}" target="_blank" rel="noopener noreferrer" class="min-w-0 flex-1 break-all font-medium text-fg hover:underline">{{ $repository->full_name }}</a>
                @if ($row['primary'] && $repositoryRows->count() > 1)
                    <span class="flex-shrink-0 text-xs text-fg-muted">Main</span>
                @endif
            </p>
            <p class="mt-1 flex items-center gap-2 pl-6 text-xs text-fg-muted">
                <x-lifna::status-dot :tone="$dot" aria-hidden="true" />
                <span @class(['font-medium text-danger-fg' => $dot === 'danger'])>{{ $word }}</span>
                @if ($row['url'])
                    <a href="{{ $row['url'] }}" target="_blank" rel="noopener noreferrer" class="font-mono text-accent-fg hover:underline">{{ $gitlab ? '!' : '#' }}{{ $row['number'] }}</a>
                @endif
            </p>
            @if ($row['branch'])
                <p class="mt-0.5 truncate pl-6 font-mono text-xs text-fg-muted" title="{{ $row['branch'] }}">{{ $row['branch'] }}</p>
            @endif
            @if ($row['order'])
                <div class="mt-0.5 flex flex-wrap items-center gap-x-2 gap-y-1 pl-6">
                    <p class="min-w-0 flex-1 break-words text-xs text-fg-muted" data-merge-order>{{ $row['order'] }}</p>
                    @if ($canOrderRepositories ?? false)
                        <form method="POST" action="{{ route('projects.tasks.repositories.move', [$project, $task]) }}" class="flex flex-shrink-0 gap-1" data-move-repository>
                            @csrf
                            <input type="hidden" name="repository_id" value="{{ $repository->id }}">
                            @unless ($loop->first)
                                <button name="direction" value="earlier" class="flex h-8 w-8 items-center justify-center rounded-control text-fg-muted hover:bg-subtle hover:text-fg" aria-label="Merge {{ $repository->full_name }} earlier" title="Merge earlier">
                                    <iconify-icon icon="lucide:arrow-up" class="text-base" aria-hidden="true"></iconify-icon>
                                </button>
                            @endunless
                            @unless ($loop->last)
                                <button name="direction" value="later" class="flex h-8 w-8 items-center justify-center rounded-control text-fg-muted hover:bg-subtle hover:text-fg" aria-label="Merge {{ $repository->full_name }} later" title="Merge later">
                                    <iconify-icon icon="lucide:arrow-down" class="text-base" aria-hidden="true"></iconify-icon>
                                </button>
                            @endunless
                        </form>
                    @endif
                </div>
            @endif
            @if ($row['checks'] === \App\Models\Task::CHECKS_FAILING)
                {{-- The failure is shown once, here, with the two things a person can do about it. --}}
                @if ($row['failing'])
                    <p class="mt-1 break-words pl-6 text-xs text-fg-muted">Failing: {{ $row['failing'] }}</p>
                @endif
                <div class="mt-2 flex flex-wrap items-center gap-2 pl-6">
                    @if ($canFixAndPush)
                        <form method="POST" action="{{ route('projects.tasks.messages.store', [$project, $task]) }}" data-fix-with-pilot>
                            @csrf
                            <input type="hidden" name="fix_and_push" value="1">
                            <input type="hidden" name="repository_id" value="{{ $repository->id }}">
                            <x-lifna::button size="sm" icon="lucide:wrench">Fix with Pilot</x-lifna::button>
                        </form>
                    @endif
                    @if ($row['url'])
                        <x-lifna::button size="sm" variant="secondary" icon="lucide:scroll-text" :href="$row['url'].($gitlab ? '/pipelines' : '/checks')" target="_blank" rel="noopener noreferrer">View logs</x-lifna::button>
                    @endif
                </div>
            @endif
        </div>
    @empty
        <p class="px-4 pb-4 pt-2 text-sm text-fg-muted">No repository is connected to this task.</p>
    @endforelse
    @if (($canAddRepository ?? false) && ($repositoryCandidates ?? collect())->isNotEmpty())
        <details class="group border-t border-line px-4 py-3" data-add-repository>
            <summary class="flex min-h-8 cursor-pointer list-none items-center gap-2 text-sm font-medium text-fg-muted hover:text-fg [&::-webkit-details-marker]:hidden">
                <iconify-icon icon="lucide:plus" class="text-base" aria-hidden="true"></iconify-icon>
                Add a repository
            </summary>
            <form method="POST" action="{{ route('projects.tasks.repositories.store', [$project, $task]) }}" class="mt-2 space-y-2">
                @csrf
                <label for="add-repository-id" class="sr-only">Repository to add</label>
                <x-lifna::select id="add-repository-id" name="repository_id" required>
                    <option value="">Choose a repository…</option>
                    @foreach ($repositoryCandidates as $candidate)
                        <option value="{{ $candidate->id }}">{{ $candidate->full_name }}</option>
                    @endforeach
                </x-lifna::select>
                <x-lifna::button size="sm" variant="secondary" class="w-full">Add to task</x-lifna::button>
                <p class="text-xs text-fg-muted">Adding a repository changes the scope, so Pilot writes a new plan and it needs approving again. Everyone on the task must be able to see the repository.</p>
            </form>
        </details>
    @endif
</x-lifna::card>
