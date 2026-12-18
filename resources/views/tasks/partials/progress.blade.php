<div id="task-progress">
    <x-lifna::card title="Progress">
        <x-slot:actions>
            @if (\App\Services\Tasks\TaskProgress::isWaiting($steps))
                <x-lifna::badge tone="warning">Waiting on you</x-lifna::badge>
            @elseif ($ticketHolder)
                <span title="{{ $task->external_id }} is assigned to {{ $ticketHolder }} in Jira, so nothing is needed from you for now" data-ticket-holder>
                    <x-lifna::badge tone="info"><iconify-icon icon="lucide:user-round" class="-ml-0.5 mr-1 align-[-0.125em]" aria-hidden="true"></iconify-icon>With {{ $ticketHolder }}</x-lifna::badge>
                </span>
            @else
                <x-lifna::badge :tone="$task->statusTone()">{{ $task->statusLabel() }}</x-lifna::badge>
            @endif
        </x-slot:actions>
        <ol class="-my-1">
            @foreach ($steps as $step)
                @php($state = $step['state'])
                <li class="relative flex gap-3 pb-4 last:pb-0">
                    @unless ($loop->last)
                        <span @class(['absolute left-[0.6875rem] top-6 -bottom-0 w-px', 'bg-purple-300' => $state === 'done', 'bg-slate-200' => $state !== 'done']) aria-hidden="true"></span>
                    @endunless
                    <span @class([
                        'relative z-10 flex h-6 w-6 flex-shrink-0 items-center justify-center rounded-full text-xs',
                        'bg-purple-700 text-white' => $state === 'done',
                        'bg-white text-purple-700 ring-2 ring-purple-700' => $state === 'current',
                        'bg-amber-50 text-amber-600 ring-2 ring-amber-500' => $state === 'waiting',
                        'bg-red-600 text-white' => $state === 'failed',
                        'bg-white text-slate-300 ring-1 ring-slate-300' => $state === 'upcoming',
                    ])>
                        @if ($state === 'done')
                            <iconify-icon icon="lucide:check"></iconify-icon>
                        @elseif ($state === 'failed')
                            <iconify-icon icon="lucide:x"></iconify-icon>
                        @elseif ($state === 'waiting')
                            <iconify-icon icon="{{ $step['key'] === 'pull_request' ? 'lucide:git-merge' : 'lucide:message-circle-question' }}"></iconify-icon>
                        @elseif ($state === 'current')
                            <span class="h-2 w-2 rounded-full bg-purple-700 {{ in_array($step['key'], ['build', 'planning'], true) && $pending ? 'animate-pulse' : '' }}"></span>
                        @else
                            <span class="h-1.5 w-1.5 rounded-full bg-slate-300"></span>
                        @endif
                    </span>
                    <div class="min-w-0 flex-1 pt-0.5">
                        <p @class(['text-sm font-medium', 'text-slate-900' => in_array($state, ['done', 'current'], true), 'text-amber-700' => $state === 'waiting', 'text-red-700' => $state === 'failed', 'text-slate-400' => $state === 'upcoming'])>
                            @if ($step['key'] === 'pull_request' && $task->pull_request_url)
                                <a href="{{ $task->pull_request_url }}" target="_blank" rel="noopener" class="hover:text-purple-700 hover:underline">{{ $step['label'] }}</a>
                            @else
                                {{ $step['label'] }}
                            @endif
                        </p>
                        @if ($step['detail'])
                            <p @class(['text-xs break-words', 'text-slate-500' => $state !== 'failed', 'text-red-700' => $state === 'failed'])>{{ $step['detail'] }}</p>
                        @endif
                        @if ($step['at'])
                            <p class="text-xs text-slate-400" title="{{ $step['at']->toDayDateTimeString() }}">{{ $step['at']->diffForHumans() }}</p>
                        @endif
                        @if ($state === 'waiting' && $openQuestions && $canChat)
                            <a href="#questions" class="mt-2 inline-flex items-center gap-1 text-xs font-medium text-amber-700 hover:text-amber-800">Answer {{ count($openQuestions->questions) === 1 ? 'the question' : 'the questions' }} <iconify-icon icon="lucide:arrow-down"></iconify-icon></a>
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
