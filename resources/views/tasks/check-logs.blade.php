{{-- Failed CI checks on one repository's pull request, each in the shared dark log viewer. The log is repository output:
     shown as text, never interpreted. --}}
<x-layouts.app :title="'CI logs · '.$task->title">
    <x-lifna::page-header title="Failing checks" :subtitle="$repository->full_name.($leg->pull_request_number ? ' · pull request #'.$leg->pull_request_number : '').($sha ? ' · '.substr($sha, 0, 7) : '')"
        :breadcrumbs="[['label' => $task->title, 'url' => route('projects.tasks.show', [$project, $task])], ['label' => 'CI logs']]">
        @if ($leg->pull_request_url)
            <x-slot:actions>
                <x-lifna::button variant="secondary" icon="lucide:external-link" :href="$leg->pull_request_url.'/checks'" target="_blank" rel="noopener noreferrer">Open on GitHub</x-lifna::button>
            </x-slot:actions>
        @endif
    </x-lifna::page-header>

    <div class="space-y-6" data-check-logs>
        @if ($error)
            <x-lifna::alert tone="warning" :title="$error" />
        @elseif ($checks === [])
            <x-lifna::card padding="p-0">
                <x-lifna::empty-state icon="lucide:circle-check" title="No failing checks" description="Nothing has failed on the latest commit of this pull request." />
            </x-lifna::card>
        @else
            @foreach ($checks as $check)
                <section aria-labelledby="check-{{ $loop->index }}" class="space-y-2" data-check-log="{{ $check['name'] }}">
                    <h2 id="check-{{ $loop->index }}" class="text-sm font-semibold text-fg">{{ $check['name'] }}@if ($check['title'] !== '')<span class="font-normal text-fg-muted"> · {{ $check['title'] }}</span>@endif</h2>
                    @if ($check['summary'] !== '')
                        <p class="whitespace-pre-line break-words text-sm text-fg-muted">{{ \Illuminate\Support\Str::limit($check['summary'], 1500) }}</p>
                    @endif
                    <x-lifna::log-viewer :log="$check['log']" :source="$check['name']" empty-message="GitHub kept no log for this check. Open it on GitHub for details." />
                </section>
            @endforeach
        @endif
    </div>
</x-layouts.app>
