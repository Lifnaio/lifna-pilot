<x-settings-page current="defaults" title="Repository defaults" subtitle="Every repository follows these unless its own settings say otherwise. Changing a default changes every repository that follows it.">
    <div>
        <div class="min-w-0 space-y-10">
            <section id="workflow" class="scroll-mt-6" data-default-workflow>
                <x-lifna::card :level="2" title="Workflow" subtitle="New tasks use the team's default workflow unless their repository has its own.">
                    <div class="flex flex-wrap items-center justify-between gap-3 text-sm">
                        <p class="text-fg">{{ $defaultWorkflow?->name ?? 'Standard development' }} <span class="text-fg-muted">· team default</span></p>
                        <x-lifna::button size="sm" variant="secondary" :href="route('settings.workflows')">Change in Workflows</x-lifna::button>
                    </div>
                    @php
                        $ownWorkflow = $repositories->filter(fn ($repository) => $repository->workflow_id !== null);
                    @endphp
                    @if ($ownWorkflow->isNotEmpty())
                        <p class="mt-3 text-xs text-fg-muted">Own workflow: {{ $ownWorkflow->map(fn ($repository) => $repository->shortName().' ('.$repository->workflow->name.')')->join(', ') }}</p>
                    @endif
                </x-lifna::card>
            </section>

            @include('projects.partials.settings.jira')

            @if ($repositories->isEmpty())
                <x-lifna::card :level="2" title="No repositories yet" id="tickets">
                    <p class="text-sm text-fg-muted">Add a repository to choose which issues to pick up, link preview sites and let the agent search error logs.</p>
                    <x-lifna::button icon="lucide:plus" class="mt-4" :href="route('projects.repositories.create', $project)">Add repository</x-lifna::button>
                </x-lifna::card>
            @else
                @include('projects.partials.settings.tickets')
                @include('projects.partials.settings.hosting')
                @include('projects.partials.settings.logs')
                @include('projects.partials.settings.repositories')
            @endif

        </div>
    </div>
</x-settings-page>
