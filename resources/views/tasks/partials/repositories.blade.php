@php
    $several = $repositoryRows->count() > 1;
    // One status per repository, said once: how its pull request stands, in the order it matters to a person.
    $statuses = $repositoryRows->map(function ($row) {
        // A matrix check such as "tests (8.3, mysql)" is one check. The saved list is cut when it is very long, so then nothing is counted.
        $failed = array_values(array_filter(preg_split('/, (?![^(]*\))/', (string) $row['failing'])));
        $cut = str_ends_with((string) $row['failing'], '...');

        return ['failed' => $failed, 'cut' => $cut] + array_combine(['tone', 'icon', 'text'], match (true) {
            $row['merged'] => ['success', 'lucide:git-merge', 'Merged'],
            $row['closed'] => ['neutral', 'lucide:git-pull-request-closed', 'Closed without merging'],
            $row['unchanged'] => ['neutral', 'lucide:minus', 'No change needed'],
            $row['checks'] === \App\Models\Task::CHECKS_FAILING => ['danger', 'lucide:circle-x', $failed === [] || $cut ? 'Checks failed' : trans_choice('{1} :count check failed|[2,*] :count checks failed', count($failed))],
            $row['conflicts'] => ['warning', 'lucide:triangle-alert', 'Merge conflicts'],
            $row['checks'] === \App\Models\Task::CHECKS_PASSING => ['success', 'lucide:circle-check', 'Checks passed'],
            $row['ignored'] !== null => ['neutral', 'lucide:bell-off', $failed === [] || $cut ? 'Failing checks ignored' : trans_choice('{1} :count failing check ignored|[2,*] :count failing checks ignored', count($failed))],
            $row['checks'] === \App\Models\Task::CHECKS_PENDING => ['running', 'lucide:loader-circle', 'Checks running'],
            $row['checks'] === \App\Models\Task::CHECKS_UNREADABLE => ['neutral', 'lucide:circle-help', 'Checks can\'t be read'],
            $row['number'] !== null => ['neutral', 'lucide:circle-dashed', 'No checks yet'],
            default => ['neutral', 'lucide:circle-dashed', 'No '.($row['repository']->isGitLab() ? 'merge' : 'pull').' request yet'],
        });
    });
    $stuck = $statuses->whereIn('tone', ['danger', 'warning'])->count();
    // Folded, the title row stands for the repositories. Open, their own rows speak and it says nothing twice.
    $folded = match (true) {
        $repositoryRows->isEmpty() => null,
        ! $several => $statuses->first(),
        $stuck > 0 => ['tone' => 'danger', 'icon' => 'lucide:circle-x', 'text' => $stuck.' of '.$repositoryRows->count().' '.($stuck === 1 ? 'needs' : 'need').' attention'],
        $statuses->pluck('text')->unique()->count() === 1 => ['text' => $statuses[0]['text'].' on '.($repositoryRows->count() === 2 ? 'both' : 'all')] + $statuses[0],
        $repositoryRows->contains(fn ($row) => $row['closed']) => ['tone' => 'neutral', 'icon' => 'lucide:git-pull-request-closed', 'text' => $repositoryRows->where('closed', true)->count().' closed without merging'],
        $repositoryRows->contains(fn ($row) => $row['merged']) && $repositoryRows->every(fn ($row) => $row['merged'] || $row['unchanged']) => ['tone' => 'success', 'icon' => 'lucide:git-merge', 'text' => 'Merged'],
        $repositoryRows->contains(fn ($row) => $row['merged']) => ['tone' => 'neutral', 'icon' => 'lucide:git-merge', 'text' => $repositoryRows->where('merged', true)->count().' of '.$repositoryRows->where('number', '!==', null)->count().' merged'],
        default => ['tone' => 'neutral', 'icon' => 'lucide:circle-dashed', 'text' => $repositoryRows->contains(fn ($row) => $row['number'] !== null) ? 'In review' : 'Not started'],
    };
    $ink = ['danger' => 'font-medium text-danger-fg', 'warning' => 'font-medium text-warning-fg', 'success' => 'text-success-fg', 'running' => 'text-accent-fg', 'neutral' => 'text-fg-muted'];
