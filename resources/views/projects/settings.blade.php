<x-settings-page current="defaults" title="Repository defaults" subtitle="Every repository follows these unless its own settings say otherwise. Changing a default changes every repository that follows it.">
    @php
        $ownWorkflow = $repositories->filter(fn ($repository) => $repository->workflow_id !== null);
        $workflowName = $defaultWorkflow?->name ?? 'Standard development';
    @endphp
    {{-- One line per area, so the page reads at a glance; each opens where it is changed, and opens by itself after a refused save. --}}
    <div class="overflow-hidden rounded-card border border-line bg-surface shadow-surface divide-y divide-line" data-repository-defaults>
        <x-lifna::disclosure id="workflow" :level="2" :framed="false" title="Workflow" :summary="$workflowName.' for every repository'.($ownWorkflow->isNotEmpty() ? ' · '.$ownWorkflow->count().' with their own' : '')" data-default-workflow>
            <div class="space-y-3 bg-canvas/60 px-4 py-4 text-sm sm:px-5">
                <p class="text-fg-muted">New tasks use the team's default workflow unless their repository has its own.</p>
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <p class="text-fg">{{ $workflowName }} <span class="text-fg-muted">· team default</span></p>
                    <x-lifna::button size="sm" variant="secondary" :href="route('settings.workflows')">Change in Workflows</x-lifna::button>
                </div>
                @if ($ownWorkflow->isNotEmpty())
                    <p class="text-xs text-fg-muted">Own workflow: {{ $ownWorkflow->map(fn ($repository) => $repository->shortName().' ('.$repository->workflow->name.')')->join(', ') }}</p>
                @endif
            </div>
        </x-lifna::disclosure>

        @include('projects.partials.settings.jira')

        @if ($repositories->isEmpty())
            <div class="px-4 py-4 sm:px-5" id="tickets">
                <h2 class="text-sm font-semibold text-fg">No repositories yet</h2>
                <p class="mt-1 text-sm text-fg-muted">Add a repository to choose which issues to pick up, link preview sites and let the agent search error logs.</p>
                <x-lifna::button icon="lucide:plus" class="mt-4" :href="route('projects.repositories.create', $project)">Add repository</x-lifna::button>
            </div>
        @else
            @include('projects.partials.settings.tickets')
            @include('projects.partials.settings.hosting')
            @include('projects.partials.settings.logs')
            @include('projects.partials.settings.repositories')
        @endif
    </div>
</x-settings-page>
