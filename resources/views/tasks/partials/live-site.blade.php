@if ($liveSite !== null)
    @php
        $repository = $task->repository;
        $what = implode(' and ', array_filter([
            $repository->log_provider !== null ? 'search its error logs' : null,
            $repository->watch_site ? 'read what site watching has seen' : null,
        ]));
    @endphp
    <x-lifna::card :title="$liveSiteLabel" data-live-site="{{ $liveSite ? 'on' : 'off' }}">
        <div class="space-y-3 text-sm">
            <p class="flex items-center gap-2 text-slate-800">
                <x-lifna::status-dot :tone="$liveSite ? 'success' : 'neutral'" /> {{ $liveSite ? 'On for this task' : 'Off for this task' }}
            </p>
            <p class="text-slate-600">{{ $liveSite ? 'The agent can' : 'Turned on, the agent can' }} {{ $what }} for {{ $repository->hosting_site_name ?? $repository->full_name }}.</p>
            @if ($canChat)
                <form method="POST" action="{{ route('projects.tasks.live-site', [$project, $task]) }}">
                    @csrf
                    @method('PUT')
                    <input type="hidden" name="live_site" value="{{ $liveSite ? 0 : 1 }}">
                    <x-lifna::button size="sm" :variant="$liveSite ? 'secondary' : 'primary'" :icon="$liveSite ? 'lucide:eye-off' : 'lucide:activity'">{{ ($liveSite ? 'Turn off ' : 'Turn on ').$liveSiteShortLabel }}</x-lifna::button>
                </form>
            @endif
            @if ($task->live_site === null)
                <p class="text-xs text-slate-500">{{ $liveSite ? 'Turned on by the task\'s workflow.' : 'Off by default.' }}</p>
            @endif
        </div>
    </x-lifna::card>
@endif
