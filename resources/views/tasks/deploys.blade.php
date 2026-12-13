@php
    use App\Services\Hosting\HostingDeployment;
    $environment = $preview['environment'];
@endphp
<x-layouts.app :title="'Deploy activity · '.$task->title">
    <x-lifna::page-header title="Deploy activity" :subtitle="$environment ? $preview['provider'].' · '.$environment->name : $task->title" icon="lucide:rocket"
        :breadcrumbs="[['label' => 'Projects', 'url' => route('projects.index')], ['label' => $project->name, 'url' => route('projects.show', $project)], ['label' => $task->title, 'url' => route('projects.tasks.show', [$project, $task])], ['label' => 'Deploy activity']]" />

    <div class="max-w-4xl space-y-4">
        @if ($deployments === null)
            <x-lifna::card>
                <p class="text-sm text-slate-600">
                    @if ($unavailable)
                        Pilot couldn't reach {{ $preview['provider'] }} just now. Reload the page to try again.
                    @else
                        There's no preview environment for this task yet, so there's no deploy activity to show.
                    @endif
                </p>
            </x-lifna::card>
        @elseif ($deployments === [])
            <x-lifna::card>
                <p class="text-sm text-slate-600">{{ $preview['provider'] }} has no deploys for {{ $environment->name }} yet.</p>
            </x-lifna::card>
        @else
            <p class="text-sm text-slate-500">The last {{ count($deployments) }} deploys, newest first. These are build and deploy logs; application and PHP logs aren't available through {{ $preview['provider'] }}'s API.</p>
            @foreach ($deployments as $deployment)
                @php
                    [$tone, $label] = match ($deployment->state) {
                        HostingDeployment::STATE_SUCCEEDED => ['success', 'Succeeded'],
                        HostingDeployment::STATE_FAILED => ['danger', 'Failed'],
                        HostingDeployment::STATE_RUNNING => ['purple', 'Running'],
                        HostingDeployment::STATE_CANCELLED => ['neutral', 'Cancelled'],
                        default => ['warning', 'Waiting'],
                    };
                @endphp
                <x-lifna::card>
                    <div class="flex flex-wrap items-center gap-3 text-sm">
                        <x-lifna::badge :tone="$tone">{{ $label }}</x-lifna::badge>
                        <span class="min-w-0 flex-1 text-slate-800">{{ $deployment->summary }}</span>
                        @if ($deployment->startedAt)
                            <span class="text-xs text-slate-500" title="{{ $deployment->startedAt->toDayDateTimeString() }}">{{ $deployment->startedAt->diffForHumans() }}</span>
                        @endif
                    </div>
                    @if ($deployment->log)
                        <details class="mt-3" @if ($loop->first && $deployment->state === HostingDeployment::STATE_FAILED) open @endif>
                            <summary class="cursor-pointer text-xs font-medium text-purple-700">Show log</summary>
                            @if ($deployment->logTruncated)
                                <p class="mt-2 text-xs text-slate-500">Showing the end of the log.</p>
                            @endif
                            <pre class="mt-2 max-h-96 overflow-auto rounded-lg bg-slate-900 p-3 text-xs leading-relaxed text-slate-100">{{ $deployment->log }}</pre>
                        </details>
                    @endif
                </x-lifna::card>
            @endforeach
        @endif
    </div>
</x-layouts.app>
