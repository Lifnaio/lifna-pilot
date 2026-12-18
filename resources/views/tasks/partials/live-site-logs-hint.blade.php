@if ($logsHint !== null)
    <p class="text-slate-600" data-logs-not-set-up>{{ $logsHint }}
        @if ($canSetUpLogs)
            <a href="{{ route('projects.settings', $project) }}#logs" class="font-medium text-purple-700 hover:underline">Set up log filters</a>
        @else
            {{ 'An owner or admin can set them up in the project\'s settings.' }}
        @endif
    </p>
@endif
