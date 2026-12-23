<x-layouts.app :title="'Settings · '.$repository->full_name">
    <x-lifna::page-header title="Repository settings" :subtitle="$repository->full_name" icon="lucide:settings-2"
        :breadcrumbs="[['label' => 'Repositories', 'url' => route('repositories.index')], ['label' => $repository->full_name]]" />

    <x-lifna::card :level="2" class="max-w-3xl" title="Branches and pull requests" subtitle="How Pilot names branches and opens pull requests when a plan is approved.">
        <form method="POST" action="{{ route('projects.repositories.settings.update', [$project, $repository]) }}" class="space-y-5">
            @csrf
            @method('PUT')

            <div>
                <x-lifna::label for="branch_pattern">Branch name pattern</x-lifna::label>
                <x-lifna::input id="branch_pattern" name="branch_pattern" :value="old('branch_pattern', $repository->branch_pattern)" maxlength="120"
                    :placeholder="\App\Services\Repositories\BranchNamer::DEFAULT_BRANCH_PATTERN" :invalid="$errors->has('branch_pattern')" class="font-mono" />
                <p class="mt-1 text-xs text-fg-muted">
                    Use <code>{task}</code> (task number), <code>{slug}</code> (from the title), <code>{issue}</code> (GitHub issue number) or <code>{jira}</code> (Jira ticket key, for tickets imported from Jira).
                    For example <code>feature/{jira}-{slug}</code>. Empty placeholders are dropped, and Pilot adds <code>-2</code> if a branch already exists.
                </p>
                <x-lifna::field-error :messages="$errors->get('branch_pattern')" />
            </div>

            <div>
                <x-lifna::label for="base_branch">Base branch</x-lifna::label>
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
                <x-lifna::label for="pr_title_format">Pull request title format</x-lifna::label>
                <x-lifna::input id="pr_title_format" name="pr_title_format" :value="old('pr_title_format', $repository->pr_title_format)" maxlength="120"
                    :placeholder="\App\Services\Repositories\BranchNamer::DEFAULT_TITLE_FORMAT" :invalid="$errors->has('pr_title_format')" class="font-mono" />
                <p class="mt-1 text-xs text-fg-muted">Use <code>{title}</code> plus <code>{task}</code>, <code>{issue}</code> or <code>{jira}</code>, for example <code>{jira}: {title}</code>.</p>
                <x-lifna::field-error :messages="$errors->get('pr_title_format')" />
            </div>

            <div>
                <x-lifna::label for="workflow_id">Workflow</x-lifna::label>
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
                <x-lifna::button variant="ghost" :href="route('repositories.index')">Back to repositories</x-lifna::button>
            </div>
        </form>
    </x-lifna::card>

    @if (\App\Services\Monitoring\Monitoring::enabled())
        <p class="mt-4 max-w-3xl text-sm text-fg-muted">What Pilot monitors here is set under <a href="{{ route('settings.monitoring', ['repository' => $repository->id]) }}" class="font-medium text-accent-fg hover:underline">Monitoring for this repository</a>.</p>
    @endif

    <p class="mt-4 max-w-3xl text-sm text-fg-muted" data-integrations-moved>
        Jira, preview sites, site watching and error logs for this repository are set with the
        <a href="{{ route('settings.defaults') }}" class="font-medium text-accent-fg hover:underline">repository defaults</a>, where each repository can have its own.
    </p>
</x-layouts.app>
