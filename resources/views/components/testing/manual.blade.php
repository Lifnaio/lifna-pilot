{{-- People's own testing. Its own section with its own words, so a green automated run is never mistaken for a sign-off. --}}
@props(['runs'])
<section aria-labelledby="manual" data-manual-testing>
    <x-monitoring.heading id="manual" title="Tested by people (UAT)" note="Recorded on each task. Automated results never replace these, and never count towards them." />
    <ul class="divide-y divide-line rounded-card border border-line bg-surface shadow-surface">
        @forelse ($runs as $test)
            <li class="flex flex-wrap items-start justify-between gap-x-6 gap-y-1 px-4 py-3 text-sm">
                <div class="min-w-0"><a href="{{ route('projects.tasks.show', [$test->task->project_id, $test->task]) }}" class="font-medium text-fg underline-offset-2 hover:underline">{{ $test->task->title }}</a>
                    <p class="text-xs text-fg-muted">{{ $test->tester?->name ?? 'No tester yet' }}{{ $test->recorded_at ? ' · '.$test->recorded_at->diffForHumans() : '' }}</p></div>
                <x-monitoring.status :of="$test" :label="['requested' => 'Waiting for a tester', 'passed' => 'Passed by a person', 'failed' => 'Failed by a person'][$test->status] ?? ucfirst($test->status)" :tone="['requested' => 'pending', 'passed' => 'success', 'failed' => 'danger'][$test->status] ?? 'neutral'" />
            </li>
        @empty
            <li class="px-4 py-4 text-sm text-fg-muted">Nobody has been asked to test a task yet.</li>
        @endforelse
    </ul>
</section>
