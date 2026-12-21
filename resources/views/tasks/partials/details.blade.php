{{-- Everything about the task that isn't the conversation, as a short stack of cards: what state it is in first, then where the work lives. --}}
<div class="space-y-3" data-task-details>
    @include('tasks.partials.progress')
    @php($investigation = ! $task->isTriage() && ! app(\App\Services\Workflows\WorkflowService::class)->settingsFor($task)->build && ! $task->hasOpenPullRequest())
    @if ($investigation)
        {{-- Investigation only: no branch, pull request or checks will ever appear, so none are shown as "not started". --}}
        <x-task.details-card :title="$repositoryRows->count() > 1 ? 'Repositories' : 'Repository'" data-task-repositories data-investigation collapsible :open="false" summary="Investigation only">
            <ul class="space-y-1.5 px-3.5 py-3 text-sm">
                @foreach ($repositoryRows as $row)
                    <li class="font-mono text-xs font-medium text-fg [overflow-wrap:anywhere]">{{ $row['repository']->full_name }}</li>
                @endforeach
                <li class="text-xs text-fg-muted">Pilot reads the code to report its findings. It never creates a branch or pull request in this workflow.</li>
            </ul>
        </x-task.details-card>
    @elseif (! $task->isTriage())
        @include('tasks.partials.repositories')
    @endif
    @include('tasks.partials.preview')
    @include('tasks.partials.ticket')
    @include('tasks.partials.people')
    @if ($task->source === \App\Models\Task::SOURCE_JIRA)
        @include('tasks.partials.ticket-files')
    @endif
    @include('tasks.partials.live-site')
    @if ($canSeeSpend)
        @php($spend = $task->spendByStage())
        <x-task.details-card title="AI spend" data-task-spend-card collapsible :open="false" :summary="'~'.\App\Services\Reports\AiCurrency::estimate($task->estimatedCost())">
                <dl class="space-y-3 px-3.5 py-3 text-sm" data-task-spend>
                    <div class="flex items-baseline justify-between gap-2"><dt class="text-xs text-fg-muted">So far</dt><dd class="font-mono font-medium tabular-nums text-fg">~{{ \App\Services\Reports\AiCurrency::estimate($task->estimatedCost()) }}</dd></div>
                    @foreach ($spend['stages'] as $stage)
                        <div class="flex items-baseline justify-between gap-2">
                            <dt class="min-w-0">
                                <span class="block text-fg">{{ $stage['label'] }}</span>
                                <span class="block text-xs text-fg-muted">{{ trans_choice('{1} :count call|[2,*] :count calls', $stage['calls']) }} · {{ number_format($stage['tokens']) }} tokens</span>
                            </dt>
                            <dd class="font-mono tabular-nums text-fg">~{{ \App\Services\Reports\AiCurrency::estimate($stage['cost']) }}</dd>
                        </div>
                    @endforeach
                    @php($helpers = $task->helperRuns()->get())
                    @if ($helpers->isNotEmpty())
                        <p class="text-xs text-fg-muted" data-helper-spend>{{ trans_choice('{1} :count helper|[2,*] :count helpers', $helpers->count()) }} on {{ $helpers->first()->model }} ~{{ \App\Services\Reports\AiCurrency::estimate($helpers->sum(fn ($run) => $run->estimatedCost())) }}</p>
                    @endif
                    @if ($spend['stages'] !== [])
                        <p class="text-xs text-fg-muted">{{ number_format($spend['cache_rate'] * 100) }}% of the prompt was served from cache, which costs a fraction of the normal price.</p>
                    @else
                        <p class="text-xs text-fg-muted">No AI calls yet.</p>
                    @endif
                </dl>
        </x-task.details-card>
    @endif
    @if ($canArchive && ! $task->isArchived() && $task->awaitsTestingAfterMerge())
        <p class="px-1 text-xs text-fg-muted" data-archive-blocked>This task can be archived once testing passes after merging, as its workflow requires.</p>
    @elseif ($canArchive && ! $task->isArchived())
        <form method="POST" action="{{ route('projects.tasks.archive', [$project, $task]) }}" class="px-1" data-archive-task>
            @csrf
            <x-lifna::button type="submit" size="sm" variant="ghost" icon="lucide:archive">Archive task</x-lifna::button>
            @error('archive')
                <p class="mt-1 text-xs text-danger-fg" role="alert">{{ $message }}</p>
            @else
                <p class="mt-1 text-xs text-fg-muted">Tidies it out of the task list and the sidebar. Nothing is deleted, and you can restore it.</p>
            @enderror
        </form>
    @endif
</div>
