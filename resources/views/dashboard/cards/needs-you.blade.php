<x-lifna::card :level="2" title="Needs you" subtitle="Questions from the agent, plans and comments to approve, failed steps and pull requests ready to merge. Yours come first." padding="p-0" data-needs-you>
    @if ($dashboard['waitingCount'])
        <x-slot:actions>
            <x-lifna::badge tone="warning" data-needs-you-total>{{ $dashboard['waitingCount'] }}</x-lifna::badge>
        </x-slot:actions>
    @endif
    @forelse ($dashboard['waiting'] as $item)
        <a href="{{ route('projects.tasks.show', [$item['task']->project_id, $item['task']]) }}" class="flex items-center gap-3 border-t border-line px-5 py-3 first:border-t-0 hover:bg-subtle">
            <span class="flex h-8 w-8 flex-shrink-0 items-center justify-center rounded-full bg-warning-soft text-warning-fg">
                <iconify-icon icon="{{ $item['state']['icon'] }}" class="text-base"></iconify-icon>
            </span>
            <div class="min-w-0 flex-1">
                <p class="truncate text-sm font-medium text-fg">{{ $item['task']->title }}</p>
                <p class="text-xs text-fg-muted"><span class="font-medium text-warning-fg">{{ $item['state']['label'] }}</span> · {{ $item['task']->repository?->full_name ?? $item['task']->project->name }}@unless ($item['yours']) · started by {{ $item['task']->creator?->name ?? 'someone else' }}@endunless · {{ $item['task']->updated_at->diffForHumans() }}</p>
            </div>
            <iconify-icon icon="lucide:chevron-right" class="text-fg-subtle"></iconify-icon>
        </a>
    @empty
        <div class="flex items-center gap-3 px-5 pb-5 text-sm text-fg-muted">
            <iconify-icon icon="lucide:circle-check" class="text-lg text-success-fg"></iconify-icon> Nothing needs you right now.
        </div>
    @endforelse
</x-lifna::card>
