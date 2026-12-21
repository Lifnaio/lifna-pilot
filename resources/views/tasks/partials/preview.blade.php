@php
    use App\Services\Hosting\HostingEnvironment;
    use App\Services\Hosting\PreviewFinder;
    $environment = $preview['environment'];
    $pullRequestName = ($task->repository?->isGitLab() ? 'merge request !' : 'pull request #').$task->pull_request_number;
@endphp
@if ($preview['state'] !== PreviewFinder::NOT_LINKED && ! $task->isTriage())
    <x-task.details-card title="Preview" data-preview-state="{{ $preview['state'] }}" collapsible :open="false"
        :summary="match ($preview['state']) { PreviewFinder::FOUND => 'Ready to open', PreviewFinder::WAITING => 'Not deployed yet', PreviewFinder::NOT_FOUND => 'No preview found', PreviewFinder::UNAVAILABLE => 'Hosting not answering', PreviewFinder::NOT_CONNECTED => 'Hosting not connected', default => null }">
        <div class="px-3.5 py-2.5 text-sm">
        <p class="mb-2 flex items-center gap-1.5 text-xs text-fg-muted">
            @if (($preview['provider_key'] ?? null) === 'lifna')
                <x-lifna-brand::product-icon product="cloud" :size="14" aria-hidden="true" data-brand-logo="lifna-cloud" />
            @elseif ($preview['provider'])
                <x-lifna::brand-logo :brand="$preview['provider']" size="xs" />
            @endif
            <span>{{ $preview['site'] && $preview['site'] !== $preview['provider'] ? 'On '.$preview['provider'].' · '.$preview['site'] : 'On '.$preview['provider'] }}</span>
        </p>
        @if ($preview['state'] === PreviewFinder::FOUND)
            @php
                [$tone, $label] = $preview['waiting_for'] ? ['neutral', 'Not built yet'] : match ($environment->status) {
                    HostingEnvironment::STATUS_ACTIVE => $environment->lastDeploySucceeded === false ? ['danger', 'Last deploy failed'] : ['success', 'Live'],
                    HostingEnvironment::STATUS_BUILDING => ['running', 'Deploying'],
                    HostingEnvironment::STATUS_PAUSED => ['warning', 'Paused'],
                    default => ['neutral', 'Not active'],
                };
                // A pull request environment (Upsun's pr-42) is the pull request's; a branch environment is the branch's.
                $codeUrl = $task->repository && $task->branch && $environment->name === $task->branch
                    ? $task->repository->branchUrl($task->branch)
                    : ($task->pull_request_url ?: ($task->repository && $task->branch ? $task->repository->branchUrl($task->branch) : null));
                $codeIcon = $codeUrl && $codeUrl === $task->pull_request_url ? 'lucide:git-pull-request' : 'lucide:git-branch';
            @endphp
            <div class="space-y-2 text-sm">
                <p class="flex items-center gap-2 text-fg"><x-lifna::status-dot :tone="$tone" /> {{ $label }}</p>
                @if ($codeUrl)
                    <a href="{{ $codeUrl }}" target="_blank" rel="noopener noreferrer" class="flex items-start gap-1 break-all font-mono text-xs text-accent-fg hover:underline" data-preview-code-link>
                        <iconify-icon icon="{{ $codeIcon }}" class="mt-0.5 shrink-0"></iconify-icon> {{ $environment->name }}
                    </a>
                @else
                    <p class="flex items-start gap-1 break-all font-mono text-xs text-fg-muted"><iconify-icon icon="lucide:git-branch" class="mt-0.5 shrink-0"></iconify-icon> {{ $environment->name }}</p>
                @endif
                @if ($preview['waiting_for'])
                    @include('tasks.partials.preview-waiting')
                @elseif ($environment->status === HostingEnvironment::STATUS_INACTIVE)
                    <p class="text-xs text-fg-muted" data-preview-inactive>{{ $preview['provider'] }} has this environment but it's switched off, so there's no site to open.
                        @if ($environment->consoleUrl)
                            <a href="{{ $environment->consoleUrl }}" target="_blank" rel="noopener noreferrer" class="font-medium text-accent-fg hover:underline">Activate it in {{ $preview['provider'] }}</a> to build it.
                        @else
                            Activate it in {{ $preview['provider'] }} to build it.
                        @endif
                    </p>
                @endif
                @if ($environment->url && $environment->status !== HostingEnvironment::STATUS_INACTIVE)
                    <a href="{{ $environment->url }}" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-1 break-all font-medium text-accent-fg hover:underline">
                        <iconify-icon icon="lucide:external-link"></iconify-icon> Open preview
                    </a>
                @endif
                @if ($environment->lastDeployAt)
                    <p class="text-xs text-fg-muted">Deployed {{ $environment->lastDeployAt->diffForHumans() }}</p>
                @endif
                @if ($environment->passwordProtected)
                    <p class="text-xs text-fg-muted">Password protected: the sign-in details are in {{ $preview['provider'] }}.</p>
                @endif
                @if ($environment->consoleUrl)
                    <a href="{{ $environment->consoleUrl }}" target="_blank" rel="noopener noreferrer" class="flex items-center gap-1 text-xs font-medium text-accent-fg hover:underline" data-preview-console-link>
                        <iconify-icon icon="lucide:scroll-text"></iconify-icon> Deploy logs in {{ $preview['provider'] }}
                    </a>
                @endif
                @if ($canStartTasks)
                    <a href="{{ route('projects.tasks.deploys', [$project, $task]) }}" class="flex items-center gap-1 text-xs font-medium text-accent-fg hover:underline">
                        <iconify-icon icon="lucide:history"></iconify-icon> {{ $environment->consoleUrl ? 'Recent deploys in Pilot' : 'Deploy activity and logs' }}
                    </a>
                @endif
            </div>
        @elseif ($preview['waiting_for'])
            @include('tasks.partials.preview-waiting')
        @elseif ($preview['state'] === PreviewFinder::WAITING)
            <p class="text-xs text-fg-muted">The preview appears here once Pilot opens a pull request and {{ $preview['provider'] }} builds it.</p>
        @elseif ($preview['state'] === PreviewFinder::NOT_FOUND)
            <p class="text-xs text-fg-muted">{{ $preview['site'] ?? $preview['provider'] }} has no environment for this pull request or branch yet. {{ $preview['provider'] }} builds one when the pull request opens, if the group is set up to build pull requests.</p>
        @elseif ($preview['state'] === PreviewFinder::NOT_CONNECTED)
            <p class="text-xs text-fg-muted">{{ $preview['provider'] }} isn't connected for this team any more, so Pilot can't look up the preview.</p>
        @else
            <p class="text-xs text-fg-muted">Pilot couldn't reach {{ $preview['provider'] }} just now. Reload the page to try again.</p>
        @endif
        </div>
    </x-task.details-card>
@endif
