@php
    $verdict = match (true) {
        $repositoryRows->contains(fn ($row) => $row['checks'] === \App\Models\Task::CHECKS_FAILING) => ['danger', $repositoryRows->where('checks', \App\Models\Task::CHECKS_FAILING)->count().' needs attention'],
        $repositoryRows->contains(fn ($row) => $row['closed']) => ['neutral', 'Closed without merging'],
        $repositoryRows->contains(fn ($row) => $row['merged']) && $repositoryRows->every(fn ($row) => $row['merged'] || $row['unchanged']) => ['success', 'Merged'],
        $repositoryRows->contains(fn ($row) => $row['merged']) => ['neutral', $repositoryRows->where('merged', true)->count().' of '.$repositoryRows->where('number', '!==', null)->count().' merged'],
        $repositoryRows->isNotEmpty() && $repositoryRows->every(fn ($row) => $row['checks'] === \App\Models\Task::CHECKS_PASSING) => ['success', $repositoryRows->count() === 1 ? 'Ready' : ($repositoryRows->count() === 2 ? 'Both ready' : 'All ready')],
        $repositoryRows->contains(fn ($row) => $row['number'] !== null) => ['neutral', 'In review'],
        default => null,
    };
@endphp
{{-- Folded to its verdict unless a repository needs someone: then it opens, so Fix with Pilot is in view. --}}
<x-task.details-card title="Repositories" id="task-repositories" data-task-repositories collapsible
    :open="($verdict[0] ?? null) === 'danger' || $repositoryRows->isEmpty()"
    :summary="$repositoryRows->count() === 1 ? $repositoryRows->first()['repository']->full_name : $repositoryRows->count().' repositories'">
    <x-slot:verdict>
        @php
            [$verdictIcon, $verdictClass] = match ($verdict[0] ?? 'quiet') { 'danger' => ['lucide:circle-x', 'text-danger-fg'], 'success' => ['lucide:circle-check', 'text-success-fg'], default => ['lucide:circle-dashed', 'text-fg-muted'] };
        @endphp
        <span class="flex items-center gap-1.5 text-xs {{ $verdictClass }}"><iconify-icon icon="{{ $verdictIcon }}" aria-hidden="true"></iconify-icon>{{ $verdict[1] ?? 'Not started' }}</span>
    </x-slot:verdict>
    <div class="divide-y divide-line">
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
        @php
            $pr = $row['number'] === null ? 'No '.($gitlab ? 'merge' : 'pull').' request' : ($gitlab ? '!' : '#').$row['number'].' '.match (true) { $row['merged'] => 'merged', $row['closed'] => 'closed', default => 'open' };
            [$ciIcon, $ciText] = match ($row['checks']) {
                \App\Models\Task::CHECKS_FAILING => ['lucide:circle-x', 'Checks failed'],
                \App\Models\Task::CHECKS_PASSING => ['lucide:circle-check', 'Checks passed'],
                \App\Models\Task::CHECKS_PENDING => ['lucide:loader-circle', 'CI running'],
                \App\Models\Task::CHECKS_UNREADABLE => ['lucide:circle-help', 'CI can\'t be read'],
                default => ['lucide:circle-dashed', $row['merged'] ? 'CI done' : 'CI not run'],
            };
        @endphp
        <div data-task-repository="{{ $repository->id }}" data-checks="{{ $row['checks'] ?? 'none' }}">
            <details class="group/repo">
                <summary class="flex min-h-11 cursor-pointer list-none items-start gap-2 px-3.5 py-2.5 text-left [&::-webkit-details-marker]:hidden">
                    <iconify-icon icon="lucide:chevron-right" class="mt-0.5 text-sm text-fg-muted transition-transform group-open/repo:rotate-90" aria-hidden="true"></iconify-icon>
                    <span class="min-w-0 flex-1">
                        <span class="flex items-center gap-2">
                            <span class="min-w-0 flex-1 truncate font-mono text-xs font-medium text-fg">{{ $repository->full_name }}</span>
                            <span class="flex flex-shrink-0 items-center gap-1.5 text-xs text-fg-muted"><x-lifna::status-dot :tone="$dot" aria-hidden="true" /><span @class(['font-medium text-danger-fg' => $dot === 'danger'])>{{ $word }}</span></span>
                        </span>
                        <span class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-fg-muted">
                            <span class="flex items-center gap-1.5"><iconify-icon icon="lucide:git-pull-request" class="text-sm" aria-hidden="true"></iconify-icon>{{ $pr }}</span>
                            <span class="flex items-center gap-1.5"><iconify-icon icon="{{ $ciIcon }}" @class(['text-sm', 'text-danger' => $ciIcon === 'lucide:circle-x', 'text-success' => $ciIcon === 'lucide:circle-check', 'text-accent motion-safe:animate-spin' => $ciIcon === 'lucide:loader-circle']) aria-hidden="true"></iconify-icon><span @class(['font-medium text-danger-fg' => $ciIcon === 'lucide:circle-x'])>{{ $ciText }}</span></span>
                            @if ($row['order'])
                                <span data-merge-order>{{ $row['order'] }}</span>
                            @endif
                        </span>
                    </span>
                </summary>
                <ul class="space-y-1.5 px-3.5 pb-3 pl-10 text-xs text-fg-muted">
                    <li class="flex items-start gap-2"><x-lifna::brand-logo :brand="$gitlab ? 'gitlab' : 'github'" size="xs" class="mt-[0.1875rem]" /><a href="{{ $repository->webUrl() }}" target="_blank" rel="noopener noreferrer" class="min-w-0 break-all font-medium text-fg underline decoration-fg/30 underline-offset-[3px] hover:decoration-current">{{ $repository->full_name }}</a>
                        @if ($row['primary'] && $repositoryRows->count() > 1)
                            <span class="flex-shrink-0">· Main</span>
                        @endif
                    </li>
                    <li class="flex items-start gap-2"><iconify-icon icon="lucide:git-branch" class="mt-0.5 flex-shrink-0 text-sm" aria-hidden="true"></iconify-icon><span class="min-w-0 break-all font-mono">{{ $row['branch'] ?? 'No branch yet' }}</span></li>
                    @if ($row['url'])
                        <li class="flex items-start gap-2"><iconify-icon icon="lucide:git-pull-request" class="mt-0.5 flex-shrink-0 text-sm" aria-hidden="true"></iconify-icon><a href="{{ $row['url'] }}" target="_blank" rel="noopener noreferrer" class="font-medium text-fg underline decoration-fg/30 underline-offset-[3px] hover:decoration-current">{{ $gitlab ? 'Merge request !' : 'Pull request #' }}{{ $row['number'] }}</a></li>
                    @endif
                    @if (isset($removableRepositories[$repository->id]))
                        <li class="-ml-2">
                            <x-lifna::button type="button" size="sm" variant="ghost" icon="lucide:x" class="max-sm:h-10" data-lifna-open="remove-repository-{{ $repository->id }}" data-remove-repository>Remove from task</x-lifna::button>
                        </li>
                    @endif
                    @if ($row['order'] && ($canOrderRepositories ?? false))
                        <li>
                            <form method="POST" action="{{ route('projects.tasks.repositories.move', [$project, $task]) }}" class="flex items-center gap-1" data-move-repository>
                                @csrf
                                <input type="hidden" name="repository_id" value="{{ $repository->id }}">
                                <span class="mr-1">Merge order</span>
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
                        </li>
                    @endif
                </ul>
            </details>
            @if ($row['checks'] === \App\Models\Task::CHECKS_FAILING)
                {{-- The failure is shown once, here: which checks failed in this repository, and the two things a person can do about it. --}}
                <p class="px-3.5 pb-1.5 pl-10 text-xs text-fg-muted" data-failing-checks>
                    <span class="font-medium text-danger-fg">{{ $row['failing'] ? 'Failing:' : 'A check failed' }}</span>@if ($row['failing']) <span class="break-words font-mono text-fg">{{ $row['failing'] }}</span>@endif
                </p>
                <div class="flex flex-wrap items-center gap-2 px-3.5 pb-3 pl-10">
                    @if ($canFixAndPush)
                        <form method="POST" action="{{ route('projects.tasks.messages.store', [$project, $task]) }}" data-fix-with-pilot>
                            @csrf
                            <input type="hidden" name="fix_and_push" value="1">
                            <input type="hidden" name="repository_id" value="{{ $repository->id }}">
                            <x-lifna::button size="sm" variant="secondary" icon="lucide:wrench" class="max-sm:h-10">Fix with Pilot</x-lifna::button>
                        </form>
                    @elseif ($task->status === \App\Models\Task::STATUS_PLAN_READY && $latestPlan = $plans->firstWhere('id', $latestPlanId))
                        {{-- The next step is the plan, not another fix: Pilot changes nothing more until it is decided. --}}
                        <x-lifna::button size="sm" variant="secondary" icon="lucide:clipboard-check" class="max-sm:h-10" href="#plan-v{{ $latestPlan->version }}" data-lifna-drawer-close data-review-plan>{{ ($canApprove ?? false) ? 'Review' : 'See' }} plan v{{ $latestPlan->version }}</x-lifna::button>
                    @endif
                    @if (! $gitlab && $row['url'] && auth()->user()->can('createTask', $project))
                        <x-lifna::button size="sm" variant="ghost" icon="lucide:scroll-text" class="max-sm:h-10" :href="route('projects.tasks.check-logs', [$project, $task, $repository->id])" data-view-logs>View logs</x-lifna::button>
                    @elseif ($row['url'])
                        <x-lifna::button size="sm" variant="ghost" icon="lucide:scroll-text" class="max-sm:h-10" :href="$row['url'].($gitlab ? '/pipelines' : '/checks')" target="_blank" rel="noopener noreferrer">View logs</x-lifna::button>
                    @endif
                </div>
            @elseif ($row['checks'] === \App\Models\Task::CHECKS_UNREADABLE && $repository->installation)
                @php($access = app(\App\Services\GitHub\ChecksAccess::class)->explain($repository->installation))
                <p class="px-3.5 pb-1.5 pl-10 text-xs text-fg-muted" data-unreadable-checks>{{ $access['text'] }}</p>
                <div class="flex flex-wrap items-center gap-2 px-3.5 pb-3 pl-10">
                    @if ($access['url'])
                        <x-lifna::button size="sm" variant="secondary" icon="lucide:external-link" class="max-sm:h-10" :href="$access['url']" target="_blank" rel="noopener noreferrer">{{ $access['action'] }}</x-lifna::button>
                    @endif
                    <form method="POST" action="{{ route('projects.tasks.checks', [$project, $task]) }}" data-check-again>
                        @csrf
                        <x-lifna::button size="sm" variant="ghost" icon="lucide:refresh-cw" class="max-sm:h-10">Check again</x-lifna::button>
                    </form>
                    <x-lifna::button size="sm" variant="ghost" icon="lucide:list-checks" class="max-sm:h-10" :href="$row['url'].'/checks'" target="_blank" rel="noopener noreferrer">See checks</x-lifna::button>
                </div>
            @endif
        </div>
    @empty
        <p class="px-3.5 py-2.5 text-sm text-fg-muted">No repository is connected to this task.</p>
    @endforelse
    </div>
    @if (($canAddRepository ?? false) && ($repositoryCandidates ?? collect())->isNotEmpty())
        <details class="group border-t border-line px-3.5 py-2.5" data-add-repository>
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
</x-task.details-card>
