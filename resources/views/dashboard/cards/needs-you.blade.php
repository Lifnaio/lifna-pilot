<x-lifna::card title="Needs you" subtitle="Questions from the agent, plans and comments to approve, failed steps and pull requests ready to merge. Yours come first." padding="p-0" data-needs-you>
    @if ($dashboard['waitingCount'])
        <x-slot:actions>
            <x-lifna::badge tone="warning" data-needs-you-total>{{ $dashboard['waitingCount'] }}</x-lifna::badge>
        </x-slot:actions>
    @endif
    @forelse ($dashboard['waiting'] as $item)
        <a href="{{ route('projects.tasks.show', [$item['task']->project_id, $item['task']]) }}" class="flex items-center gap-3 border-t border-slate-100 px-5 py-3 first:border-t-0 hover:bg-slate-50">
            <span class="flex h-8 w-8 flex-shrink-0 items-center justify-center rounded-full bg-amber-50 text-amber-600">
                <iconify-icon icon="{{ $item['state']['icon'] }}" class="text-base"></iconify-icon>
            </span>
            <div class="min-w-0 flex-1">
                <p class="truncate text-sm font-medium text-slate-800">{{ $item['task']->title }}</p>
                <p class="text-xs text-slate-500"><span class="font-medium text-amber-700">{{ $item['state']['label'] }}</span> · {{ $item['task']->project->name }}@unless ($item['yours']) · started by {{ $item['task']->creator?->name ?? 'someone else' }}@endunless · {{ $item['task']->updated_at->diffForHumans() }}</p>
            </div>
            <iconify-icon icon="lucide:chevron-right" class="text-slate-300"></iconify-icon>
        </a>
    @empty
        <div class="flex items-center gap-3 px-5 pb-5 text-sm text-slate-500">
            <iconify-icon icon="lucide:circle-check" class="text-lg text-emerald-600"></iconify-icon> Nothing needs you right now.
        </div>
    @endforelse
</x-lifna::card>
