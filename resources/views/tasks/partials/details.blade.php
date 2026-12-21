{{-- Everything about the task that isn't the conversation, as a short stack of cards: what state it is in first, then where the work lives. --}}
<div class="space-y-3" data-task-details>
    @include('tasks.partials.progress')
    @unless ($task->isTriage())
        @include('tasks.partials.repositories')
    @endunless
    @include('tasks.partials.preview')
    @include('tasks.partials.ticket')
    @include('tasks.partials.people')
    @if ($task->source === \App\Models\Task::SOURCE_JIRA)
        @include('tasks.partials.ticket-files')
    @endif
    @include('tasks.partials.live-site')
    @if ($canSeeSpend)
        @php($spend = $task->spendByStage())
        <section class="overflow-hidden rounded-card border border-line bg-surface shadow-surface">
            <details class="group/spend" data-task-spend-card>
                <summary class="flex min-h-11 cursor-pointer list-none items-center gap-2 px-3.5 text-sm [&::-webkit-details-marker]:hidden">
                    <span class="flex-1 font-semibold text-fg">AI spend</span>
                    <span class="font-mono tabular-nums text-fg">~{{ \App\Services\Reports\AiCurrency::format($task->estimatedCost()) }}</span>
                    <iconify-icon icon="lucide:chevron-right" class="text-sm text-fg-muted transition-transform group-open/spend:rotate-90" aria-hidden="true"></iconify-icon>
                </summary>
                <dl class="space-y-3 border-t border-line px-3.5 py-3 text-sm" data-task-spend>
                    <div class="flex items-baseline justify-between gap-2"><dt class="text-xs text-fg-muted">So far</dt><dd class="font-mono font-medium tabular-nums text-fg">~{{ \App\Services\Reports\AiCurrency::format($task->estimatedCost()) }}</dd></div>
                    @foreach ($spend['stages'] as $stage)
                        <div class="flex items-baseline justify-between gap-2">
                            <dt class="min-w-0">
                                <span class="block text-fg">{{ $stage['label'] }}</span>
                                <span class="block text-xs text-fg-muted">{{ trans_choice('{1} :count call|[2,*] :count calls', $stage['calls']) }} · {{ number_format($stage['tokens']) }} tokens</span>
                            </dt>
                            <dd class="font-mono tabular-nums text-fg">~{{ \App\Services\Reports\AiCurrency::format($stage['cost']) }}</dd>
                        </div>
                    @endforeach
                    @php($helpers = $task->helperRuns()->get())
                    @if ($helpers->isNotEmpty())
                        <p class="text-xs text-fg-muted" data-helper-spend>{{ trans_choice('{1} :count helper|[2,*] :count helpers', $helpers->count()) }} on {{ $helpers->first()->model }} ~{{ \App\Services\Reports\AiCurrency::format($helpers->sum(fn ($run) => $run->estimatedCost()), 4) }}</p>
                    @endif
                    @if ($spend['stages'] !== [])
                        <p class="text-xs text-fg-muted">{{ number_format($spend['cache_rate'] * 100) }}% of the prompt was served from cache, which costs a fraction of the normal price.</p>
                    @else
                        <p class="text-xs text-fg-muted">No AI calls yet.</p>
                    @endif
                </dl>
            </details>
        </section>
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
