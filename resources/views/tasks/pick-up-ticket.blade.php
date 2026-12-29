@php
    $host = ['jira' => 'Jira', 'github' => 'GitHub', 'gitlab' => 'GitLab'][$ticket['source']];
    $task = $ticket['task'];
    $waiting = (bool) $task?->isWaitingForPickup();
    $assignee = $ticket['source'] === 'jira' ? $ticket['assignee'] : ($ticket['assignees'] === [] ? null : '@'.implode(', @', $ticket['assignees']));
    $number = $ticket['source'] === 'jira' ? $ticket['reference'] : '#'.$ticket['number'];
    $about = array_filter([$ticket['source'] === 'jira' ? $ticket['type'] : $ticket['repository'], $ticket['updated'] ? 'updated '.$ticket['updated']->diffForHumans() : null]);
    $excerpt = \Illuminate\Support\Str::limit(\Illuminate\Support\Str::squish($ticket['description']), 320);
@endphp
<x-layouts.app title="New task" width="max-w-3xl">
    <x-lifna::page-header title="New task" subtitle="Start from a ticket or describe the work. Pilot asks about anything unclear, then proposes a plan for you to approve." />

    @if ($planLimit && ! session('plan_limit') && (! $task || $waiting))
        <x-plan-limit :message="$planLimit" :organisation="$organisation" class="mb-6" />
    @endif

    @unless ($hasKey || ($task && ! $waiting))
        <x-lifna::alert tone="warning" class="mb-6" title="Pilot can't reply yet">
            Add a Claude API key under Settings, AI providers first. You can still pick up the ticket now.
        </x-lifna::alert>
    @endunless

    @include('tasks.partials.start-tabs', ['on' => 'ticket'])

    <a href="{{ route('tasks.new') }}" class="mb-3 inline-flex items-center gap-1 rounded-control text-sm text-fg-muted hover:text-fg max-sm:min-h-10"><iconify-icon icon="lucide:arrow-left" aria-hidden="true"></iconify-icon> All tickets</a>

    <x-lifna::card padding="p-0" data-pick-up-ticket="{{ $ticket['reference'] }}">
        <div class="flex items-start gap-3 p-4 sm:p-5">
            <x-lifna::brand-logo :brand="$ticket['source']" :label="$host" />
            <div class="min-w-0 flex-1">
                <h2 class="text-base font-semibold text-fg [overflow-wrap:anywhere]">{{ $ticket['title'] }}</h2>
                <p class="mt-0.5 text-xs text-fg-muted"><span class="font-mono">{{ $number }}</span>@foreach ($about as $detail) · {{ $detail }}@endforeach</p>
                <dl class="mt-3 grid grid-cols-2 gap-x-6 gap-y-2 text-sm sm:grid-cols-3">
                    <div><dt class="text-xs text-fg-muted">Status</dt><dd class="mt-0.5"><x-lifna::badge :tone="$ticket['tone']">{{ $ticket['status'] }}</x-lifna::badge></dd></div>
                    <div><dt class="text-xs text-fg-muted">Assignee</dt><dd class="mt-0.5 text-fg [overflow-wrap:anywhere]">{{ $assignee ?? 'Unassigned' }}</dd></div>
                    @if ($ticket['priority'])
                        <div><dt class="text-xs text-fg-muted">Priority</dt><dd class="mt-0.5 text-fg">{{ $ticket['priority'] }}</dd></div>
                    @elseif ($ticket['labels'] !== [])
                        <div><dt class="text-xs text-fg-muted">Labels</dt><dd class="mt-0.5 text-fg [overflow-wrap:anywhere]">{{ implode(', ', array_slice($ticket['labels'], 0, 4)) }}</dd></div>
                    @endif
                </dl>
                <p class="mt-3 text-sm text-fg-muted [overflow-wrap:anywhere]">{{ $excerpt !== '' ? $excerpt : 'No description.' }} <a class="whitespace-nowrap font-medium text-fg underline underline-offset-2" href="{{ $ticket['url'] }}" target="_blank" rel="noopener noreferrer">Read it in {{ $host }}<span class="sr-only"> (opens in a new tab)</span></a></p>
            </div>
        </div>

        @if ($task && ! $waiting)
            <div class="border-t border-line p-4 sm:p-5" data-existing-task>
                <h3 class="text-sm font-medium text-fg">This ticket is already a task in Pilot</h3>
                <p class="mt-0.5 text-sm text-fg-muted">{{ $task->statusLabel() }}{{ $task->archived_at ? ', archived' : '' }} · started by {{ $task->creator?->name ?? 'someone who has left the team' }} {{ $task->created_at->diffForHumans() }} · {{ $task->repositories->pluck('full_name')->join(', ', ' and ') }}</p>
                <div class="mt-4 flex flex-wrap items-center gap-2">
                    <x-lifna::button icon="lucide:message-square-text" :href="route('projects.tasks.show', [$project, $task])">Open task</x-lifna::button>
                    <x-lifna::button variant="ghost" :href="route('tasks.new')">Choose another ticket</x-lifna::button>
                </div>
            </div>
        @elseif ($ticket['pickup_blocked'])
            <div class="border-t border-line p-4 sm:p-5" data-pickup-blocked>
                <h3 class="text-sm font-medium text-fg">You can't pick this ticket up</h3>
                <p class="mt-0.5 text-sm text-fg-muted">{{ $ticket['pickup_blocked']['title'] }}</p>
                <div class="mt-4"><x-lifna::button variant="secondary" :href="route('tasks.new')">Choose another ticket</x-lifna::button></div>
            </div>
        @else
            @if ($similar->isNotEmpty())
                <div class="border-t border-line p-4 sm:p-5" data-similar-tasks>
                    <x-lifna::alert tone="info" :live="false" :title="$similar->count() === 1 ? 'A task with a similar title is already open' : 'Tasks with similar titles are already open'">
                        <p>This ticket has no task yet. Check it isn't the same work before you pick it up.</p>
                        <ul class="mt-2 space-y-1">
                            @foreach ($similar as $other)
                                <li><a href="{{ route('projects.tasks.show', [$project, $other]) }}" class="font-medium text-fg underline underline-offset-2 [overflow-wrap:anywhere]">{{ $other->title }}</a> · {{ lcfirst($other->statusLabel()) }}, started {{ $other->created_at->diffForHumans() }}</li>
                            @endforeach
                        </ul>
                    </x-lifna::alert>
                </div>
            @endif
            <form method="POST" action="{{ route('tasks.new.store') }}" class="border-t border-line" data-start-task data-busy-on-submit>
                <input type="hidden" name="ticket" value="{{ $ticket['reference'] }}">
                <input type="hidden" name="source" value="{{ $ticket['source'] }}">
                @if ($waiting)
                    <div class="p-4 sm:p-5" data-planned-ahead>
                        <h3 class="text-sm font-medium text-fg">{{ $task->needs_design !== null ? 'Pilot looked at this ticket ahead of time and thinks it needs design first' : 'Pilot has already started planning this ticket' }}</h3>
                        <p class="mt-0.5 text-sm text-fg-muted">Picking it up makes the task yours, with the work so far, on {{ $task->repositories->pluck('full_name')->join(', ', ' and ') }}. <a href="{{ route('projects.tasks.show', [$project, $task]) }}" class="font-medium text-fg underline underline-offset-2">See it first</a></p>
                    </div>
                @else
                    <div class="p-4 sm:p-5" data-start-repositories data-limit="{{ \App\Services\Tasks\TaskRepositories::LIMIT }}" @if ($main) data-main="{{ $main->id }}" @endif>
                        <x-lifna::combobox id="repositories" label="Repositories" multiple :placeholder="$main ? 'Add another repository…' : 'Add a repository…'" selected-label="Add another repository…"
                            empty-label="No repository matches"
                            :value="$chosen->reject(fn ($repository) => $main?->is($repository))->pluck('id')->all()"
                            :options="$repositories->reject(fn ($repository) => $main?->is($repository))->map(fn ($repository) => ['value' => $repository->id, 'label' => $repository->full_name, 'group' => $repository->owner()])->values()->all()"
                            :error="[...$errors->get('repository_id'), ...$errors->get('also'), ...\Illuminate\Support\Arr::flatten($errors->get('also.*'))]"
                            :hint="trim(($reason ?? ($main || $chosen->isNotEmpty() ? '' : 'Choose where the change belongs.')).' The first is the main repository: its settings apply. Everyone on the task needs access to all of them.')" />
                        <ul class="mt-2 flex flex-wrap gap-1.5 empty:hidden" aria-label="Chosen repositories" data-repository-chips>
                            @foreach ($chosen as $repository)
                                <li class="inline-flex h-7 items-center gap-1.5 rounded-control border border-line bg-subtle px-2 font-mono text-xs text-fg" data-repository-chip="{{ $repository->id }}">
                                    {{ $repository->full_name }}
                                    @if ($loop->first)<span class="font-sans text-fg-muted">main</span>@endif
                                </li>
                            @endforeach
                        </ul>
                        <span hidden data-repository-fields>
                            @foreach ($chosen as $repository)
                                <input type="hidden" name="{{ $loop->first ? 'repository_id' : 'also[]' }}" value="{{ $repository->id }}">
                            @endforeach
                        </span>
                    </div>
                @endif

                <div class="mx-4 border-t border-line py-4 text-sm sm:mx-5">
                    <h3 class="font-medium text-fg">When you pick it up</h3>
                    <ul class="mt-2 space-y-1.5 text-fg-muted">
                        @unless ($waiting)
                            <li class="flex items-start gap-2">
                                <iconify-icon icon="lucide:workflow" class="mt-0.5 flex-shrink-0" aria-hidden="true"></iconify-icon>
                                <div class="min-w-0">
                                    <p data-workflow-summary aria-live="polite">Choose a repository to see which workflow the task follows.</p>
                                    <ul class="mt-1 space-y-1 empty:hidden" data-workflow-checks></ul>
                                </div>
                            </li>
                        @endunless
                        <li class="flex items-start gap-2">
                            <iconify-icon icon="lucide:arrow-right-left" class="mt-0.5 flex-shrink-0" aria-hidden="true"></iconify-icon>
                            @if ($ticket['source'] === 'jira')
                                {{-- start-task.js keeps this to the workflow the chosen repository brings. --}}
                                <p @unless ($waiting) data-pickup-effect aria-live="polite" @endunless>{{ $effect ?? 'Choose a repository to see what happens to the ticket in Jira.' }}</p>
                            @else
                                <p>Its status and assignee in {{ $host }} stay as they are.</p>
                            @endif
                        </li>
                    </ul>
                </div>

                @unless ($waiting)
                    <x-lifna::disclosure title="Advanced options" summary="Workflow, overnight planning" :level="3" :framed="false" class="border-t border-line"
                        :open="filled(old('workflow_id')) || $overnight || $errors->has('workflow_id')">
                        <div class="space-y-4 px-4 py-4 sm:px-5">
                            @if ($workflows->count() > 1)
                                <div>
                                    <x-lifna::label for="workflow_id">Workflow</x-lifna::label>
                                    <x-lifna::select id="workflow_id" name="workflow_id" :error="$errors->get('workflow_id')">
                                        <option value="">Suggested for these repositories</option>
                                        @foreach ($workflows as $workflow)
                                            <option value="{{ $workflow->id }}" @selected((string) old('workflow_id') === (string) $workflow->id)>{{ $workflow->name }}{{ $workflow->is_default ? ' (team default)' : '' }}</option>
                                        @endforeach
                                    </x-lifna::select>
                                </div>
                            @endif
                            <x-lifna::checkbox id="overnight" name="overnight" value="1" :checked="$overnight" label="Plan overnight at half price"
                                description="The first reply goes through Anthropic's batch service. It costs half as much and is usually ready within a few hours, always within a day. You can switch to an instant reply at any time." />
                        </div>
                    </x-lifna::disclosure>
                    <script type="application/json" data-workflow-policies>@json($policies)</script>
                    <template data-missing="repositories"><x-lifna::field-error id="repositories-error" messages="Choose at least one repository." /></template>
                @endunless
                <div class="flex flex-wrap items-center gap-2 border-t border-line p-4 sm:p-5">
                    <x-lifna::button icon="lucide:hand" data-start-submit>{{ $waiting ? 'Pick up' : 'Pick up and start planning' }}</x-lifna::button>
                    <x-lifna::button variant="ghost" :href="route('tasks.new')">Cancel</x-lifna::button>
                </div>
                @csrf
            </form>
        @endif
    </x-lifna::card>
</x-layouts.app>
