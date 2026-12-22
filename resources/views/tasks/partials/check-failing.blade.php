@php
    $settings = app(\App\Services\Workflows\WorkflowService::class)->settingsFor($task);
    $failingRows = $repositoryRows->where('checks', \App\Models\Task::CHECKS_FAILING);
@endphp
{{-- A failing check is a decision, as designed: shown in the conversation once per repository, with what Pilot does about
     it by itself and the two things a person can do. --}}
@foreach ($failingRows as $row)
    @php
        $repository = $row['repository'];
        $name = $failingRows->count() > 1 || $repositoryRows->count() > 1 ? \Illuminate\Support\Str::afterLast($repository->full_name, '/') : null;
    @endphp
    <x-task.decision kicker="Check failing" tone="danger"
        :title="($row['failing'] ? \Illuminate\Support\Str::limit($row['failing'], 80).' '.(str_contains($row['failing'], ',') ? 'are' : 'is').' failing' : 'A check is failing').($name ? ' in '.$name : '')"
        :lead="$settings->fixFailedChecks
            ? 'Pilot tries to fix failing checks by itself, up to '.$settings->checkFixLimit.' times in a row, then stops and asks. You can also ask it now, or fix it yourself and push.'
            : 'This workflow leaves failing checks to people. Ask Pilot to fix it, or fix it yourself and push.'"
        data-check-failing="{{ $repository->id }}">
        <x-slot:actions>
            @if ($canFixAndPush)
                <form method="POST" action="{{ route('projects.tasks.messages.store', [$project, $task]) }}" data-fix-with-pilot>
                    @csrf
                    <input type="hidden" name="fix_and_push" value="1">
                    <input type="hidden" name="repository_id" value="{{ $repository->id }}">
                    <x-lifna::button icon="lucide:wrench" class="max-sm:h-10">Fix with Pilot</x-lifna::button>
                </form>
            @endif
            {{-- GitHub logs open in Pilot's log viewer for people who work on tasks; GitLab pipelines still open on GitLab. --}}
            @if (! $repository->isGitLab() && $row['url'] && auth()->user()->can('createTask', $project))
                <x-lifna::button variant="secondary" icon="lucide:scroll-text" class="max-sm:h-10" :href="route('projects.tasks.check-logs', [$project, $task, $repository->id])" data-view-logs>View logs</x-lifna::button>
            @elseif ($row['url'])
                <x-lifna::button variant="secondary" icon="lucide:scroll-text" class="max-sm:h-10" :href="$row['url'].($repository->isGitLab() ? '/pipelines' : '/checks')" target="_blank" rel="noopener noreferrer">View logs</x-lifna::button>
            @endif
        </x-slot:actions>
    </x-task.decision>
@endforeach
