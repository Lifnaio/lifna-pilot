<x-repository-workspace :repository="$repository" :project="$project" tab="settings" title="Settings">
    <div class="max-w-3xl space-y-6">
    <x-lifna::card :level="2" title="Branches and pull requests" subtitle="How Pilot names branches and opens pull requests when a plan is approved.">
        <form method="POST" action="{{ route('projects.repositories.settings.update', [$project, $repository]) }}" class="space-y-5">
            @csrf
            @method('PUT')

            <div>
                <div class="mb-1.5 flex flex-wrap items-center justify-between gap-x-3">
                    <x-lifna::label for="branch_pattern" class="!mb-0">Branch name pattern</x-lifna::label>
                    @include('projects.repositories.partials.setting-source', ['setting' => 'branch_pattern'])
                </div>
                <x-lifna::input id="branch_pattern" name="branch_pattern" :value="old('branch_pattern', $repository->branch_pattern)" maxlength="120"
                    :placeholder="\App\Services\Repositories\BranchNamer::DEFAULT_BRANCH_PATTERN" :invalid="$errors->has('branch_pattern')" class="font-mono" />
                <p class="mt-1 text-xs text-fg-muted">
                    Use <code>{task}</code> (task number), <code>{slug}</code> (from the title), <code>{issue}</code> (GitHub issue number) or <code>{jira}</code> (Jira ticket key, for tickets imported from Jira).
                    For example <code>feature/{jira}-{slug}</code>. Empty placeholders are dropped, a task with none to fill in uses its number and title instead, and Pilot adds <code>-2</code> if a branch already exists.
                </p>
                <x-lifna::field-error :messages="$errors->get('branch_pattern')" />
            </div>

            <div>
                <div class="mb-1.5 flex flex-wrap items-center justify-between gap-x-3">
                    <x-lifna::label for="base_branch" class="!mb-0">Base branch</x-lifna::label>
                    @include('projects.repositories.partials.setting-source', ['setting' => 'base_branch'])
                </div>
                <x-lifna::input id="base_branch" name="base_branch" :value="old('base_branch', $repository->base_branch)" maxlength="200"
                    :placeholder="$repository->default_branch" :invalid="$errors->has('base_branch')" class="font-mono" />
                <p class="mt-1 text-xs text-fg-muted">Pull requests target this branch. Leave empty to use the repository's default, <code>{{ $repository->default_branch }}</code>.</p>
                <x-lifna::field-error :messages="$errors->get('base_branch')" />
            </div>

            <fieldset>
                <legend class="mb-1 block text-sm font-medium text-fg-muted">Open pull requests as</legend>
                <div class="flex flex-wrap gap-4 text-sm text-fg-muted">
                    <x-lifna::radio name="open_as_draft" value="1" :checked="(string) old('open_as_draft', (int) $repository->open_as_draft) === '1'" label="Draft" />
                    <x-lifna::radio name="open_as_draft" value="0" :checked="(string) old('open_as_draft', (int) $repository->open_as_draft) === '0'" label="Ready for review" />
                </div>
                <p class="mt-1 text-xs text-fg-muted">Either way, Pilot never merges. A person reviews and merges in GitHub.</p>
            </fieldset>

            <div>
                <div class="mb-1.5 flex flex-wrap items-center justify-between gap-x-3">
                    <x-lifna::label for="pr_title_format" class="!mb-0">Pull request title format</x-lifna::label>
                    @include('projects.repositories.partials.setting-source', ['setting' => 'pr_title_format'])
                </div>
                <x-lifna::input id="pr_title_format" name="pr_title_format" :value="old('pr_title_format', $repository->pr_title_format)" maxlength="120"
                    :placeholder="\App\Services\Repositories\BranchNamer::DEFAULT_TITLE_FORMAT" :invalid="$errors->has('pr_title_format')" class="font-mono" />
                <p class="mt-1 text-xs text-fg-muted">Use <code>{title}</code> plus <code>{task}</code>, <code>{issue}</code> or <code>{jira}</code>, for example <code>{jira}: {title}</code>.</p>
                <x-lifna::field-error :messages="$errors->get('pr_title_format')" />
            </div>

            <div>
                <div class="mb-1.5 flex flex-wrap items-center justify-between gap-x-3">
                    <x-lifna::label for="workflow_id" class="!mb-0">Workflow</x-lifna::label>
                    @include('projects.repositories.partials.setting-source', ['setting' => 'workflow_id'])
                </div>
                <x-lifna::select id="workflow_id" name="workflow_id" class="max-w-sm">
                    <option value="">Team default ({{ $defaultWorkflow->name }})</option>
                    @foreach ($workflows->where('is_default', false) as $workflow)
                        <option value="{{ $workflow->id }}" @selected((string) old('workflow_id', $repository->workflow_id) === (string) $workflow->id)>{{ $workflow->name }}</option>
                    @endforeach
                </x-lifna::select>
                <p class="mt-1 text-xs text-fg-muted">
                    Sets UAT and what Pilot does on its own once a pull request is open. New tasks follow it; tasks already under way keep the rules they started with.
                    <a href="{{ route('settings.workflows') }}" class="font-medium text-accent-fg hover:underline">Manage workflows</a>
                </p>
                <x-lifna::field-error :messages="$errors->get('workflow_id')" />
            </div>

            <fieldset>
                <legend class="mb-1 block text-sm font-medium text-fg-muted">When a pull request is merged</legend>
                <label class="inline-flex items-start gap-2 text-sm text-fg-muted">
                    <input type="hidden" name="close_issue_on_merge" value="0">
                    <input type="checkbox" name="close_issue_on_merge" value="1" @checked(old('close_issue_on_merge', $repository->close_issue_on_merge)) class="mt-0.5 h-4 w-4 flex-shrink-0 rounded-[4px] border-line-control bg-surface text-accent transition-colors focus:ring-2 focus:ring-accent/25 focus:ring-offset-0">
                    <span>Close the GitHub issue it came from. Pilot writes <code>Closes #12</code> in the pull request, so GitHub closes the issue when a person merges. Turned off, Pilot writes <code>Refs #12</code> and the issue stays open.</span>
                </label>
                <p class="mt-1 text-xs text-fg-muted">Either way, the task is marked done and leaves the sidebar once the pull request merges.</p>
            </fieldset>

            <div class="flex items-center gap-2">
                <x-lifna::button icon="lucide:check">Save settings</x-lifna::button>
            </div>
        </form>
    </x-lifna::card>

    {{-- Outside the form above, because forms can't nest. Each button there names its own form here. --}}
    @foreach ($own as $setting => $fact)
        @if ($fact['own'])
            <form id="restore-{{ $setting }}" method="POST" action="{{ route('projects.repositories.settings.restore', [$project, $repository, $setting]) }}" hidden>
                @csrf
                @method('DELETE')
            </form>
        @endif
    @endforeach

    <x-lifna::card :level="2" title="Tickets, previews and logs" padding="p-0" data-shared-settings
        subtitle="These are set for each repository on the Repository defaults page, beside the team's connections.">
        <dl class="divide-y divide-line border-t border-line">
            @foreach ($shared as $fact)
                <div class="flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-3 text-sm sm:px-5">
                    <dt class="w-full flex-shrink-0 text-fg-muted sm:w-36">{{ $fact['label'] }}</dt>
                    <dd class="min-w-0 flex-[1_1_10rem]">
                        <span @class(['[overflow-wrap:anywhere]', 'text-fg' => $fact['value'] !== null, 'text-fg-muted' => $fact['value'] === null])>{{ $fact['value'] ?? 'Not configured' }}</span>
                        @if ($fact['source'])<span class="text-xs text-fg-muted">· {{ $fact['source'] }}</span>@endif
                    </dd>
                    <dd><x-lifna::link :href="$fact['section'] === 'jira' ? route('settings.jira') : route('projects.settings', $project).'#'.$fact['section']">{{ $fact['value'] === null ? 'Set up' : 'Change' }}<span class="sr-only"> {{ $fact['label'] }}</span></x-lifna::link></dd>
                </div>
            @endforeach
        </dl>
    </x-lifna::card>

    <x-lifna::card :level="2" title="Remove from Pilot" subtitle="Pilot stops working on this repository. Nothing changes in the repository itself.">
        <form method="POST" action="{{ route('projects.repositories.destroy', [$project, $repository]) }}" data-confirm="Remove {{ $repository->full_name }} from Pilot? Nothing changes in the repository itself.">
            @csrf
            @method('DELETE')
            <x-lifna::button variant="secondary" size="sm" icon="lucide:trash-2">Remove repository</x-lifna::button>
        </form>
    </x-lifna::card>
    </div>
</x-repository-workspace>
