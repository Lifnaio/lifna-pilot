<x-layouts.app title="Workflows">
    <x-lifna::page-header title="Workflows" :subtitle="$organisation->name" icon="lucide:workflow" />

    @php($canManage = auth()->user()->can('manageWorkflows', $organisation))

    <div class="max-w-3xl space-y-6">
        <p class="text-sm text-fg-muted">
            A workflow is the path a task takes from the request to a merged pull request. Repositories follow the team default unless their settings pick another.
            New tasks follow the workflow as it is when they're picked up, so changing it never moves the goalposts on work already under way.
        </p>

        @foreach ($workflows as $workflow)
            @php($settings = $workflow->latestVersion?->settings() ?? new \App\Services\Workflows\WorkflowSettings)
            @php($bag = $errors->getBag('workflow'.$workflow->id))
            @php($repositories = $workflow->is_default ? $defaultRepositories->merge($workflow->repositories) : $workflow->repositories)

            <x-lifna::card id="workflow-{{ $workflow->id }}" data-workflow="{{ $workflow->name }}">
                <div class="mb-4 flex flex-wrap items-start justify-between gap-3">
                    <div class="min-w-0">
                        <h2 class="flex flex-wrap items-center gap-2 text-base font-semibold text-fg">
                            {{ $workflow->name }}
                            @if ($workflow->is_default)
                                <x-lifna::badge tone="purple">Team default</x-lifna::badge>
                            @endif
                            <span class="text-xs font-normal text-fg-muted">Version {{ $workflow->latestVersion?->version ?? 1 }}</span>
                        </h2>
                        <p class="mt-1 text-sm text-fg-muted">
                            @if ($repositories->isEmpty())
                                No repositories follow it yet.
                            @else
                                Used by {{ $repositories->pluck('full_name')->join(', ', ' and ') }}.
                            @endif
                        </p>
                    </div>
                    @if ($canManage && ! $workflow->is_default)
                        <div class="flex items-center gap-2">
                            <form method="POST" action="{{ route('settings.workflows.default', $workflow) }}">
                                @csrf
                                <x-lifna::button variant="secondary" size="sm" icon="lucide:star">Make default</x-lifna::button>
                            </form>
                            <form method="POST" action="{{ route('settings.workflows.destroy', $workflow) }}">
                                @csrf
                                @method('DELETE')
                                <x-lifna::button variant="ghost" size="sm" icon="lucide:trash-2">Remove</x-lifna::button>
                            </form>
                        </div>
                    @endif
                </div>

                <form method="POST" action="{{ route('settings.workflows.update', $workflow) }}" class="space-y-5">
                    @csrf
                    @method('PUT')

                    @if ($canManage)
                        <div>
                            <x-lifna::label for="name-{{ $workflow->id }}">Name</x-lifna::label>
                            <x-lifna::input id="name-{{ $workflow->id }}" name="name" :value="$bag->any() ? old('name', $workflow->name) : $workflow->name" maxlength="80" required :invalid="$bag->has('name')" class="max-w-sm" />
                            <x-lifna::field-error :messages="$bag->get('name')" />
                        </div>
                    @endif

                    <fieldset @disabled(! $canManage)>
                        <legend class="sr-only">Stages</legend>
                        <ol class="relative space-y-4 border-l border-line pl-6">
                            <li>
                                <span class="absolute -left-3 flex h-6 w-6 items-center justify-center rounded-full bg-subtle ring-4 ring-surface"><iconify-icon icon="lucide:file-text" class="text-sm text-fg-muted"></iconify-icon></span>
                                <p class="text-sm font-medium text-fg">Plan</p>
                                <p class="text-sm text-fg-muted">The agent asks any questions it needs and writes a plan. Choose how detailed plans are under <a href="{{ route('settings.ai') }}" class="font-medium text-accent-fg hover:underline">AI providers</a>.</p>
                                <label class="mt-2 flex items-start gap-2 text-sm text-fg-muted">
                                    <input type="hidden" name="live_site" value="0">
                                    <input type="checkbox" name="live_site" value="1" @checked($settings->liveSite) class="mt-0.5 rounded border-line-control text-accent-fg focus:ring-accent">
                                    <span>Turn on live server logs and monitoring for every new task, so the agent can search the site's error logs and read what site watching has seen, where the repository has them set up.</span>
                                </label>
                                <p class="mt-1 pl-6 text-xs text-fg-muted">Off by default: anyone working on a task can turn it on from the task's sidebar when it's needed.</p>
                            </li>
                            <li>
                                <span class="absolute -left-3 flex h-6 w-6 items-center justify-center rounded-full bg-subtle ring-4 ring-surface"><iconify-icon icon="lucide:user-check" class="text-sm text-fg-muted"></iconify-icon></span>
                                <p class="text-sm font-medium text-fg">Plan review <span class="ml-1 text-xs font-normal text-fg-muted">Always on</span></p>
                                <p class="text-sm text-fg-muted">A person approves the plan before Pilot changes any code. {{ $organisation->approversLabel() }} can approve; change who on <a href="{{ route('members.index') }}" class="font-medium text-accent-fg hover:underline">Members</a>.</p>
                            </li>
                            <li>
                                <span class="absolute -left-3 flex h-6 w-6 items-center justify-center rounded-full bg-subtle ring-4 ring-surface"><iconify-icon icon="lucide:git-pull-request" class="text-sm text-fg-muted"></iconify-icon></span>
                                <p class="text-sm font-medium text-fg">Build</p>
                                <p class="text-sm text-fg-muted">Pilot writes the change and opens a pull request. Each repository's settings say whether it opens as a draft.</p>
                            </li>
                            <li>
                                <span class="absolute -left-3 flex h-6 w-6 items-center justify-center rounded-full bg-accent-soft ring-4 ring-surface"><iconify-icon icon="lucide:message-square-code" class="text-sm text-fg-subtle"></iconify-icon></span>
                                <p class="text-sm font-medium text-fg">Code review</p>
                                <p class="mb-2 text-sm text-fg-muted">While the pull request is open, Pilot can:</p>
                                <div class="space-y-2 text-sm text-fg-muted">
                                    <label class="flex items-start gap-2">
                                        <input type="hidden" name="answer_reviews" value="0">
                                        <input type="checkbox" name="answer_reviews" value="1" @checked($settings->answerReviews) class="mt-0.5 rounded border-line-control text-accent-fg focus:ring-accent">
                                        <span>Answer reviews and comments from people with write access. Any change it suggests is a new plan that needs approval.</span>
                                    </label>
                                    <label class="flex items-start gap-2">
                                        <input type="hidden" name="fix_failed_checks" value="0">
                                        <input type="checkbox" name="fix_failed_checks" value="1" @checked($settings->fixFailedChecks) class="mt-0.5 rounded border-line-control text-accent-fg focus:ring-accent">
                                        <span>Fix failed checks on its own, without waiting for approval.</span>
                                    </label>
                                    <div class="flex flex-wrap items-center gap-2 pl-6">
                                        <label for="check-fix-limit-{{ $workflow->id }}">Stop and ask after</label>
                                        <input type="number" id="check-fix-limit-{{ $workflow->id }}" name="check_fix_limit" min="1" max="{{ \App\Services\Workflows\WorkflowSettings::MAX_CHECK_FIX_LIMIT }}" value="{{ $settings->checkFixLimit }}"
                                            class="w-16 rounded-control border-line-control bg-surface py-1 text-sm text-fg shadow-surface focus:border-accent focus:ring-accent">
                                        <span>automatic attempts. Pilot then explains what it tried and waits for you.</span>
                                    </div>
                                    <label class="flex items-start gap-2">
                                        <input type="hidden" name="resolve_conflicts" value="0">
                                        <input type="checkbox" name="resolve_conflicts" value="1" @checked($settings->resolveConflicts) class="mt-0.5 rounded border-line-control text-accent-fg focus:ring-accent">
                                        <span>Resolve merge conflicts on its own, once per commit. Turned off, people can still ask it to from the task.</span>
                                    </label>
                                </div>
                                <p class="mt-1 text-xs text-fg-muted">Turned off, Pilot still shows the activity in the task, and you can ask for a follow-up in the chat.</p>
                            </li>
                            <li>
                                <span class="absolute -left-3 flex h-6 w-6 items-center justify-center rounded-full bg-accent-soft ring-4 ring-surface"><iconify-icon icon="lucide:clipboard-check" class="text-sm text-fg-subtle"></iconify-icon></span>
                                <p class="text-sm font-medium text-fg">UAT</p>
                                <label class="mt-1 flex items-start gap-2 text-sm text-fg-muted">
                                    <input type="hidden" name="uat" value="0">
                                    <input type="checkbox" name="uat" value="1" @checked($settings->uat) class="mt-0.5 rounded border-line-control text-accent-fg focus:ring-accent">
                                    <span>Someone tests the change before it's done</span>
                                </label>
                                <div class="mt-2 flex flex-wrap gap-4 pl-6 text-sm text-fg-muted">
                                    <label class="inline-flex items-center gap-2"><input type="radio" name="uat_before_merge" value="1" @checked($settings->uatBeforeMerge) class="text-accent-fg focus:ring-accent"> Before the pull request is merged</label>
                                    <label class="inline-flex items-center gap-2"><input type="radio" name="uat_before_merge" value="0" @checked(! $settings->uatBeforeMerge) class="text-accent-fg focus:ring-accent"> After it's merged</label>
                                </div>
                                <p class="mt-1 pl-6 text-xs text-fg-muted">Most teams test a preview of the pull request first. Choose after if UAT happens on a shared test site once changes are merged.</p>
                            </li>
                            <li>
                                <span class="absolute -left-3 flex h-6 w-6 items-center justify-center rounded-full bg-subtle ring-4 ring-surface"><iconify-icon icon="lucide:git-merge" class="text-sm text-fg-muted"></iconify-icon></span>
                                <p class="text-sm font-medium text-fg">Merge <span class="ml-1 text-xs font-normal text-fg-muted">Always people</span></p>
                                <p class="text-sm text-fg-muted">People merge in GitHub. Pilot never merges or deploys.</p>
                            </li>
                        </ol>
                    </fieldset>

                    @if ($canManage)
                        <x-lifna::button icon="lucide:check">Save {{ $workflow->name }}</x-lifna::button>
                    @endif
                </form>
            </x-lifna::card>
        @endforeach

        @if ($canManage)
            <x-lifna::card title="Add a workflow" subtitle="For repositories that need a different path, such as client sites tested before merging and internal tools that aren't. It starts as a copy of the team default.">
                <form method="POST" action="{{ route('settings.workflows.store') }}" class="flex flex-wrap items-end gap-3">
                    @csrf
                    <div class="min-w-0 flex-1">
                        <x-lifna::label for="new-workflow-name">Name</x-lifna::label>
                        <x-lifna::input id="new-workflow-name" name="name" :value="old('name')" maxlength="80" required placeholder="Client sites" :invalid="$errors->newWorkflow->has('name')" />
                        <x-lifna::field-error :messages="$errors->newWorkflow->get('name')" />
                    </div>
                    <x-lifna::button variant="secondary" icon="lucide:plus">Add workflow</x-lifna::button>
                </form>
            </x-lifna::card>
        @else
            <p class="text-sm text-fg-muted">Owners and admins can change workflows.</p>
        @endif
    </div>
</x-layouts.app>
