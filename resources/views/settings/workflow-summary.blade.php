@php($version = $workflow->latestVersion->version)
<x-layouts.app :title="$workflow->name.' workflow'" width="max-w-5xl" settings="workflows">
    <x-lifna::page-header :title="$workflow->name" icon="lucide:workflow"
        :breadcrumbs="[['label' => 'Workflows', 'url' => route('settings.workflows')], ['label' => $workflow->name]]">
        <x-slot:subtitle>
            <span class="flex flex-wrap items-center gap-2">
                @if ($workflow->is_default)
                    <x-lifna::badge>Team default</x-lifna::badge>
                @endif
                <span>Version {{ $version }} is in use</span>
            </span>
        </x-slot:subtitle>
        @if ($canManage)
            <x-slot:actions>
                <x-lifna::button :href="route('settings.workflows.edit', $workflow)" icon="lucide:pencil" class="max-sm:h-11">Edit workflow</x-lifna::button>
            </x-slot:actions>
        @endif
    </x-lifna::page-header>

    <div class="space-y-6" data-workflow-summary>
        @if ($workflow->draft_settings !== null)
            <x-lifna::alert tone="info" title="A draft is waiting to be published" :live="false" data-workflow-state="draft">
                Saved{{ $workflow->draftAuthor ? ' by '.$workflow->draftAuthor->name : '' }}. This page shows version {{ $version }}, which tasks use until the draft is published.
                @if ($canManage)
                    <x-slot:actions>
                        <x-lifna::button size="sm" variant="secondary" :href="route('settings.workflows.edit', $workflow).'#step-check'" class="max-sm:h-11">Open the draft</x-lifna::button>
                    </x-slot:actions>
                @endif
            </x-lifna::alert>
        @endif
        @if ($problems)
            <x-lifna::alert tone="warning" title="Some Jira moves can't happen" :live="false" data-workflow-problems>
                <ul class="list-disc space-y-1 pl-5">
                    @foreach ($problems as $problem)
                        <li>{{ $problem }}</li>
                    @endforeach
                </ul>
            </x-lifna::alert>
        @endif

        <section aria-labelledby="glance-heading">
            <h2 id="glance-heading" class="text-sm font-semibold text-fg">Stages and rules</h2>
            <dl class="mt-2 divide-y divide-line rounded-card border border-line bg-surface shadow-surface" data-workflow-glance>
                @foreach ($glance as $rule)
                    <div class="grid grid-cols-[minmax(0,1fr)_auto] gap-x-4 px-4 py-3 sm:grid-cols-[11rem_minmax(0,1fr)_auto] sm:px-5">
                        <dt class="flex items-center gap-2 text-sm font-medium text-fg"><iconify-icon icon="{{ $rule['icon'] }}" class="text-base text-fg-muted" aria-hidden="true"></iconify-icon>{{ $rule['title'] }}</dt>
                        <dd class="text-sm text-fg-muted max-sm:order-last max-sm:col-span-2 max-sm:mt-1">{{ $rule['text'] }}</dd>
                        @if ($canManage && $rule['step'])
                            <dd class="-my-1.5"><a href="{{ route('settings.workflows.edit', $workflow) }}#step-{{ $rule['step'] }}" class="inline-flex min-h-8 items-center text-sm font-medium text-fg underline underline-offset-4 hover:no-underline max-sm:min-h-11">Edit<span class="sr-only"> {{ $rule['title'] }}</span></a></dd>
                        @endif
                    </div>
                @endforeach
            </dl>
        </section>

        @if ($jiraProjects)
            <section aria-labelledby="jira-heading" data-workflow-jira>
                <div class="flex items-center justify-between gap-3">
                    <h2 id="jira-heading" class="flex items-center gap-2 text-sm font-semibold text-fg"><x-lifna::brand-logo brand="jira" size="sm" /> Jira tickets</h2>
                    @if ($canManage)
                        <a href="{{ route('settings.workflows.edit', $workflow) }}#step-jira" class="inline-flex min-h-8 items-center px-4 text-sm font-medium text-fg underline underline-offset-4 hover:no-underline max-sm:min-h-11 sm:px-5">Edit<span class="sr-only"> what happens to Jira tickets</span></a>
                    @endif
                </div>
                <ul class="mt-2 divide-y divide-line rounded-card border border-line bg-surface shadow-surface">
                    @foreach ($jiraProjects as $group)
                        <li class="grid gap-x-6 gap-y-2 p-4 sm:grid-cols-[12rem_minmax(0,1fr)]">
                            <div class="min-w-0">
                                @if (count($group['keys']) > 6)
                                    <details class="group/keys">
                                        <summary class="flex min-h-9 cursor-pointer list-none items-center gap-1.5 text-sm font-medium text-fg [&::-webkit-details-marker]:hidden">
                                            <iconify-icon icon="lucide:chevron-right" class="text-base text-fg-muted transition-transform group-open/keys:rotate-90 motion-reduce:transition-none" aria-hidden="true"></iconify-icon>{{ count($group['keys']) }} Jira projects
                                        </summary>
                                        <p class="font-mono text-xs leading-5 text-fg-muted [overflow-wrap:anywhere]">{{ implode(', ', $group['keys']) }}</p>
                                    </details>
                                @else
                                    <p class="font-mono text-xs leading-5 text-fg">{{ implode(', ', $group['keys']) }}</p>
                                @endif
                            </div>
                            @if ($group['steps'])
                                <ul class="min-w-0 space-y-2 text-sm">
                                    @foreach ($group['steps'] as $step)
                                        <li class="sm:flex sm:items-start sm:justify-between sm:gap-4">
                                            <p class="min-w-0 text-fg">{{ $step['does'] }} <span class="block text-xs text-fg-muted">{{ $step['when'] }}</span></p>
                                            <p class="flex-shrink-0 text-xs text-fg-muted">{{ \App\Services\Workflows\WorkflowOverview::MODES[$step['mode']] }}</p>
                                        </li>
                                    @endforeach
                                </ul>
                            @else
                                <p class="text-sm text-fg-muted">Tickets stay where they are, and Pilot posts nothing on them.</p>
                            @endif
                        </li>
                    @endforeach
                </ul>
                @if ($otherLinks->isNotEmpty())
                    <p class="mt-2 text-xs text-fg-muted">{{ $otherLinks->count() <= 3 ? $otherLinks->pluck('jira_project_key')->join(', ', ' and ') : $otherLinks->count().' other Jira projects' }} usually {{ $otherLinks->count() === 1 ? 'follows' : 'follow' }} another workflow. Choose one in the example below to see what happens when a label sends its ticket here.</p>
                @endif
            </section>
        @endif

        <section aria-labelledby="path-heading" class="rounded-card border border-line bg-surface p-5 shadow-surface sm:p-7">
            <h2 id="path-heading" class="text-sm font-semibold text-fg">From start to finish</h2>
            <form class="mt-4" data-workflow-preview="{{ route('settings.workflows.preview', $workflow) }}">
                @csrf
                <input type="hidden" name="published" value="1">
                <div data-summary aria-live="polite">
                    @include('settings.partials.workflow-overview')
                </div>
                <p class="mt-3 text-sm text-danger-fg" data-summary-failed hidden>The example couldn't be updated. Try again in a minute.</p>
            </form>
        </section>

        <div>
            <p class="text-sm text-fg-muted">
                @if ($repositories->isEmpty())
                    No repositories follow it yet. Choose it in a repository's settings.
                @else
                    Used by {{ $repositories->pluck('full_name')->take(5)->join(', ', $repositories->count() > 5 ? ', ' : ' and ') }}{{ $repositories->count() > 5 ? ' and '.($repositories->count() - 5).' more' : '' }}.
                @endif
                Tasks already under way keep the version they started with.
                @unless ($canManage)
                    Owners and admins can change workflows.
                @endunless
            </p>
            <details class="group/versions mt-3" data-workflow-versions>
                <summary class="flex min-h-11 cursor-pointer list-none items-center gap-1.5 text-sm font-medium text-fg [&::-webkit-details-marker]:hidden">
                    <iconify-icon icon="lucide:chevron-right" class="text-base text-fg-muted transition-transform group-open/versions:rotate-90 motion-reduce:transition-none" aria-hidden="true"></iconify-icon>
                    Published versions
                </summary>
                <ul class="divide-y divide-line border-y border-line">
                    @foreach ($versions as $item)
                        <li class="flex items-center justify-between gap-3 py-2.5 text-sm">
                            <span class="font-medium text-fg">Version {{ $item->version }}@if ($loop->first) <span class="font-normal text-fg-muted">in use</span>@endif</span>
                            <span class="text-xs text-fg-muted">{{ $item->creator?->name ?? 'Pilot' }} · {{ $item->created_at?->diffForHumans() }}</span>
                        </li>
                    @endforeach
                </ul>
            </details>
        </div>
    </div>
</x-layouts.app>
