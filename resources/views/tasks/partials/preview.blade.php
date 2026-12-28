@php
    use App\Services\Hosting\HostingEnvironment;
    use App\Services\Hosting\PreviewFinder;
    $environment = $preview['environment'];
    $pullRequestName = ($task->repository?->isGitLab() ? 'merge request !' : 'pull request #').$task->pull_request_number;
@endphp
@if ($preview['state'] !== PreviewFinder::NOT_LINKED && ! $task->isTriage())
    @php
        // One verdict, in the title row, so the folded card never says a preview is ready while it is still deploying.
        [$tone, $label] = match (true) {
            $preview['waiting_for'] !== null, $preview['state'] === PreviewFinder::WAITING => ['neutral', 'Not built yet'],
            $preview['state'] === PreviewFinder::NOT_FOUND => ['neutral', 'No preview found'],
            $preview['state'] === PreviewFinder::UNAVAILABLE => ['warning', 'Hosting not answering'],
            $preview['state'] === PreviewFinder::NOT_CONNECTED => ['warning', 'Hosting not connected'],
            $environment->status === HostingEnvironment::STATUS_BUILDING => ['accent', 'Deploying'],
            $environment->status === HostingEnvironment::STATUS_PAUSED => ['warning', 'Paused'],
            $environment->status !== HostingEnvironment::STATUS_ACTIVE => ['neutral', 'Switched off'],
            $environment->lastDeploySucceeded === false => ['danger', 'Last deploy failed'],
            blank($environment->url) => ['neutral', 'No web address'],
            default => ['success', 'Ready to open'],
        };
        $ready = $tone === 'success';
    @endphp
    <x-task.details-card title="Preview" data-preview-state="{{ $preview['state'] }}" collapsible :open="false">
        <x-slot:verdict><x-lifna::badge :tone="$tone" :pulse="$label === 'Deploying'" data-preview-verdict>{{ $label }}</x-lifna::badge></x-slot:verdict>
        <div class="px-3.5 py-3 text-sm">
        @if ($preview['state'] === PreviewFinder::FOUND)
            @php
                // A pull request environment (Upsun's pr-42) is the pull request's; a branch environment is the branch's.
                $onBranch = $task->repository && $task->branch && ($environment->name === $task->branch || ! $task->pull_request_url);
                $codeUrl = $onBranch ? $task->repository->branchUrl($task->branch) : $task->pull_request_url;
                $codeLabel = match (true) {
                    $onBranch => $task->branch,
                    $task->pull_request_number !== null => ucfirst($pullRequestName),
                    default => $environment->name,
                };
                $canOpen = $environment->url && $environment->status !== HostingEnvironment::STATUS_INACTIVE;
            @endphp
            <div class="space-y-3">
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
                @elseif (! $ready)
                    <p class="text-xs text-fg-muted" data-preview-explanation>
                        @if ($environment->status === HostingEnvironment::STATUS_BUILDING)
                            {{ $preview['provider'] }} is deploying the preview now.
                            @if (! $canOpen)
                                Reload this page in a few minutes to get the link.
                            @elseif ($environment->lastDeploySucceeded)
                                Until it finishes, the link may show the previous version.
                            @else
                                The link may not work until it finishes.
                            @endif
                        @elseif ($environment->status === HostingEnvironment::STATUS_PAUSED)
                            The preview is paused. Start it in {{ $preview['provider'] }} to use it.
                        @elseif ($environment->lastDeploySucceeded === false)
                            The preview may not have the latest change. The deploy logs say what went wrong.
                        @else
                            {{ $preview['provider'] }} says the preview is running but hasn't given it a web address.
                        @endif
                    </p>
                @endif
                @if ($canOpen)
                    <x-lifna::button :href="$environment->url" target="_blank" rel="noopener noreferrer" size="sm" :variant="$ready ? 'primary' : 'secondary'" icon="lucide:external-link">Open preview</x-lifna::button>
                @endif
                @if ($environment->passwordProtected)
                    <p class="text-xs text-fg-muted">Password protected: the sign-in details are in {{ $preview['provider'] }}.</p>
                @endif
                <dl class="grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 gap-y-2 text-xs">
                    @if ($environment->status !== HostingEnvironment::STATUS_INACTIVE)
                        <dt class="text-fg-muted">Built from</dt>
                        <dd class="min-w-0 text-fg [overflow-wrap:anywhere]">
                            @if ($codeUrl)
                                <a href="{{ $codeUrl }}" target="_blank" rel="noopener noreferrer" class="font-medium text-accent-fg hover:underline" data-preview-code-link>{{ $codeLabel }}</a>
                            @else
                                {{ $codeLabel }}
                            @endif
                        </dd>
                    @endif
                    <dt class="text-fg-muted">Hosted on</dt>
                    <dd class="flex min-w-0 items-start gap-1.5 text-fg">
                        <x-lifna::brand-logo :brand="$preview['provider']" size="xs" />
                        <span class="min-w-0 [overflow-wrap:anywhere]">{{ $preview['provider'] }}{{ $preview['site'] && $preview['site'] !== $preview['provider'] ? ' · '.$preview['site'] : '' }}</span>
                    </dd>
                    @if ($environment->lastDeployAt)
                        <dt class="text-fg-muted">Last deploy</dt>
                        <dd class="text-fg">{{ $environment->lastDeployAt->diffForHumans() }}</dd>
                    @endif
                    @if ($environment->consoleUrl || $canStartTasks)
                        <dt class="text-fg-muted">Deploy logs</dt>
                        <dd class="flex min-w-0 flex-wrap gap-x-3 gap-y-1">
                            @if ($canStartTasks)
                                {{-- Never prefetched: opening the logs is recorded on the audit trail, and hovering isn't opening. --}}
                                <a href="{{ route('projects.tasks.deploys', [$project, $task]) }}" class="font-medium text-accent-fg hover:underline" data-no-prefetch data-preview-deploys-link>View in Pilot</a>
                            @endif
                            @if ($environment->consoleUrl)
                                <a href="{{ $environment->consoleUrl }}" target="_blank" rel="noopener noreferrer" class="font-medium text-accent-fg hover:underline" data-preview-console-link>Open in {{ $preview['provider'] }}</a>
                            @endif
                        </dd>
                    @endif
                </dl>
            </div>
        @elseif ($preview['waiting_for'])
            @include('tasks.partials.preview-waiting')
        @elseif ($preview['state'] === PreviewFinder::WAITING)
            <p class="text-xs text-fg-muted">The preview appears here once Pilot opens a pull request and {{ $preview['provider'] }} builds it.</p>
        @elseif ($preview['state'] === PreviewFinder::NOT_FOUND)
            <p class="text-xs text-fg-muted">{{ $preview['site'] ?? $preview['provider'] }} has no environment for this pull request or branch yet. {{ $preview['provider'] }} builds one when the pull request opens, if its repository integration builds pull requests.</p>
        @elseif ($preview['state'] === PreviewFinder::NOT_CONNECTED)
            <p class="text-xs text-fg-muted">{{ $preview['provider'] }} isn't connected for this team any more, so Pilot can't look up the preview.</p>
        @else
            <p class="text-xs text-fg-muted">Pilot couldn't reach {{ $preview['provider'] }} just now. Reload the page to try again.</p>
        @endif
        </div>
    </x-task.details-card>
@endif
