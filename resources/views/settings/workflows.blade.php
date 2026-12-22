@php($canManage = auth()->user()->can('manageWorkflows', $organisation))
<x-settings-page current="workflows" width="max-w-6xl" title="Workflows" :subtitle="$organisation->name">
    @if ($canManage)
        <x-slot:actions>
            <x-lifna::button icon="lucide:plus" href="#new-workflow" data-lifna-open="new-workflow" data-new-workflow>New workflow</x-lifna::button>
        </x-slot:actions>
    @endif

    <div class="space-y-6">
        <p class="max-w-3xl text-sm text-fg-muted">
            A workflow sets the steps, decisions and approval gates inside Pilot's four states. Every task is pinned to the workflow version it started on, so changing a workflow never moves the goalposts on work already under way.
        </p>

        <section aria-labelledby="library-heading" class="space-y-3" data-workflow-library>
            <h2 id="library-heading" class="text-sm font-semibold text-fg">Your workflows</h2>
            <ul class="divide-y divide-line rounded-card border border-line bg-surface shadow-surface">
            @foreach ($workflows as $workflow)
                @php($settings = $workflow->latestVersion?->settings() ?? new \App\Services\Workflows\WorkflowSettings)
                @php($repositories = $workflow->is_default ? $defaultRepositories->merge($workflow->repositories) : $workflow->repositories)
                @php($lanes = \App\Services\Workflows\WorkflowSteps::lanes($settings))
                @php($summary = array_values(array_filter([
                    $settings->build ? null : 'Investigation only, no code',
                    $settings->planApprovals === 1 ? 'One plan approval' : ($settings->planApprovals === 2 ? 'Two plan approvals' : 'Three plan approvals'),
                    ! $settings->build ? null : (! $settings->uat ? 'No testing step' : ($settings->uatBeforeMerge ? 'Testing before merge' : 'Testing after merge')),
                    ! $settings->build ? null : ($settings->fixFailedChecks ? 'Up to '.$settings->checkFixLimit.' automatic check '.($settings->checkFixLimit === 1 ? 'fix' : 'fixes') : 'Failed checks fixed on request'),
                    $settings->securityScan === 'daily' ? 'Daily security scan' : null,
                ])))
                <li id="workflow-{{ $workflow->id }}" class="scroll-mt-20" data-workflow="{{ $workflow->name }}">
                    <div class="flex items-start gap-3 px-4 pt-3 sm:px-5">
                        <div class="min-w-0 flex-1">
                            <h3 class="flex flex-wrap items-center gap-x-2 gap-y-1 text-sm font-semibold text-fg">
                                <a href="{{ route('settings.workflows.show', $workflow) }}" class="hover:underline">{{ $workflow->name }}</a>
                                @if ($workflow->is_default)
                                    <x-lifna::badge tone="accent">Team default</x-lifna::badge>
                                @endif
                                <span class="text-xs font-normal text-fg-muted" data-workflow-published>Version {{ $workflow->latestVersion?->version ?? 1 }} published</span>
                                @if ($workflow->draft_settings !== null)
                                    <x-lifna::badge tone="warning">Draft not published</x-lifna::badge>
                                @endif
                            </h3>
                            <p class="mt-0.5 text-xs text-fg-muted">
                                @if ($repositories->isEmpty())
                                    No repositories follow it yet
                                @else
                                    <span title="{{ $repositories->pluck('full_name')->join(', ') }}">Used by {{ $repositories->count() === 1 ? $repositories->first()->full_name : $repositories->count().' repositories' }}</span>
                                @endif
                                @if ($workflow->template && isset($templates[$workflow->template]))
                                    · {{ $templates[$workflow->template]['name'] }} template
                                @endif
                            </p>
                        </div>
                        <div class="flex flex-shrink-0 items-center gap-1">
                            <x-lifna::button variant="secondary" size="sm" :icon="$canManage ? 'lucide:pencil' : 'lucide:eye'" :href="route('settings.workflows.show', $workflow)"><span>{{ $canManage ? 'Edit' : 'View' }}<span class="sr-only"> {{ $workflow->name }}</span></span></x-lifna::button>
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
                    {{-- One line on what the workflow does; the four states open underneath, and the builder has the detail. --}}
                    <details class="group/steps mt-1" data-workflow-steps>
                        <summary class="flex min-h-9 cursor-pointer list-none items-center gap-1.5 px-4 pb-2.5 pt-1 text-xs text-fg-muted hover:text-fg sm:px-5 [&::-webkit-details-marker]:hidden [@media(pointer:coarse)]:min-h-11">
                            <iconify-icon icon="lucide:chevron-right" class="flex-shrink-0 text-sm transition-transform group-open/steps:rotate-90" aria-hidden="true"></iconify-icon>
                            <span class="min-w-0"><span class="font-medium text-fg">Steps</span> · {{ implode(' · ', $summary) }}</span>
                        </summary>
                    <ol class="grid gap-px border-t border-line bg-line sm:grid-cols-2 lg:grid-cols-4" aria-label="Steps of {{ $workflow->name }}">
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
                    </details>
                </li>
            @endforeach
            </ul>
        </section>

        {{-- As designed in the workflow library: the order in which a task gets its workflow. --}}
        <x-lifna::disclosure title="Which workflow a task uses" summary="Task choice, then repository, then the team default" :level="2" data-workflow-precedence>
            <ol class="list-decimal space-y-1 border-t border-line py-3.5 pl-9 pr-4 text-sm text-fg-muted sm:pl-10 sm:pr-5">
                <li><span class="font-medium text-fg">Team default.</span> {{ $workflows->firstWhere('is_default', true)?->name ?? 'Standard' }}, unless something below says otherwise.</li>
                <li><span class="font-medium text-fg">Repository default.</span> A repository can name its own workflow in its settings, and the plan approvals it asks for become the least any task there may use.</li>
                <li><span class="font-medium text-fg">Task choice, when it starts.</span> Pilot suggests the main repository's workflow. Another can be picked, but never one with fewer plan approvals than a repository on the task requires.</li>
            </ol>
        </x-lifna::disclosure>

        {{-- Each repository's workflow and the plan approvals it requires of any task there (A47). --}}
        @php($allRepositories = $workflows->flatMap(fn ($w) => ($w->is_default ? $defaultRepositories->merge($w->repositories) : $w->repositories)->map(fn ($r) => ['repository' => $r, 'workflow' => $w]))->sortBy(fn ($row) => $row['repository']->full_name)->values())
        @if ($allRepositories->isNotEmpty())
            <section class="space-y-2" data-repository-policies>
                <h2 id="policies-heading" class="text-sm font-semibold text-fg">Repository defaults and required approvals</h2>
                <div class="overflow-x-auto rounded-card border border-line bg-surface shadow-surface focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent/40" tabindex="0" role="region" aria-labelledby="policies-heading">
                    <table class="w-full min-w-[32rem] text-left text-sm">
                        <thead class="border-b border-line text-xs text-fg-muted">
                            <tr><th scope="col" class="px-4 py-2 font-medium">Repository</th><th scope="col" class="px-4 py-2 font-medium">Default workflow</th><th scope="col" class="px-4 py-2 font-medium">Plan approvals required</th></tr>
                        </thead>
                        <tbody class="divide-y divide-line">
                            @foreach ($allRepositories as $row)
                                @php($required = ($row['workflow']->latestVersion?->settings() ?? new \App\Services\Workflows\WorkflowSettings)->planApprovals)
                                <tr>
                                    <td class="px-4 py-2 font-mono text-xs text-fg">{{ $row['repository']->full_name }}</td>
                                    <td class="px-4 py-2 text-fg">{{ $row['workflow']->is_default && $row['repository']->workflow_id === null ? 'Team default ('.$row['workflow']->name.')' : $row['workflow']->name }}</td>
                                    <td class="px-4 py-2 text-fg">{{ $required === 1 ? 'One' : ($required === 2 ? 'Two, from different people' : 'Three, from different people') }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="text-xs text-fg-muted">A task that works on several repositories meets the strictest of them. Pilot checks this again on the server when the task starts.</p>
            </section>
        @endif

        @unless ($canManage)
            <p class="text-sm text-fg-muted">Owners and admins can change workflows.</p>
        @endunless
    </div>
    @if ($canManage)
        {{-- Opened again after a refused submit, so the errors show beside the fields they are about. --}}
        <x-lifna::dialog id="new-workflow" size="lg" title="New workflow" description="Start from a template and change any step afterwards. Templates only set options: plan approval and merging always stay with people." data-workflow-templates :data-open-on-load="$errors->newWorkflow->any() ? '' : null">
            <form id="new-workflow-form" method="POST" action="{{ route('settings.workflows.store') }}" class="space-y-4">
                @csrf
                <div class="max-w-sm">
                    <x-lifna::label for="new-workflow-name">Name</x-lifna::label>
                    <x-lifna::input id="new-workflow-name" data-lifna-initial-focus name="name" :value="old('name')" maxlength="80" required placeholder="Client sites" :invalid="$errors->newWorkflow->has('name')" />
                    <x-lifna::field-error :messages="$errors->newWorkflow->get('name')" />
                </div>
                <fieldset>
                    <legend class="mb-1.5 text-sm font-medium text-fg">Start from</legend>
                    <div class="grid gap-2 sm:grid-cols-2">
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
            </form>
            <x-slot:footer>
                <x-lifna::button variant="secondary" type="button" data-lifna-close>Cancel</x-lifna::button>
                <x-lifna::button icon="lucide:plus" type="submit" form="new-workflow-form">Add workflow</x-lifna::button>
            </x-slot:footer>
        </x-lifna::dialog>
    @endif
</x-settings-page>