@endphp
{{-- Folded to one status unless a repository needs someone: then it opens, so Fix with Pilot is in view. --}}
<x-task.details-card :title="$several ? 'Repositories' : 'Repository'" id="task-repositories" data-task-repositories collapsible
    :open="$stuck > 0 || $repositoryRows->isEmpty()" :summary="$several ? $repositoryRows->count() : null">
    @if ($folded)
        <x-slot:verdict>
            <span class="flex items-center gap-1.5 text-xs group-open/card:hidden {{ $ink[$folded['tone']] }}"><iconify-icon icon="{{ $folded['icon'] }}" class="text-sm" aria-hidden="true"></iconify-icon>{{ $folded['text'] }}</span>
        </x-slot:verdict>
    @endif
    <div class="divide-y divide-line">
    @forelse ($repositoryRows as $row)
        @php
            $repository = $row['repository'];
            $gitlab = $repository->isGitLab();
            $status = $statuses[$loop->index];
        @endphp
        <div data-task-repository="{{ $repository->id }}" data-checks="{{ $row['checks'] ?? 'none' }}">
            <details class="group/repo">
                <summary class="flex min-h-11 cursor-pointer list-none items-start gap-2 px-3.5 py-2.5 text-left hover:bg-subtle/60 [&::-webkit-details-marker]:hidden">
                    <iconify-icon icon="lucide:chevron-right" class="mt-0.5 flex-shrink-0 text-sm text-fg-muted transition-transform group-open/repo:rotate-90" aria-hidden="true"></iconify-icon>
                    <span class="min-w-0 flex-1">
                        <span class="block font-mono text-xs font-medium leading-5 text-fg [overflow-wrap:anywhere]">{{ $repository->full_name }}</span>
                        <span class="mt-0.5 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-fg-muted">
                            <span class="flex items-center gap-1.5 {{ $ink[$status['tone']] }}" data-repository-status><iconify-icon icon="{{ $status['icon'] }}" @class(['text-sm', 'motion-safe:animate-spin' => $status['tone'] === 'running']) aria-hidden="true"></iconify-icon>{{ $status['text'] }}</span>
                            @if ($row['number'] !== null)
                                <span>{{ $gitlab ? '!' : '#' }}{{ $row['number'] }}{{ $row['merged'] || $row['closed'] ? '' : ' open' }}</span>
                            @endif
                            @if ($row['order'])
                                <span data-merge-order>{{ $row['order'] }}</span>
                            @endif
                        </span>
                    </span>
                </summary>
                <ul class="space-y-1.5 px-3.5 pb-3 pl-9 text-xs text-fg-muted">
                    @if ($status['failed'] !== [] && $row['checks'] === \App\Models\Task::CHECKS_FAILING)
                        <li data-failing-checks>
                            <ul class="space-y-1" aria-label="Failed checks">
                                @foreach ($status['failed'] as $check)
                                    <li class="flex items-start gap-2 text-fg"><iconify-icon icon="lucide:x" class="mt-0.5 flex-shrink-0 text-sm text-danger-fg" aria-hidden="true"></iconify-icon><span class="min-w-0 [overflow-wrap:anywhere]">{{ $check }}</span></li>
                                @endforeach
                            </ul>
                        </li>
                    @elseif ($row['conflicts'] && $row['checks'] === \App\Models\Task::CHECKS_PASSING)
                        <li class="flex items-start gap-2"><iconify-icon icon="lucide:circle-check" class="mt-0.5 flex-shrink-0 text-sm" aria-hidden="true"></iconify-icon>Checks passed</li>
                    @endif
                    @if ($row['primary'] && $several)
                        <li class="flex items-start gap-2"><iconify-icon icon="lucide:star" class="mt-0.5 flex-shrink-0 text-sm" aria-hidden="true"></iconify-icon>Main repository</li>
                    @endif
                    <li class="flex items-start gap-2"><iconify-icon icon="lucide:git-branch" class="mt-0.5 flex-shrink-0 text-sm" aria-hidden="true"></iconify-icon><span class="min-w-0 break-all font-mono">{{ $row['branch'] ?? 'No branch yet' }}</span></li>
                    <li class="flex items-start gap-2"><x-lifna::brand-logo :brand="$gitlab ? 'gitlab' : 'github'" size="xs" class="mt-[0.1875rem]" />
                        <span class="flex min-w-0 flex-wrap gap-x-3 gap-y-1">
                            @if ($row['url'])
                                <a href="{{ $row['url'] }}" target="_blank" rel="noopener noreferrer" class="font-medium text-fg underline decoration-fg/30 underline-offset-[3px] hover:decoration-current">{{ $gitlab ? 'Merge' : 'Pull' }} request</a>
                            @endif
                            <a href="{{ $repository->webUrl() }}" target="_blank" rel="noopener noreferrer" class="font-medium text-fg underline decoration-fg/30 underline-offset-[3px] hover:decoration-current">Repository</a>
                            @if ($row['url'] && $row['checks'] === \App\Models\Task::CHECKS_UNREADABLE)
                                <a href="{{ $row['url'].($gitlab ? '/pipelines' : '/checks') }}" target="_blank" rel="noopener noreferrer" class="font-medium text-fg underline decoration-fg/30 underline-offset-[3px] hover:decoration-current">Checks</a>
                            @endif
                        </span>
                    </li>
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
                {{-- The status above says what failed; these are the two things a person can do about it. --}}
                <div class="flex flex-wrap items-center gap-2 px-3.5 pb-3 pl-9">
                    @if ($row['fixing'])
                        <p class="flex w-full flex-wrap items-center gap-x-3 gap-y-1 text-xs text-fg" data-fix-under-way>
                            <span class="flex items-center gap-1.5 font-medium"><iconify-icon icon="lucide:loader-circle" class="text-sm text-accent motion-safe:animate-spin" aria-hidden="true"></iconify-icon>Pilot is fixing this</span>
                            <a href="#latest" class="font-medium underline decoration-fg/30 underline-offset-[3px] hover:decoration-current" data-lifna-drawer-close>See progress</a>
                        </p>
                    @elseif ($canFixAndPush && $pending)
                        {{-- The button would be refused: a fix approves itself, so it never waits behind other work. --}}
                        <p class="w-full text-xs text-fg-muted" data-fix-after>You can ask Pilot to fix this once it has finished what it's doing.</p>
                    @elseif ($canFixAndPush)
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
            @elseif ($row['conflicts'] && $conflictMessageId)
                <div class="flex flex-wrap items-center gap-2 px-3.5 pb-3 pl-9">
                    <x-lifna::button size="sm" variant="secondary" icon="lucide:git-merge" class="max-sm:h-10" href="#conflicts" data-lifna-drawer-close>See conflicts</x-lifna::button>
                </div>
            @elseif ($row['ignored'] !== null)
                <div class="px-3.5 pb-3 pl-9" data-ignored-checks>
                    <p class="text-xs text-fg [overflow-wrap:anywhere]">{{ $row['failing'] }}</p>
                    <p class="mt-1 text-xs text-fg-muted [overflow-wrap:anywhere]">Ignored by {{ $row['ignored']['by_name'] }}: “{{ $row['ignored']['reason'] }}”. A new commit brings it back.</p>
                    @unless ($pending)
                        <div class="mt-2 flex flex-wrap items-center gap-2">
                            @include('tasks.partials.check-follow-up', ['variant' => 'secondary', 'size' => 'sm'])
                            @if ($canApprove)
                                <form method="POST" action="{{ route('projects.tasks.checks.stop-ignoring', [$project, $task, $repository->id]) }}">
                                    @csrf
                                    @method('DELETE')
                                    <x-lifna::button size="sm" variant="ghost" icon="lucide:bell" class="max-sm:h-10" data-stop-ignoring>Stop ignoring</x-lifna::button>
                                </form>
                            @endif
                        </div>
                    @endunless
                </div>
            @elseif ($row['checks'] === \App\Models\Task::CHECKS_UNREADABLE && $repository->installation)
                @php($access = app(\App\Services\GitHub\ChecksAccess::class)->explain($repository->installation))
                <p class="px-3.5 pb-1.5 pl-9 text-xs text-fg-muted" data-unreadable-checks>{{ $access['text'] }}</p>
                <div class="flex flex-wrap items-center gap-2 px-3.5 pb-3 pl-9">
                    @if ($access['url'])
                        <x-lifna::button size="sm" variant="secondary" icon="lucide:external-link" class="max-sm:h-10" :href="$access['url']" target="_blank" rel="noopener noreferrer">{{ $access['action'] }}</x-lifna::button>
                    @endif
                    <form method="POST" action="{{ route('projects.tasks.checks', [$project, $task]) }}" data-check-again>
                        @csrf
                        <x-lifna::button size="sm" variant="ghost" icon="lucide:refresh-cw" class="max-sm:h-10">Check again</x-lifna::button>
                    </form>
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
