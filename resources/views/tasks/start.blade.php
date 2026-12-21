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
                @csrf
                <div>
                    <x-lifna::label for="description">What do you want to achieve?</x-lifna::label>
                    <x-lifna::textarea id="description" name="description" rows="7" required maxlength="20000" autofocus
                        placeholder="Describe the change, the bug or the question."
                        :error="$errors->get('description')">{{ old('description') }}</x-lifna::textarea>
                </div>
                <div>
                    <x-lifna::label for="title">Title <span class="font-normal text-fg-muted">(optional)</span></x-lifna::label>
                    <x-lifna::input id="title" name="title" :value="old('title')" maxlength="200" placeholder="Pilot will name it for you" :error="$errors->get('title')" />
                </div>
                <div>
                    <x-lifna::label for="repository_id">Main repository</x-lifna::label>
                    <x-lifna::select id="repository_id" name="repository_id" required :error="$errors->get('repository_id')" hint="Where most of the change happens. Its workflow and settings apply to the task.">
                        @if (! $selected)
                            <option value="">Choose a repository</option>
                        @endif
                        @foreach ($repositories->groupBy(fn ($repository) => $repository->owner()) as $owner => $group)
                            <optgroup label="{{ $owner }}">
                                @foreach ($group as $repository)
                                    <option value="{{ $repository->id }}" @selected($selected?->is($repository))>{{ $repository->full_name }}</option>
                                @endforeach
                            </optgroup>
                        @endforeach
                    </x-lifna::select>
                </div>
                @if ($repositories->count() > 1)
                    <details class="group rounded-control border border-line" @if (old('also') || $errors->has('also')) open @endif data-also-repositories>
                        <summary class="flex min-h-10 cursor-pointer list-none items-center gap-2 px-3 text-sm font-medium text-fg [&::-webkit-details-marker]:hidden">
                            <iconify-icon icon="lucide:chevron-right" class="text-sm text-fg-muted transition-transform group-open:rotate-90" aria-hidden="true"></iconify-icon>
                            This task also changes other repositories
                        </summary>
                        <fieldset class="border-t border-line px-3 py-2">
                            <legend class="sr-only">Other repositories this task works on</legend>
                            <p class="pb-1 text-xs text-fg-muted">Pilot plans with all of them in mind and says what each needs. For now it writes the change and opens the pull request in the main repository only. Everyone on the task needs access to every repository.</p>
                            <div class="grid gap-x-4 sm:grid-cols-2">
                                @foreach ($repositories as $repository)
                                    <x-lifna::checkbox id="also-{{ $repository->id }}" name="also[]" value="{{ $repository->id }}" :label="$repository->full_name" :checked="in_array((string) $repository->id, array_map('strval', (array) old('also', [])), true)" />
                                @endforeach
                            </div>
                            <x-lifna::field-error :messages="$errors->get('also')" />
                        </fieldset>
                    </details>
                @endif
                @if ($workflows->count() > 1)
                    <div data-workflow-choice>
                        <x-lifna::label for="workflow_id">Workflow</x-lifna::label>
                        <x-lifna::select id="workflow_id" name="workflow_id" :error="$errors->get('workflow_id')" hint="Pilot suggests the main repository's workflow. Another choice can add steps, but never lowers the plan approvals a repository requires.">
                            <option value="">Suggested: the repository's workflow</option>
                            @foreach ($workflows as $workflow)
                                <option value="{{ $workflow->id }}" @selected((string) old('workflow_id') === (string) $workflow->id)>{{ $workflow->name }}{{ $workflow->is_default ? ' (team default)' : '' }}</option>
                            @endforeach
                        </x-lifna::select>
                    </div>
                @endif
                <label class="flex cursor-pointer items-start gap-2.5 rounded-control border border-line px-3 py-2.5 text-sm">
                    <input type="checkbox" name="overnight" value="1" @checked(old('overnight')) class="mt-0.5 h-4 w-4 rounded-[4px] border-line-control bg-surface text-accent focus:ring-2 focus:ring-accent/25 focus:ring-offset-0">
                    <span>
                        <span class="block font-medium text-fg">Plan overnight at half price</span>
                        <span class="block text-xs text-fg-muted">The first reply goes through Anthropic's batch service. It costs half as much and is usually ready within a few hours, always within a day. You can switch to an instant reply at any time.</span>
                    </span>
                </label>
                <div class="flex flex-wrap items-center gap-2">
                    <x-lifna::button icon="lucide:arrow-right">Start planning</x-lifna::button>
                    <x-lifna::button variant="ghost" :href="url()->previous() !== url()->current() ? url()->previous() : route('dashboard')">Cancel</x-lifna::button>
                </div>
            </form>
        </x-lifna::card>

        @if ($ticketGroups->isNotEmpty())
            <x-lifna::card :level="2" class="mt-6" title="Or pick up a ticket" subtitle="Start from a Jira ticket or a GitHub or GitLab issue instead of writing the task yourself.">
                <ul class="-my-1 divide-y divide-line">
                    @foreach ($ticketGroups as $group)
                        <li>
                            <a href="{{ route('projects.tickets', $group) }}" class="flex min-h-10 items-center gap-2 py-1.5 text-sm text-fg hover:text-accent-fg" data-pick-up-link>
                                <iconify-icon icon="lucide:ticket" class="text-base text-fg-muted" aria-hidden="true"></iconify-icon>
                                <span class="min-w-0 flex-1 truncate">{{ $ticketGroups->count() === 1 ? 'Browse tickets' : 'Tickets for '.$group->name }}</span>
                                <iconify-icon icon="lucide:chevron-right" class="text-fg-muted" aria-hidden="true"></iconify-icon>
                            </a>
                        </li>
                    @endforeach
                </ul>
            </x-lifna::card>
        @endif
    @endif
</x-layouts.app>
