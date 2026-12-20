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
        <x-lifna::card padding="p-0">
            <details class="group/spend" data-task-spend-card>
                <summary class="flex min-h-11 cursor-pointer list-none items-center gap-2 px-4 text-sm [&::-webkit-details-marker]:hidden">
                    <span class="flex-1 font-semibold text-fg">AI spend</span>
                    <span class="font-mono tabular-nums text-fg">~{{ \App\Services\Reports\AiCurrency::format($task->estimatedCost()) }}</span>
                    <iconify-icon icon="lucide:chevron-right" class="text-sm text-fg-muted transition-transform group-open/spend:rotate-90" aria-hidden="true"></iconify-icon>
                </summary>
                <dl class="space-y-3 border-t border-line px-4 py-3 text-sm" data-task-spend>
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
                    @if ($spend['stages'] !== [])
                        <p class="text-xs text-fg-muted">{{ number_format($spend['cache_rate'] * 100) }}% of the prompt was served from cache, which costs a fraction of the normal price.</p>
                    @else
                        <p class="text-xs text-fg-muted">No AI calls yet.</p>
                    @endif
                </dl>
            </details>
        </x-lifna::card>
    @endif
    @if ($canArchive && ! $task->isArchived())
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
    @if ($task->isTriage())
        <p class="px-1 text-xs text-fg-muted">Support triage: the agent reads the ticket, looks through the repository and drafts a comment. Nothing is posted to Jira until someone who can approve plans reviews it and posts it.</p>
    @else
        <p class="px-1 text-xs text-fg-muted">The agent can look through the repository's files. It can't change code until the plan is approved. {{ $project->organisation->approversLabel() }} can approve it.</p>
    @endif
</div>
