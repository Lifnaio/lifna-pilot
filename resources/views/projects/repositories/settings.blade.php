<x-layouts.app :title="'Settings · '.$repository->full_name">
    <x-lifna::page-header title="Repository settings" :subtitle="$repository->full_name" icon="lucide:settings-2"
        :breadcrumbs="[['label' => 'Projects', 'url' => route('projects.index')], ['label' => $project->name, 'url' => route('projects.show', $project)], ['label' => $repository->full_name]]" />

    <x-lifna::card class="max-w-3xl" title="Branches and pull requests" subtitle="How Pilot names branches and opens pull requests when a plan is approved.">
        <form method="POST" action="{{ route('projects.repositories.settings.update', [$project, $repository]) }}" class="space-y-5">
            @csrf
            @method('PUT')

            <div>
                <x-lifna::label for="branch_pattern">Branch name pattern</x-lifna::label>
                <x-lifna::input id="branch_pattern" name="branch_pattern" :value="old('branch_pattern', $repository->branch_pattern)" maxlength="120"
                    :placeholder="\App\Services\Repositories\BranchNamer::DEFAULT_BRANCH_PATTERN" :invalid="$errors->has('branch_pattern')" class="font-mono" />
                <p class="mt-1 text-xs text-slate-500">
                    Use <code>{task}</code> (task number), <code>{slug}</code> (from the title), <code>{issue}</code> (GitHub issue number) or <code>{jira}</code> (Jira ticket key, for tickets imported from Jira).
                    For example <code>feature/{jira}-{slug}</code>. Empty placeholders are dropped, and Pilot adds <code>-2</code> if a branch already exists.
                </p>
                <x-lifna::field-error :messages="$errors->get('branch_pattern')" />
            </div>

            <div>
                <x-lifna::label for="base_branch">Base branch</x-lifna::label>
                <x-lifna::input id="base_branch" name="base_branch" :value="old('base_branch', $repository->base_branch)" maxlength="200"
                    :placeholder="$repository->default_branch" :invalid="$errors->has('base_branch')" class="font-mono" />
                <p class="mt-1 text-xs text-slate-500">Pull requests target this branch. Leave empty to use the repository's default, <code>{{ $repository->default_branch }}</code>.</p>
                <x-lifna::field-error :messages="$errors->get('base_branch')" />
            </div>

            <fieldset>
                <legend class="mb-1 block text-sm font-medium text-slate-700">Open pull requests as</legend>
                <div class="flex flex-wrap gap-4 text-sm text-slate-700">
                    <label class="inline-flex items-center gap-2"><input type="radio" name="open_as_draft" value="1" @checked((string) old('open_as_draft', (int) $repository->open_as_draft) === '1') class="text-purple-700 focus:ring-purple-700"> Draft</label>
                    <label class="inline-flex items-center gap-2"><input type="radio" name="open_as_draft" value="0" @checked((string) old('open_as_draft', (int) $repository->open_as_draft) === '0') class="text-purple-700 focus:ring-purple-700"> Ready for review</label>
                </div>
                <p class="mt-1 text-xs text-slate-500">Either way, Pilot never merges. A person reviews and merges in GitHub.</p>
            </fieldset>

            <div>
                <x-lifna::label for="pr_title_format">Pull request title format</x-lifna::label>
                <x-lifna::input id="pr_title_format" name="pr_title_format" :value="old('pr_title_format', $repository->pr_title_format)" maxlength="120"
                    :placeholder="\App\Services\Repositories\BranchNamer::DEFAULT_TITLE_FORMAT" :invalid="$errors->has('pr_title_format')" class="font-mono" />
                <p class="mt-1 text-xs text-slate-500">Use <code>{title}</code> plus <code>{task}</code>, <code>{issue}</code> or <code>{jira}</code>, for example <code>{jira}: {title}</code>.</p>
                <x-lifna::field-error :messages="$errors->get('pr_title_format')" />
            </div>

            <div>
                <x-lifna::label for="workflow_id">Workflow</x-lifna::label>
                <select id="workflow_id" name="workflow_id" class="block w-full max-w-sm rounded-lg border-slate-300 text-sm shadow-sm focus:border-purple-700 focus:ring-purple-700">
                    <option value="">Team default ({{ $defaultWorkflow->name }})</option>
                    @foreach ($workflows->where('is_default', false) as $workflow)
                        <option value="{{ $workflow->id }}" @selected((string) old('workflow_id', $repository->workflow_id) === (string) $workflow->id)>{{ $workflow->name }}</option>
                    @endforeach
                </select>
                <p class="mt-1 text-xs text-slate-500">
                    Sets UAT and what Pilot does on its own once a pull request is open. New tasks follow it; tasks already under way keep the rules they started with.
                    <a href="{{ route('settings.workflows') }}" class="font-medium text-purple-700 hover:underline">Manage workflows</a>
                </p>
                <x-lifna::field-error :messages="$errors->get('workflow_id')" />
            </div>

            <fieldset>
                <legend class="mb-1 block text-sm font-medium text-slate-700">When a pull request is merged</legend>
                <label class="inline-flex items-start gap-2 text-sm text-slate-700">
                    <input type="hidden" name="close_issue_on_merge" value="0">
                    <input type="checkbox" name="close_issue_on_merge" value="1" @checked(old('close_issue_on_merge', $repository->close_issue_on_merge)) class="mt-0.5 rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                    <span>Close the GitHub issue it came from. Pilot writes <code>Closes #12</code> in the pull request, so GitHub closes the issue when a person merges. Turned off, Pilot writes <code>Refs #12</code> and the issue stays open.</span>
                </label>
                <p class="mt-1 text-xs text-slate-500">Either way, the task is marked done and leaves the sidebar once the pull request merges.</p>
            </fieldset>

            <div class="flex items-center gap-2">
                <x-lifna::button icon="lucide:check">Save settings</x-lifna::button>
                <x-lifna::button variant="ghost" :href="route('projects.show', $project)">Back to project</x-lifna::button>
            </div>
        </form>
    </x-lifna::card>

    <p class="mt-4 max-w-3xl text-sm text-slate-600" data-integrations-moved>
        Tickets, preview sites, site watching and error logs for this repository are in
        <a href="{{ route('projects.settings', $project) }}" class="font-medium text-purple-700 hover:underline">{{ $project->name }} settings</a>.
    </p>
</x-layouts.app>
