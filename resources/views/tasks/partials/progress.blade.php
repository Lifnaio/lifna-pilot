<div id="task-progress">
    <x-lifna::card title="Progress">
        <x-slot:actions>
            @if (\App\Services\Tasks\TaskProgress::isWaiting($steps))
                <x-lifna::badge tone="warning">Waiting on you</x-lifna::badge>
            @elseif ($withSomeoneElse)
                {{-- Who has it is in the UAT step; a name here crowded the card title. --}}
                <x-lifna::badge tone="info">{{ $task->ticket_in_uat ? 'In UAT' : 'In review' }}</x-lifna::badge>
            @else
                <x-lifna::badge :tone="$task->statusTone()">{{ $task->statusLabel() }}</x-lifna::badge>
            @endif
        </x-slot:actions>
        <ol class="-my-1">
            @foreach ($steps as $step)
                @php($state = $step['state'])
                <li class="relative flex gap-3 pb-4 last:pb-0">
                    @unless ($loop->last)
                        <span @class(['absolute left-[0.6875rem] top-6 -bottom-0 w-px', 'bg-accent-line' => $state === 'done', 'bg-line' => $state !== 'done']) aria-hidden="true"></span>
                    @endunless
                    <span @class([
                        'relative z-10 flex h-6 w-6 flex-shrink-0 items-center justify-center rounded-full text-xs',
                        'bg-fg text-fg-inverse' => $state === 'done',
                        'bg-surface text-accent-fg ring-2 ring-accent' => $state === 'current',
                        'bg-warning-soft text-warning-fg ring-2 ring-warning' => $state === 'waiting',
                        'bg-danger-solid text-danger-on' => $state === 'failed',
                        'bg-surface text-fg-subtle ring-1 ring-line-strong' => $state === 'upcoming',
                    ])>
                        @if ($state === 'done')
                            <iconify-icon icon="lucide:check"></iconify-icon>
                        @elseif ($state === 'failed')
                            <iconify-icon icon="lucide:x"></iconify-icon>
                        @elseif ($state === 'waiting')
                            <iconify-icon icon="{{ $step['key'] === 'pull_request' ? 'lucide:git-merge' : 'lucide:message-circle-question' }}"></iconify-icon>
                        @elseif ($state === 'current')
                            <span class="h-2 w-2 rounded-full bg-accent {{ in_array($step['key'], ['build', 'planning'], true) && $pending ? 'animate-pulse' : '' }}"></span>
                        @else
                            <span class="h-1.5 w-1.5 rounded-full bg-line-strong"></span>
                        @endif
                    </span>
                    <div class="min-w-0 flex-1 pt-0.5">
                        <p @class(['text-sm font-medium', 'text-fg' => in_array($state, ['done', 'current'], true), 'text-warning-fg' => $state === 'waiting', 'text-danger-fg' => $state === 'failed', 'text-fg-subtle' => $state === 'upcoming'])>
                            @if ($step['key'] === 'pull_request' && $task->pull_request_url)
                                <a href="{{ $task->pull_request_url }}" target="_blank" rel="noopener" class="hover:text-fg hover:underline">{{ $step['label'] }}</a>
                            @else
                                {{ $step['label'] }}
                            @endif
                        </p>
                        @if ($step['detail'])
                            <p @class(['text-xs break-words', 'text-fg-muted' => $state !== 'failed', 'text-danger-fg' => $state === 'failed'])>{{ $step['detail'] }}</p>
                        @endif
                        @if ($step['at'])
                            <p class="text-xs text-fg-subtle" title="{{ $step['at']->toDayDateTimeString() }}">{{ $step['at']->diffForHumans() }}</p>
                        @endif
                        @if ($state === 'waiting' && $openQuestions && $canChat)
                            <a href="#questions" class="mt-2 inline-flex items-center gap-1 text-xs font-medium text-warning-fg hover:text-warning-fg">Answer {{ count($openQuestions->questions) === 1 ? 'the question' : 'the questions' }} <iconify-icon icon="lucide:arrow-down"></iconify-icon></a>
                        @endif
                        @if ($state === 'failed' && $canChat)
                            <form method="POST" action="{{ route('projects.tasks.retry', [$project, $task]) }}" class="mt-2">
                                @csrf
                                <x-lifna::button size="sm" variant="secondary" icon="lucide:rotate-ccw">Try again</x-lifna::button>
                            </form>
                        @endif
                    </div>
                </li>
            @endforeach
        </ol>
    </x-lifna::card>
</div>
