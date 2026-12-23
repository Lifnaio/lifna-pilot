{{-- What Pilot is doing while it writes a change, as the approved design's live checklist. The steps are only the ones Pilot
     can report truthfully: each repository in turn on a multi-repository task (done once its part of this plan is written),
     each part of a plan built in parts, otherwise writing then the pull request. The current step shows the file being written when the writer reports it. --}}
@php
    $plan = $task->latestPlan();
    $legs = $task->legs();
    $detail = filled($message->body) && $message->body !== 'Opening the pull request' ? $message->body : null;
    $rest = $plan && collect($plan->build['repositories'] ?? [])->contains('rest', true);
    $prStep = $task->hasOpenPullRequest() ? 'Add it to the pull request' : 'Open a draft pull request';

    if ($legs->count() > 1) {
        $steps = $legs->map(fn ($leg) => ['label' => $leg->repository?->full_name ?? 'Repository', 'done' => $plan && $leg->leg?->implemented_plan_id === $plan->id])->all();
        $current = collect($steps)->search(fn ($step) => ! $step['done']);
        $current = $current === false ? count($steps) : $current;
    } elseif ($plan && ! $rest && ($parts = \App\Services\Tasks\PlanSections::parts($plan->body)) !== []) {
        $current = $plan->buildIn((int) $task->project_repository_id)['parts'];
        $steps = array_map(fn ($part) => ['label' => $part['title']], $parts);
    } else {
        $steps = [['label' => 'Write the change'], ['label' => $prStep]];
        $current = $message->body === 'Opening the pull request' ? 1 : 0;
    }
@endphp
<section aria-labelledby="building-{{ $message->id }}" class="rounded-card border border-line bg-surface p-4" data-building>
    <h2 id="building-{{ $message->id }}" class="mb-3 text-sm font-semibold text-fg">{{ $rest ? 'Building the rest of plan v'.$plan->version : ($plan ? 'Implementing plan v'.$plan->version : 'Implementing the plan') }}</h2>
    <ol role="status" aria-live="polite">
        @foreach ($steps as $n => $step)
            @php($state = ($step['done'] ?? $n < $current) ? 'done' : ($n === $current ? 'current' : 'pending'))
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
                    <p class="text-sm {{ $state === 'pending' ? 'text-fg-muted' : 'font-medium text-fg' }} {{ $legs->count() > 1 && count($steps) > 2 ? 'font-mono text-[0.8125rem]' : '' }}">
                        <span class="sr-only">{{ ['done' => 'Done: ', 'current' => 'In progress: ', 'pending' => 'Not started: '][$state] }}</span>{{ $step['label'] }}
                    </p>
                    @if ($state === 'current' && $detail)
                        <p class="mt-0.5 break-words text-xs text-fg-muted" data-building-detail>{{ $detail }}</p>
                    @endif
                </div>
            </li>
        @endforeach
    </ol>
</section>
