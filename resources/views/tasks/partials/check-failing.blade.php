@php
    $settings = app(\App\Services\Workflows\WorkflowService::class)->settingsFor($task);
    $failingRows = $repositoryRows->where('checks', \App\Models\Task::CHECKS_FAILING);
    $canStart = auth()->user()->can('createTask', $project);
@endphp
{{-- A failing check is a decision, as designed: shown in the conversation once per repository, with what Pilot does about
     it by itself and what a person can do. --}}
@foreach ($failingRows as $row)
    @php
        $repository = $row['repository'];
        $name = $failingRows->count() > 1 || $repositoryRows->count() > 1 ? \Illuminate\Support\Str::afterLast($repository->full_name, '/') : null;
        $many = $row['failing'] && str_contains($row['failing'], ',');
        // Checks are only ever ignored on GitHub, where Pilot can read which ones failed.
        $canIgnore = $canApprove && ! $repository->isGitLab() && $row['sha'];
        $panel = 'ignore-'.$repository->id;
    @endphp
    <x-task.decision kicker="Check failing" tone="danger"
        :title="($row['failing'] ? \Illuminate\Support\Str::limit($row['failing'], 80).' '.($many ? 'are' : 'is').' failing' : 'A check is failing').($name ? ' in '.$name : '')"
        :lead="match (true) {
            $row['before'] !== null => $row['before']['by_name'].' ignored this on an earlier commit, so Pilot leaves it to people. Ignore it for the new commit too, or ask Pilot to fix it.',
            $settings->fixFailedChecks => 'Pilot tries to fix failing checks by itself, up to '.$settings->checkFixLimit.' times in a row, then stops and asks. You can also ask it now, or fix it yourself and push.',
            default => 'This workflow leaves failing checks to people. Ask Pilot to fix it, or fix it yourself and push.',
        }"
        :id="$loop->first ? 'check-failing' : null" data-check-failing="{{ $repository->id }}">
        <x-slot:actions>
            <div class="flex flex-wrap items-center gap-2" data-plan-buttons>
                @if ($canFixAndPush)
                    <form method="POST" action="{{ route('projects.tasks.messages.store', [$project, $task]) }}" data-fix-with-pilot>
                        @csrf
                        <input type="hidden" name="fix_and_push" value="1">
                        <input type="hidden" name="repository_id" value="{{ $repository->id }}">
                        <x-lifna::button icon="lucide:wrench" class="max-sm:h-10">Fix with Pilot</x-lifna::button>
                    </form>
                @endif
                @include('tasks.partials.check-follow-up', ['variant' => 'secondary', 'size' => 'md'])
                @if ($canIgnore)
                    <x-lifna::button type="button" variant="secondary" icon="lucide:bell-off" class="max-sm:h-10" data-plan-mode="{{ $panel }}" aria-expanded="false" aria-controls="{{ $panel }}">Ignore</x-lifna::button>
                @endif
                {{-- GitHub logs open in Pilot's log viewer for people who work on tasks; GitLab pipelines still open on GitLab. --}}
                @if (! $repository->isGitLab() && $row['url'] && $canStart)
                    <x-lifna::button variant="ghost" icon="lucide:scroll-text" class="max-sm:h-10" :href="route('projects.tasks.check-logs', [$project, $task, $repository->id])" data-view-logs>View logs</x-lifna::button>
                @elseif ($row['url'])
                    <x-lifna::button variant="ghost" icon="lucide:scroll-text" class="max-sm:h-10" :href="$row['url'].($repository->isGitLab() ? '/pipelines' : '/checks')" target="_blank" rel="noopener noreferrer">View logs</x-lifna::button>
                @endif
            </div>
            @if ($canIgnore)
                <form id="{{ $panel }}" method="POST" action="{{ route('projects.tasks.checks.ignore', [$project, $task, $repository->id]) }}" class="w-full" hidden data-plan-panel="{{ $panel }}" data-ignore-checks>
                    @csrf
                    <input type="hidden" name="sha" value="{{ $row['sha'] }}">
                    <label for="{{ $panel }}-reason" class="text-sm font-medium text-fg">Why can {{ $many ? 'these checks' : 'this check' }} be ignored?</label>
                    <x-lifna::textarea id="{{ $panel }}-reason" name="reason" rows="2" required maxlength="500" class="mt-1.5" aria-describedby="{{ $panel }}-hint">{{ $row['before']['reason'] ?? '' }}</x-lifna::textarea>
                    <p id="{{ $panel }}-hint" class="mt-1.5 text-xs text-fg-muted">The task can then be reviewed and tested, and your name and reason are kept. It covers only the latest commit. GitHub still shows the failure, and its own rules may still stop the merge.</p>
                    <div class="mt-2 flex flex-wrap gap-2">
                        <x-lifna::button icon="lucide:bell-off" class="max-sm:h-10">Ignore {{ $many ? 'these checks' : 'this check' }}</x-lifna::button>
                        <x-lifna::button type="button" variant="ghost" class="max-sm:h-10" data-plan-mode="">Cancel</x-lifna::button>
                    </div>
                </form>
            @endif
        </x-slot:actions>
    </x-task.decision>
@endforeach
