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
    $steps = array_map(fn ($step, $n) => $step + ['state' => ($step['done'] ?? $n < $current) ? 'done' : ($n === $current ? 'current' : 'pending')], $steps, array_keys($steps));
@endphp
<section aria-labelledby="building-{{ $message->id }}" class="rounded-card border border-line bg-surface p-4" data-building>
    <h2 id="building-{{ $message->id }}" class="mb-3 text-sm font-semibold text-fg">{{ $rest ? 'Building the rest of plan v'.$plan->version : ($plan ? 'Implementing plan v'.$plan->version : 'Implementing the plan') }}</h2>
    <x-task.steps :detail="$detail" :mono="$legs->count() > 1 && count($steps) > 2" :steps="$steps" />
</section>
