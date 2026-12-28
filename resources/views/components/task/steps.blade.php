@props(['steps', 'detail' => null, 'mono' => false])
{{-- What Pilot is doing, step by step. Each step has a label and a state: done, current or pending. The detail says what it
     is on right now, under the current step. --}}
<ol role="status" aria-live="polite">
    @foreach ($steps as $step)
        @php($state = $step['state'])
        <li class="relative flex gap-3 {{ $loop->last ? '' : 'pb-4' }}" @if ($state === 'current') aria-current="step" @endif data-building-step="{{ $state }}">
            @unless ($loop->last)
                <span class="absolute bottom-0 left-[9px] top-6 w-px {{ $state === 'done' ? 'bg-fg/40' : 'bg-line-strong' }}" aria-hidden="true"></span>
            @endunless
            <span class="mt-0.5 flex h-[1.125rem] w-[1.125rem] flex-shrink-0 items-center justify-center" aria-hidden="true">
                @if ($state === 'done')
                    <iconify-icon icon="lucide:circle-check" class="text-base text-fg-muted"></iconify-icon>
                @elseif ($state === 'current')
                    <iconify-icon icon="lucide:loader-circle" class="text-base text-accent motion-safe:animate-spin"></iconify-icon>
                @else
                    <span class="h-3.5 w-3.5 rounded-full border-[1.5px] border-line-strong"></span>
                @endif
            </span>
            <div class="min-w-0 flex-1">
                <p class="text-sm {{ $state === 'pending' ? 'text-fg-muted' : 'font-medium text-fg' }} {{ $mono ? 'font-mono text-[0.8125rem]' : '' }}">
                    <span class="sr-only">{{ ['done' => 'Done: ', 'current' => 'In progress: ', 'pending' => 'Not started: '][$state] }}</span>{{ $step['label'] }}
                </p>
                @if ($state === 'current' && filled($detail))
                    <p class="mt-0.5 break-words text-xs text-fg-muted" data-building-detail>{{ $detail }}</p>
                @endif
            </div>
        </li>
    @endforeach
</ol>
