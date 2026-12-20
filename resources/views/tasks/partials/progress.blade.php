@php
    $waiting = \App\Services\Tasks\TaskProgress::isWaiting($steps);
    $failed = collect($steps)->firstWhere('state', 'failed');
    $current = $failed ?? collect($steps)->first(fn ($step) => in_array($step['state'], ['waiting', 'current'], true));
    $timeline = ['done' => 'done', 'current' => 'current', 'waiting' => 'warning', 'failed' => 'failed', 'upcoming' => 'pending'];
@endphp
<div id="task-progress">
    <x-lifna::card padding="p-4" data-task-state="{{ $lifecycleState }}">
        <div class="flex items-center justify-between gap-2">
            <h3 class="text-sm font-semibold text-fg">{{ \App\Services\Tasks\TaskLifecycle::LABELS[$lifecycleState] }}</h3>
            @if ($waiting)
                <x-lifna::badge tone="warning">Waiting on you</x-lifna::badge>
            @elseif ($withSomeoneElse)
                {{-- Who has it is in the UAT step; a name here crowded the card title. --}}
                <x-lifna::badge tone="info">{{ $task->ticket_in_uat ? 'In UAT' : 'In review' }}</x-lifna::badge>
            @elseif ($failed)
                <x-lifna::badge tone="danger">Needs a retry</x-lifna::badge>
            @else
                <x-lifna::badge :tone="match ($task->statusTone()) { 'purple' => 'accent', default => $task->statusTone() }">{{ $task->statusLabel() }}</x-lifna::badge>
            @endif
        </div>

        {{-- Pilot's four states. Colour is not the only signal: each segment is named for screen readers and in the list below. --}}
        <ol class="mt-3 grid grid-cols-4 gap-1" aria-label="Pilot state" data-lifecycle>
            @foreach ($lifecycle as $stage)
                <li @if ($stage['state'] === 'current') aria-current="step" @endif>
                    <span @class(['block h-1 rounded-full', 'bg-fg' => $stage['state'] === 'done', 'bg-accent' => $stage['state'] === 'current', 'bg-line-strong' => $stage['state'] === 'upcoming']) aria-hidden="true"></span>
                    <span @class(['mt-1 block truncate text-2xs', 'font-medium text-fg' => $stage['state'] === 'current', 'text-fg-muted' => $stage['state'] !== 'current'])><span aria-hidden="true">{{ $stage['key'] === 'feedback' ? 'Feedback' : $stage['label'] }}</span><span class="sr-only">{{ $stage['label'] }}, {{ $stage['state'] === 'done' ? 'done' : ($stage['state'] === 'current' ? 'current' : 'not started') }}</span></span>
                </li>
            @endforeach
        </ol>

        @if ($current)
            <div class="mt-3 border-t border-line pt-3 text-sm" data-outstanding="{{ $current['state'] }}">
                <p @class(['font-medium', 'text-danger-fg' => $current['state'] === 'failed', 'text-fg' => $current['state'] !== 'failed'])>{{ $current['label'] }}</p>
                @if ($current['detail'])
                    <p class="mt-0.5 break-words text-xs text-fg-muted">{{ $current['detail'] }}</p>
                @endif
                @if ($current['state'] === 'waiting' && $openQuestions && $canChat)
                    <a href="#questions" data-lifna-drawer-close class="mt-2 inline-flex items-center gap-1 text-xs font-medium text-accent-fg hover:underline">Answer {{ count($openQuestions->questions) === 1 ? 'the question' : 'the questions' }} <iconify-icon icon="lucide:arrow-right" aria-hidden="true"></iconify-icon></a>
                @endif
                @if ($current['state'] === 'failed' && $canChat)
                    <form method="POST" action="{{ route('projects.tasks.retry', [$project, $task]) }}" class="mt-2">
                        @csrf
                        <x-lifna::button size="sm" variant="secondary" icon="lucide:rotate-ccw">Try again</x-lifna::button>
                    </form>
                @endif
            </div>
        @endif

        <details class="group/steps mt-3 border-t border-line pt-2" data-workflow-steps>
            <summary class="flex min-h-8 cursor-pointer list-none items-center gap-1.5 text-xs font-medium text-fg-muted hover:text-fg [&::-webkit-details-marker]:hidden">
                <iconify-icon icon="lucide:chevron-right" class="text-sm transition-transform group-open/steps:rotate-90" aria-hidden="true"></iconify-icon>
                <span class="min-w-0 flex-1 truncate">{{ $workflowName ? 'Workflow: '.$workflowName : 'Workflow steps' }}</span>
            </summary>
            <ol class="mt-2">
                @foreach ($steps as $step)
                    <x-lifna::timeline-item :status="$timeline[$step['state']] ?? 'pending'" :last="$loop->last" :time="$step['at']?->diffForHumans(short: true, syntax: \Carbon\CarbonInterface::DIFF_ABSOLUTE)"
                        :label="match ($step['state']) { 'waiting' => 'Waiting on you', 'failed' => 'Failed', 'done' => 'Done', 'current' => 'In progress', default => 'Not started' }">
                        <x-slot:title>
                            @if ($step['key'] === 'pull_request' && $task->pull_request_url)
                                <a href="{{ $task->pull_request_url }}" target="_blank" rel="noopener" class="hover:underline">{{ $step['label'] }}</a>
                            @else
                                {{ $step['label'] }}
                            @endif
                        </x-slot:title>
                        @if ($step['detail'])
                            <span class="break-words text-xs">{{ $step['detail'] }}</span>
                        @endif
                    </x-lifna::timeline-item>
                @endforeach
            </ol>
        </details>
    </x-lifna::card>
</div>
