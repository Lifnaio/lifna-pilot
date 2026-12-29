<x-repository-workspace :repository="$repository" :project="$project" tab="overview" :tasks="$items->count()">
    @if ($disconnected)
        <x-lifna::alert tone="warning" class="mb-6" title="Pilot can't read this repository">
            The GitLab token that linked it was removed. Remove the repository under Settings and add it again with your own token.
        </x-lifna::alert>
    @endif
    <div class="grid items-start gap-x-6 gap-y-8 lg:grid-cols-[minmax(0,1fr)_20rem]">
        <div class="min-w-0 space-y-8">
            <section aria-labelledby="overview-health">
                <div class="mb-2 flex items-baseline justify-between gap-3">
                    <h2 id="overview-health" class="text-sm font-semibold text-fg">Health</h2>
                    <a href="{{ route('projects.repositories.health', [$project, $repository]) }}" class="text-sm font-medium text-accent-fg hover:text-fg">Open health</a>
                </div>
                <ul class="divide-y divide-line rounded-card border border-line bg-surface shadow-surface" data-repository-status>
                    @foreach ($status as $key => $check)
                        <li class="flex items-center gap-3 px-4 py-3" data-status="{{ $key }}">
                            <div class="min-w-0 flex-1">
                                <p class="text-sm font-medium text-fg">{{ $check['name'] }}</p>
                                <p class="mt-0.5 text-xs text-fg-muted [overflow-wrap:anywhere]">{{ $check['detail'] }}</p>
                            </div>
                            <x-lifna::badge :tone="$check['tone']">{{ $check['state'] }}</x-lifna::badge>
                        </li>
                    @endforeach
                </ul>
            </section>

            <section aria-labelledby="overview-tasks">
                <div class="mb-2 flex items-baseline justify-between gap-3">
                    <h2 id="overview-tasks" class="text-sm font-semibold text-fg">Open tasks <span class="ml-1 font-mono text-xs font-normal text-fg-muted">{{ $items->count() }}</span></h2>
                    @if ($items->count() > 5)
                        <a href="{{ route('projects.repositories.tasks', [$project, $repository]) }}" class="text-sm font-medium text-accent-fg hover:text-fg">See all {{ $items->count() }}</a>
                    @endif
                </div>
                @if ($items->isEmpty())
                    <p class="rounded-card border border-line bg-surface px-4 py-3 text-sm text-fg-muted shadow-surface">No open tasks on this repository.</p>
                @else
                    @include('projects.repositories.partials.task-rows', ['items' => $items->take(5)])
                @endif
            </section>
        </div>

        <section aria-labelledby="overview-setup">
            <div class="mb-2 flex items-baseline justify-between gap-3">
                <h2 id="overview-setup" class="text-sm font-semibold text-fg">Set up</h2>
                @can('update', $project)
                    <a href="{{ route('projects.repositories.settings', [$project, $repository]) }}" class="text-sm font-medium text-accent-fg hover:text-fg">Settings</a>
                @endcan
            </div>
            <dl class="divide-y divide-line rounded-card border border-line bg-surface shadow-surface" data-repository-setup>
                @foreach ([$own['base_branch'], $own['workflow_id'], ...array_values($shared), ['label' => 'Visibility', 'value' => $repository->private ? 'Private' : 'Public', 'source' => $repository->providerName()]] as $fact)
                    <div class="flex items-baseline justify-between gap-4 px-4 py-2.5 text-sm">
                        <dt class="flex-shrink-0 text-fg-muted">{{ $fact['label'] }}</dt>
                        <dd class="min-w-0 text-right">
                            <span @class(['[overflow-wrap:anywhere]', 'font-mono text-xs' => $fact['mono'] ?? false, 'text-fg' => $fact['value'] !== null, 'text-fg-muted' => $fact['value'] === null])>{{ $fact['value'] ?? 'Not configured' }}</span>
                            @if ($fact['source'])<span class="block text-xs text-fg-muted">{{ $fact['source'] }}</span>@endif
                        </dd>
                    </div>
                @endforeach
            </dl>
        </section>
    </div>
</x-repository-workspace>
