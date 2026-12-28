@if ($result = $line['result'] ?? null)
{{-- A test result decides what happens to the task, so it gets a card rather than a quiet line. --}}
<section class="rounded-card border border-line bg-surface px-4 py-3.5 shadow-surface" aria-label="{{ $result['passed'] ? 'Testing passed' : 'Testing failed' }}" data-activity-line data-test-result="{{ $result['passed'] ? 'passed' : 'failed' }}">
    <p><x-lifna::badge :tone="$result['passed'] ? 'success' : 'danger'" :icon="$result['passed'] ? 'lucide:check' : 'lucide:x'">{{ $result['passed'] ? 'Testing passed' : 'Testing failed' }}</x-lifna::badge></p>
    <p class="mt-2 text-sm text-fg">{{ $line['text'] }} <span class="text-xs text-fg-muted">· {{ $line['at']->diffForHumans() }}</span></p>
    @if ($result['steps'])
        <div class="mt-2 text-sm" data-steps-done><p class="text-xs text-fg-muted">Steps done ({{ count($result['steps']) }} of {{ $result['stepCount'] }})</p>
            <ol class="mt-0.5 space-y-0.5">
                @foreach ($result['steps'] as $number => $step)
                    <li class="flex gap-1.5 text-fg"><iconify-icon icon="lucide:check" class="mt-1 flex-shrink-0 text-xs text-success-fg" aria-hidden="true"></iconify-icon><span class="min-w-0 break-words">{{ $number }}. {{ $step }}</span></li>
                @endforeach
            </ol>
        </div>
    @endif
    @if ($result['note'])
        <div class="mt-2 text-sm"><p class="text-xs text-fg-muted">Tester's note</p><div class="whitespace-pre-line break-words text-fg">{{ $result['note'] }}</div></div>
    @endif
    @if ($result['next'])
        <p class="mt-2 text-sm text-fg-muted" data-test-next>{{ $result['next'] }}</p>
    @endif
</section>
@else
{{-- A hand-over between people (TaskActivity), as one quiet line in the conversation. --}}
<p class="flex min-h-10 items-center gap-2.5 py-1 text-sm text-fg-muted" data-activity-line>
    <span class="flex h-5 w-5 flex-shrink-0 items-center justify-center" aria-hidden="true"><iconify-icon icon="lucide:corner-down-right" class="text-sm"></iconify-icon></span>
    <span class="min-w-0">{{ $line['text'] }} <span class="text-xs">· {{ $line['at']->diffForHumans() }}</span></span>
</p>
@endif
