{{-- The title keeps at least 14rem, so on a narrow screen the status and actions wrap below it instead of squeezing it away. --}}
<div class="flex flex-wrap items-center gap-3 border-t border-line px-6 py-3 first:border-t-0" data-ticket="{{ $ticket['reference'] }}">
    <iconify-icon icon="{{ ['jira' => 'lucide:ticket', 'github' => 'lucide:github', 'gitlab' => 'lucide:gitlab'][$ticket['source']] }}" class="text-lg text-fg-subtle" title="{{ ['jira' => 'Jira', 'github' => 'GitHub', 'gitlab' => 'GitLab'][$ticket['source']] }}"></iconify-icon>
    <div class="min-w-0 flex-1 basis-56">
        <a href="{{ $ticket['url'] }}" target="_blank" rel="noopener" class="block truncate text-sm font-medium text-fg hover:text-fg"
            @if ($ticket['source'] === 'jira') data-jira-preview="{{ route('projects.jira.preview', [$project, $ticket['key'], 'repository' => $repository->id]) }}" @endif>{{ $ticket['title'] }}</a>
        <p class="truncate text-xs text-fg-muted">
            <span class="font-mono">{{ $ticket['source'] === 'jira' ? $ticket['reference'] : '#'.$ticket['number'] }}</span>
            @foreach ($ticket['details'] as $detail) · {{ $detail }} @endforeach
            @if ($ticket['updated']) · updated {{ $ticket['updated']->diffForHumans() }} @endif
        </p>
    </div>
    <x-lifna::badge :tone="$ticket['tone']">{{ $ticket['status'] }}</x-lifna::badge>
    @if ($ticket['task']?->isWaitingForPickup())
        <a href="{{ route('projects.tasks.show', [$project, $ticket['task_id']]) }}" @class([
            'inline-flex items-center gap-1.5 rounded-control border px-2.5 py-1 text-xs font-medium',
            'border-warning-line bg-warning-soft text-warning-fg hover:bg-warning-soft' => $ticket['task']->needs_design !== null,
            'border-accent-line bg-accent-soft text-accent-fg hover:bg-subtle' => $ticket['task']->needs_design === null,
        ]) data-planned-ahead>
            <iconify-icon icon="{{ $ticket['task']->needs_design !== null ? 'lucide:pen-tool' : 'lucide:moon' }}"></iconify-icon>
            {{ $ticket['task']->needs_design !== null ? 'Needs design' : ($ticket['task']->status === \App\Models\Task::STATUS_PLAN_READY ? 'Plan ready' : 'Planning overnight') }}
        </a>
        <form method="POST" action="{{ route('projects.jira.store', $project) }}">
            @csrf
            <input type="hidden" name="repository_id" value="{{ $repository->id }}">
            <input type="hidden" name="key" value="{{ $ticket['key'] }}">
            <x-lifna::button size="sm" icon="lucide:hand">Pick up</x-lifna::button>
        </form>
    @elseif ($ticket['task'])
        <a href="{{ route('projects.tasks.show', [$project, $ticket['task_id']]) }}" class="inline-flex items-center gap-1.5 rounded-control border border-accent-line bg-accent-soft px-2.5 py-1 text-xs font-medium text-accent-fg hover:bg-subtle" title="Already a task">
            <iconify-icon icon="lucide:message-square-text"></iconify-icon> Task · {{ $ticket['task']->statusLabel() }}
        </a>
    @elseif ($ticket['pickup_blocked'] ?? null)
        <span class="text-xs text-fg-muted" title="{{ $ticket['pickup_blocked']['title'] }}" data-pickup-blocked>{{ $ticket['pickup_blocked']['label'] }}</span>
        <span class="sr-only">{{ $ticket['pickup_blocked']['title'] }}</span>
    @else
        <form method="POST" action="{{ match ($ticket['source']) { 'jira' => route('projects.jira.store', $project), 'gitlab' => route('projects.gitlab-issues.store', $project), default => route('projects.issues.store', $project) } }}" class="flex items-center gap-1">
            @csrf
            @if ($ticket['source'] === 'jira')
                <input type="hidden" name="repository_id" value="{{ $repository->id }}">
                <input type="hidden" name="key" value="{{ $ticket['key'] }}">
            @else
                <input type="hidden" name="repository_id" value="{{ $ticket['repository_id'] }}">
                <input type="hidden" name="number" value="{{ $ticket['number'] }}">
            @endif
            <x-lifna::button size="sm" icon="lucide:hand">Pick up</x-lifna::button>
            <x-lifna::button size="sm" variant="ghost" icon="lucide:moon" name="overnight" value="1" title="Pick up now and plan overnight at half price">Overnight</x-lifna::button>
        </form>
    @endif
</div>
