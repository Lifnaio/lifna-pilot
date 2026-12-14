@php
    use App\Services\Hosting\HostingEnvironment;
    use App\Services\Hosting\PreviewFinder;
    $environment = $preview['environment'];
@endphp
@if ($preview['state'] !== PreviewFinder::NOT_LINKED && ! $task->isTriage())
    <x-lifna::card title="Preview site" data-preview-state="{{ $preview['state'] }}">
        @if ($preview['state'] === PreviewFinder::FOUND)
            @php
                [$tone, $label] = match ($environment->status) {
                    HostingEnvironment::STATUS_ACTIVE => $environment->lastDeploySucceeded === false ? ['danger', 'Last deploy failed'] : ['success', 'Live'],
                    HostingEnvironment::STATUS_BUILDING => ['running', 'Deploying'],
                    HostingEnvironment::STATUS_PAUSED => ['warning', 'Paused'],
                    default => ['neutral', 'Not active'],
                };
            @endphp
            <div class="space-y-2 text-sm">
                <p class="flex items-center gap-2 text-slate-800"><x-lifna::status-dot :tone="$tone" /> {{ $label }} <span class="font-mono text-xs text-slate-500">{{ $environment->name }}</span></p>
                @if ($environment->url && $environment->status !== HostingEnvironment::STATUS_INACTIVE)
                    <a href="{{ $environment->url }}" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-1 break-all font-medium text-purple-700 hover:underline">
                        <iconify-icon icon="lucide:external-link"></iconify-icon> Open preview
                    </a>
                @endif
                @if ($environment->lastDeployAt)
                    <p class="text-xs text-slate-500">Deployed {{ $environment->lastDeployAt->diffForHumans() }}</p>
                @endif
                @if ($environment->passwordProtected)
                    <p class="text-xs text-slate-500">Password protected: the sign-in details are in {{ $preview['provider'] }}.</p>
                @endif
                @if ($canStartTasks)
                    <a href="{{ route('projects.tasks.deploys', [$project, $task]) }}" class="inline-flex items-center gap-1 text-xs font-medium text-purple-700 hover:underline">
                        <iconify-icon icon="lucide:scroll-text"></iconify-icon> Deploy activity and logs
                    </a>
                @endif
            </div>
        @elseif ($preview['state'] === PreviewFinder::WAITING)
            <p class="text-sm text-slate-600">The preview appears here once Pilot opens a pull request and {{ $preview['provider'] }} builds it.</p>
        @elseif ($preview['state'] === PreviewFinder::NOT_FOUND)
            <p class="text-sm text-slate-600">{{ $preview['site'] ?? $preview['provider'] }} has no environment for this pull request or branch yet. {{ $preview['provider'] }} builds one when the pull request opens, if the project is set up to build pull requests.</p>
        @elseif ($preview['state'] === PreviewFinder::NOT_CONNECTED)
            <p class="text-sm text-slate-600">{{ $preview['provider'] }} isn't connected for this team any more, so Pilot can't look up the preview.</p>
        @else
            <p class="text-sm text-slate-600">Pilot couldn't reach {{ $preview['provider'] }} just now. Reload the page to try again.</p>
        @endif
    </x-lifna::card>
@endif
