@php
    $waiting = \App\Services\Tasks\TaskProgress::isWaiting($steps);
    $failed = collect($steps)->firstWhere('state', 'failed');
    // A follow-up plan is reviewed while its pull request stays open. The four states call that Awaiting feedback, so the
    // count stays with the pull request rather than dropping back to the plan.
    $from = $lifecycleState === 'feedback' ? (int) collect($steps)->search(fn ($step) => $step['key'] === 'pull_request') : 0;
    $current = $failed ?? collect($steps)->slice($from)->first(fn ($step) => in_array($step['state'], ['waiting', 'current'], true));
    $position = collect($steps)->search(fn ($step) => $step === $current);
    // A ticket comment isn't a step of the workflow, but it is what the task waits for.
    if ($current && in_array($attention['state']['reason'], ['jira_comment', 'jira_unreadable'], true)) {
        $current = [...$current, 'label' => $attention['state']['label'], 'state' => 'waiting', 'detail' => null];
    }
    $timeline = ['done' => 'done', 'current' => 'current', 'waiting' => 'warning', 'failed' => 'failed', 'upcoming' => 'pending'];
    $tone = match (true) {
        $task->hasFailingChecks() || (bool) $failed => 'danger',
        $waiting => 'warning',
        $lifecycleState === 'done' => 'success',
        $lifecycleState === 'implement' => 'accent',
        default => 'neutral',
    };
    // The one thing outstanding, and where in the conversation to deal with it.
    $anchor = match (true) {
        (bool) $openQuestions => '#questions',
        $task->status === \App\Models\Task::STATUS_PLAN_READY => '#plan-v'.($task->latestPlan()?->version ?? 1),
        (bool) ($jiraCommentId ?? null) => '#jira-comment',
        $attention['state']['reason'] === 'jira_unreadable' => '#jira-unreadable',
        $ticketSuggestions->isNotEmpty() => '#ticket-suggestions',
        ($openTest ?? null) || ($testingReady ?? null) => '#testing',
        default => '#latest',
    };
    $mark = fn (string $state) => match ($state) {
        'failed' => ['bg-danger-solid text-danger-on', 'lucide:x'],
        'waiting' => ['bg-warning-solid text-warning-on', null],
        default => ['bg-accent-solid text-accent-on', 'lucide:loader-circle'],
    };
    $holder = $attention['state']['reason'] === 'someone_else' ? $attention['state']['label'] : null;
    // The outstanding row names the current step when it needs someone, so the workflow line then names only the workflow.
    $outstanding = $current && (in_array($current['state'], ['waiting', 'failed'], true) || $attention['mine']) && ! $holder;
@endphp
<div id="task-progress">
    <x-task.details-card title="Pilot state" data-task-state="{{ $lifecycleState }}">
        {{-- The steps below already name the state, so a badge appears only for a failure or a test result, which they can't show. --}}
        @if ($tone === 'danger')
            <x-slot:verdict><x-lifna::badge tone="danger">{{ $task->hasFailingChecks() ? 'Checks failing' : 'Step failed' }}</x-lifna::badge></x-slot:verdict>
        @elseif ($testResult ?? null)
            @php($testPassed = $testResult->status === \App\Models\TaskTestRun::STATUS_PASSED)
            <x-slot:verdict><x-lifna::badge :tone="$testPassed ? 'success' : 'danger'" :icon="$testPassed ? 'lucide:check' : 'lucide:x'" data-test-verdict>{{ $testPassed ? 'Testing passed' : 'Testing failed' }}</x-lifna::badge></x-slot:verdict>
        @endif

        <div class="px-3.5 py-3">
            {{-- Pilot's four states, on lifna-ui's steps: each state has its own shape, and the position is spoken. --}}
            @php($at = collect($lifecycle)->search(fn ($stage) => $stage['state'] === 'current'))
            <x-lifna::steps label="Pilot state" data-lifecycle
                :steps="collect($lifecycle)->pluck('label')->all()"
                :current="$at === false ? count($lifecycle) : $at" />
        </div>

        <details class="group/steps border-t border-line" data-workflow-steps>
            <summary class="flex min-h-11 cursor-pointer list-none items-center gap-2 px-3.5 py-2 text-left [&::-webkit-details-marker]:hidden">
                <iconify-icon icon="lucide:chevron-right" class="text-sm text-fg-muted transition-transform group-open/steps:rotate-90" aria-hidden="true"></iconify-icon>
                <span class="min-w-0 flex-1">
                    <span class="block truncate text-sm text-fg">{{ $workflowName ?? 'Workflow steps' }}{{ $task->workflowVersion ? ' v'.$task->workflowVersion->version : '' }}</span>
                    @unless ($outstanding)
                        <span class="block truncate text-xs text-fg-muted">{{ $current['label'] ?? 'Complete' }}</span>
                    @endunless
                </span>
                <span class="flex-shrink-0 font-mono text-xs tabular-nums text-fg-muted">{{ $position === false ? count($steps) : $position + 1 }} of {{ count($steps) }}</span>
            </summary>
            <ol class="px-3.5 pb-3 pl-10">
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

        <div class="flex items-center gap-2.5 border-t border-line px-3.5 py-2.5" data-outstanding="{{ $current['state'] ?? 'none' }}">
            @if ($outstanding)
                @php([$markClass, $markIcon] = $mark($current['state'] === 'failed' ? 'failed' : 'waiting'))
                <span class="relative flex h-5 w-5 flex-shrink-0 items-center justify-center rounded-full {{ $markClass }}" aria-hidden="true">
                    @if ($markIcon)<iconify-icon icon="{{ $markIcon }}" class="text-xs"></iconify-icon>@else<span class="text-xs font-bold leading-none">!</span>@endif
                </span>
                <div class="min-w-0 flex-1">
                    <p class="text-sm font-medium text-fg">{{ $current['label'] }}</p>
                    @if ($current['detail'])
                        <p class="break-words text-xs text-fg-muted">{{ $current['detail'] }}</p>
                    @endif
                </div>
                @if (($current['state'] === 'failed' || $attention['state']['reason'] === 'stopped') && $canChat)
                    <form method="POST" action="{{ route('projects.tasks.retry', [$project, $task]) }}">
                        @csrf
                        <x-lifna::button size="sm" variant="secondary" icon="lucide:rotate-ccw" class="max-sm:h-10">Try again</x-lifna::button>
                    </form>
                @else
                    <x-lifna::button size="sm" variant="secondary" :href="$anchor" data-lifna-drawer-close class="max-sm:h-10">Open</x-lifna::button>
                @endif
            @else
                <p class="min-w-0 flex-1 text-xs text-fg-muted">
                    @if ($holder)
                        {{ \Illuminate\Support\Str::before($holder, ' · ') }}{{ \Illuminate\Support\Str::contains($holder, ' · ') ? ', '.\Illuminate\Support\Str::after($holder, ' · ') : '' }}. Nothing needs you.
                    @elseif ($lifecycleState === 'done')
                        {{ $task->status === \App\Models\Task::STATUS_NOT_NEEDED ? 'Finished without a change.' : 'Delivered.' }} {{ ($jiraCommentId ?? null) ? 'A Jira comment to read.' : 'Nothing is outstanding.' }}
                    @elseif ($attention['state']['group'] === \App\Services\Tasks\TaskAttention::WORKING)
                        Pilot is working. Nothing needs you.
                    @else
                        {{ $current['label'] ?? 'Nothing needs you right now.' }}{{ ($current['detail'] ?? null) ? ': '.lcfirst($current['detail']) : '' }}
                    @endif
                </p>
            @endif
        </div>
    </x-task.details-card>
</div>
