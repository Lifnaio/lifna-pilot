<x-layouts.app title="New task" width="max-w-3xl">
    <x-lifna::page-header title="New task" subtitle="Describe the work. Pilot asks about anything unclear, then proposes a plan for you to approve." />

    @if ($planLimit && ! session('plan_limit'))
        <x-plan-limit :message="$planLimit" :organisation="$organisation" class="mb-6" />
    @endif

    @unless ($hasKey)
        <x-lifna::alert tone="warning" class="mb-6" title="Pilot can't reply yet">
            Add a Claude API key under Settings, AI providers first. You can still create the task now.
        </x-lifna::alert>
    @endunless

    @if ($repositories->isEmpty())
        <x-lifna::card padding="p-0">
            <x-lifna::empty-state icon="lucide:git-branch" title="Connect a repository first"
                :description="$canAddRepository ? 'Pilot works on repositories you choose from GitHub or GitLab. Add one, then start your first task.' : 'An owner or admin needs to add a GitHub or GitLab repository before tasks can start.'">
                @if ($canAddRepository)
                    <x-slot:action>
                        <x-lifna::button icon="lucide:plus" :href="route('repositories.add')">Add repository</x-lifna::button>
                    </x-slot:action>
                @endif
            </x-lifna::empty-state>
        </x-lifna::card>
    @else
        <x-lifna::card>
            <form method="POST" action="{{ route('tasks.store') }}" class="space-y-5" data-start-task>
                {{-- The token goes last: as the first child it took space-y's top margin and left a gap above the description. --}}
                <div>
                    <x-lifna::label for="description">What do you want to achieve?</x-lifna::label>
                    <x-lifna::textarea id="description" name="description" rows="4" required maxlength="20000" autofocus
                        placeholder="Describe the change, the bug or the question."
                        :error="$errors->get('description')">{{ old('description') }}</x-lifna::textarea>
                </div>
                {{-- Repositories are chosen as chips: the first is the main one, whose settings apply. resources/js/start-task.js keeps
                     the hidden repository_id and also[] fields in the order people chose them. --}}
                <div data-start-repositories data-limit="{{ \App\Services\Tasks\TaskRepositories::LIMIT }}">
                    <x-lifna::combobox id="repositories" label="Repositories" multiple placeholder="Add a repository…" selected-label="Add another repository…"
                        empty-label="No repository matches"
                        :value="$chosen->pluck('id')->all()"
                        :options="$repositories->map(fn ($repository) => ['value' => $repository->id, 'label' => $repository->full_name, 'group' => $repository->owner()])->all()"
                        :error="[...$errors->get('repository_id'), ...$errors->get('also')]"
                        hint="The first is the main repository: its settings apply. Pilot plans and writes the change in each one. Everyone on the task needs access to all of them." />
                    <ul class="mt-2 flex flex-wrap gap-1.5 empty:hidden" aria-label="Chosen repositories" data-repository-chips>
                        @foreach ($chosen as $repository)
                            <li class="inline-flex h-7 items-center gap-1.5 rounded-control border border-line bg-subtle pl-2 pr-1 font-mono text-xs text-fg" data-repository-chip="{{ $repository->id }}">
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
                <div class="space-y-2 border-t border-line pt-4" data-workflow-choice>
                    @if ($workflows->count() > 1)
                        <x-lifna::label for="workflow_id">Workflow</x-lifna::label>
                        <x-lifna::select id="workflow_id" name="workflow_id" :error="$errors->get('workflow_id')">
                            <option value="">Suggested for these repositories</option>
                            @foreach ($workflows as $workflow)
                                <option value="{{ $workflow->id }}" @selected((string) old('workflow_id') === (string) $workflow->id)>{{ $workflow->name }}{{ $workflow->is_default ? ' (team default)' : '' }}</option>
                            @endforeach
                        </x-lifna::select>
                    @else
                        <p class="text-sm font-medium text-fg">Workflow</p>
                    @endif
                    <p class="text-sm text-fg-muted" data-workflow-summary aria-live="polite">Choose a repository to see which workflow the task follows.</p>
                    <ul class="space-y-1 text-sm" data-workflow-checks></ul>
                    <script type="application/json" data-workflow-policies>@json($policies)</script>
                </div>
                {{-- Only what every task needs sits above; the rest is folded, and opens by itself when it holds a value or an error. --}}
                <x-lifna::disclosure title="Advanced options" summary="Title, overnight planning" :level="2" :framed="false" class="-mx-5 border-y border-line"
                    :open="filled(old('title')) || (bool) old('overnight') || $errors->has('title')" data-start-advanced>
                    <div class="space-y-4 px-4 py-4 sm:px-5">
                        <div>
                            <x-lifna::label for="title">Title <span class="font-normal text-fg-muted">(optional)</span></x-lifna::label>
                            <x-lifna::input id="title" name="title" :value="old('title')" maxlength="200" placeholder="Pilot will name it for you" :error="$errors->get('title')" />
                        </div>
                        <label class="flex cursor-pointer items-start gap-2.5 rounded-control border border-line px-3 py-2.5 text-sm">
                            <input type="checkbox" name="overnight" value="1" @checked(old('overnight')) class="mt-0.5 h-4 w-4 flex-shrink-0 rounded-[4px] border-line-control bg-surface text-accent transition-colors focus:ring-2 focus:ring-accent/25 focus:ring-offset-0">
                            <span>
                                <span class="block font-medium text-fg">Plan overnight at half price</span>
                                <span class="block text-xs text-fg-muted">The first reply goes through Anthropic's batch service. It costs half as much and is usually ready within a few hours, always within a day. You can switch to an instant reply at any time.</span>
                            </span>
                        </label>
                        <p class="text-xs text-fg-muted">The task is pinned to the workflow version it starts on. Later changes to the workflow don't affect it.</p>
                    </div>
                </x-lifna::disclosure>
                <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                    <x-lifna::button icon="lucide:arrow-right" data-start-submit>Start planning</x-lifna::button>
                    <x-lifna::button variant="ghost" :href="url()->previous() !== url()->current() ? url()->previous() : route('dashboard')">Cancel</x-lifna::button>
                    <span class="text-xs text-fg-muted">No ticket needed. You can link or create one later.</span>
                </div>
                @csrf
            </form>
        </x-lifna::card>

        @if ($ticketGroups->isNotEmpty())
            {{-- The same list as the Overview's "Pick up next", loaded after the page because it searches Jira, GitHub and GitLab. --}}
            <x-lifna::card :level="2" class="mt-6" title="Or start from a ticket assigned to you" padding="p-0" data-start-tickets>
                <div data-lazy-fragment="{{ route('dashboard.tickets') }}" data-lazy-error="Your tickets could not be loaded. Try again in a moment.">
                    <p class="flex items-center gap-2 px-6 pb-5 text-sm text-fg-muted" data-lazy-loading>
                        <iconify-icon icon="lucide:loader-circle" class="animate-spin" aria-hidden="true"></iconify-icon> Looking for your tickets…
                    </p>
                </div>
            </x-lifna::card>
        @endif
    @endif
</x-layouts.app>
