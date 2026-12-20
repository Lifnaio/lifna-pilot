<x-layouts.app title="Workflows" width="max-w-5xl">
    <x-lifna::page-header title="Workflows" :subtitle="$organisation->name" icon="lucide:workflow" />

    @php($canManage = auth()->user()->can('manageWorkflows', $organisation))

    <div class="space-y-6">
        <p class="max-w-3xl text-sm text-fg-muted">
            A workflow is the path a task takes from the request to a merged pull request. Repositories follow the team default unless their settings pick another.
            New tasks follow the workflow as it is when they're picked up, so changing it never moves the goalposts on work already under way.
        </p>

        <section aria-labelledby="library-heading" class="space-y-3" data-workflow-library>
            <h2 id="library-heading" class="text-sm font-semibold text-fg">Your workflows</h2>
            @foreach ($workflows as $workflow)
                @php($settings = $workflow->latestVersion?->settings() ?? new \App\Services\Workflows\WorkflowSettings)
                @php($repositories = $workflow->is_default ? $defaultRepositories->merge($workflow->repositories) : $workflow->repositories)
                @php($lanes = \App\Services\Workflows\WorkflowSteps::lanes($settings))

                <x-lifna::card id="workflow-{{ $workflow->id }}" padding="p-0" data-workflow="{{ $workflow->name }}">
                    <div class="flex flex-wrap items-start justify-between gap-3 px-4 pt-4 sm:px-5">
                        <div class="min-w-0">
                            <h3 class="flex flex-wrap items-center gap-2 text-base font-semibold text-fg">
                                <a href="{{ route('settings.workflows.show', $workflow) }}" class="hover:underline">{{ $workflow->name }}</a>
                                @if ($workflow->is_default)
                                    <x-lifna::badge tone="accent">Team default</x-lifna::badge>
                                @endif
                                @if ($workflow->draft_settings !== null)
                                    <x-lifna::badge tone="warning">Draft changes</x-lifna::badge>
                                @endif
                                <span class="text-xs font-normal text-fg-muted">Version {{ $workflow->latestVersion?->version ?? 1 }}</span>
                            </h3>
                            <p class="mt-1 text-sm text-fg-muted">
                                @if ($workflow->template && isset($templates[$workflow->template]))
                                    From the {{ $templates[$workflow->template]['name'] }} template.
                                @endif
                                @if ($repositories->isEmpty())
                                    No repositories follow it yet.
                                @else
                                    Used by {{ $repositories->pluck('full_name')->join(', ', ' and ') }}.
                                @endif
                            </p>
                        </div>
                        <div class="flex flex-wrap items-center gap-2">
                            <x-lifna::button variant="secondary" size="sm" :icon="$canManage ? 'lucide:pencil' : 'lucide:eye'" :href="route('settings.workflows.show', $workflow)">{{ $canManage ? 'Edit' : 'View' }}<span class="sr-only"> {{ $workflow->name }}</span></x-lifna::button>
                            @if ($canManage && ! $workflow->is_default)
                                <x-lifna::dropdown :id="'workflow-actions-'.$workflow->id" icon="lucide:ellipsis" :ariaLabel="'More actions for '.$workflow->name" align="right" variant="ghost" size="sm">
                                    <form method="POST" action="{{ route('settings.workflows.default', $workflow) }}">
                                        @csrf
                                        <button type="submit" role="menuitem" data-lifna-item tabindex="-1" class="flex min-h-9 w-full items-center gap-2.5 rounded-control px-2.5 py-1.5 text-left text-sm text-fg outline-none transition-colors hover:bg-subtle focus:bg-subtle [@media(pointer:coarse)]:min-h-11">
                                            <iconify-icon icon="lucide:star" class="text-base text-fg-muted" aria-hidden="true"></iconify-icon> Make default
                                        </button>
                                    </form>
                                    <form method="POST" action="{{ route('settings.workflows.destroy', $workflow) }}">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" role="menuitem" data-lifna-item tabindex="-1" class="flex min-h-9 w-full items-center gap-2.5 rounded-control px-2.5 py-1.5 text-left text-sm text-danger-fg outline-none transition-colors hover:bg-danger-soft focus:bg-danger-soft [@media(pointer:coarse)]:min-h-11">
                                            <iconify-icon icon="lucide:trash-2" class="text-base" aria-hidden="true"></iconify-icon> Remove
                                        </button>
                                    </form>
                                </x-lifna::dropdown>
                            @endif
                        </div>
                    </div>
                    {{-- The four states at a glance; the builder has the detail. --}}
                    <ol class="mt-4 grid gap-px border-t border-line bg-line sm:grid-cols-2 lg:grid-cols-4" aria-label="Steps of {{ $workflow->name }}">
                        @foreach ($lanes as $lane)
                            <li class="bg-surface px-4 py-3 sm:px-5">
                                <p class="text-xs font-medium text-fg-muted">{{ $lane['title'] }}</p>
                                <ul class="mt-1.5 space-y-1 text-sm">
                                    @foreach ($lane['steps'] as $step)
                                        @continue($step['state'] === 'off')
                                        <li class="flex items-center gap-2 text-fg">
                                            <iconify-icon icon="{{ $step['icon'] }}" class="text-sm text-fg-muted" aria-hidden="true"></iconify-icon>
                                            <span class="min-w-0 truncate">{{ $step['title'] }}</span>
                                        </li>
                                    @endforeach
                                </ul>
                            </li>
                        @endforeach
                    </ol>
                </x-lifna::card>
            @endforeach
        </section>

        @if ($canManage)
            <x-lifna::card :level="2" title="Add a workflow" subtitle="Start from a template and change any step afterwards. Templates only set options: plan approval and merging always stay with people." data-workflow-templates>
                <form method="POST" action="{{ route('settings.workflows.store') }}" class="space-y-4">
                    @csrf
                    <fieldset>
                        <legend class="sr-only">Template</legend>
                        <div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-4">
                            @foreach ($templates as $key => $template)
                                <label class="relative flex cursor-pointer flex-col gap-1 rounded-control border border-line bg-surface p-3 transition-colors hover:border-line-strong has-[:checked]:border-fg has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-accent" data-template="{{ $key }}">
                                    <span class="flex items-center gap-2 text-sm font-medium text-fg">
                                        <input type="radio" name="template" value="{{ $key }}" @checked(old('template', 'standard') === $key) class="border-line-control text-accent-fg focus:ring-0">
                                        <iconify-icon icon="{{ $template['icon'] }}" class="text-base text-fg-muted" aria-hidden="true"></iconify-icon>
                                        {{ $template['name'] }}
                                    </span>
                                    <span class="text-xs leading-5 text-fg-muted">{{ $template['description'] }}</span>
                                </label>
                            @endforeach
                        </div>
                        <x-lifna::field-error :messages="$errors->newWorkflow->get('template')" />
                    </fieldset>
                    <div class="flex flex-wrap items-end gap-3">
                        <div class="min-w-0 flex-1 sm:max-w-sm">
                            <x-lifna::label for="new-workflow-name">Name</x-lifna::label>
                            <x-lifna::input id="new-workflow-name" name="name" :value="old('name')" maxlength="80" required placeholder="Client sites" :invalid="$errors->newWorkflow->has('name')" />
                            <x-lifna::field-error :messages="$errors->newWorkflow->get('name')" />
                        </div>
                        <x-lifna::button variant="secondary" icon="lucide:plus">Add workflow</x-lifna::button>
                    </div>
                </form>
            </x-lifna::card>
        @else
            <p class="text-sm text-fg-muted">Owners and admins can change workflows.</p>
        @endif
    </div>
</x-layouts.app>
