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

    <x-lifna::card class="mt-6 max-w-3xl" title="Tickets" :subtitle="'Which of this repository\'s '.$repository->providerName().' issues appear on the Tickets tab to pick up.'" data-ticket-settings>
        <form method="POST" action="{{ route('projects.repositories.tickets', [$project, $repository]) }}" class="space-y-5">
            @csrf
            @method('PUT')
            <fieldset>
                <legend class="mb-1 block text-sm font-medium text-slate-700">{{ $repository->providerName() }} issues</legend>
                <div class="flex flex-wrap gap-4 text-sm text-slate-700">
                    <label class="inline-flex items-center gap-2"><input type="radio" name="show_issues" value="1" @checked((string) old('show_issues', (int) $repository->show_issues) === '1') class="text-purple-700 focus:ring-purple-700"> Show open issues</label>
                    <label class="inline-flex items-center gap-2"><input type="radio" name="show_issues" value="0" @checked((string) old('show_issues', (int) $repository->show_issues) === '0') class="text-purple-700 focus:ring-purple-700"> Don't show issues from this repository</label>
                </div>
            </fieldset>
            <div>
                <x-lifna::label for="issue_labels">Only issues with these labels</x-lifna::label>
                <x-lifna::input id="issue_labels" name="issue_labels" :value="old('issue_labels', implode(', ', $repository->issueLabels()))" maxlength="1000" placeholder="For example Needs work, pilot" :invalid="$errors->has('issue_labels')" />
                <x-lifna::field-error :messages="$errors->get('issue_labels')" />
                <p class="mt-1 text-xs text-slate-500">Separate labels with commas. An issue must have all of them. Leave empty for every open issue. The label filter on the Tickets tab narrows this further.</p>
            </div>
            <x-lifna::button icon="lucide:check">Save ticket settings</x-lifna::button>
        </form>
    </x-lifna::card>
    @foreach ($hostingProviders as $key => $provider)
        <x-lifna::card class="mt-6 max-w-3xl" :title="'Preview sites on '.$provider->name()" subtitle="Link the project that deploys this repository, and each task shows the preview environment for its branch or pull request.">
            @if (! $hostingConnections->has($key))
                <p class="text-sm text-slate-600">
                    {{ $provider->name() }} isn't connected for this team yet.
                    @can('manageIntegrations', $project->organisation)
                        <a href="{{ route('settings.hosting') }}" class="font-medium text-purple-700 hover:underline">Connect it in Hosting settings</a>.
                    @else
                        Ask an owner or admin to connect it in Hosting settings.
                    @endcan
                </p>
            @else
                <form method="POST" action="{{ route('projects.repositories.hosting', [$project, $repository]) }}" class="space-y-4">
                    @csrf
                    @method('PUT')
                    <input type="hidden" name="provider" value="{{ $key }}">
                    <div>
                        <x-lifna::label for="site_id-{{ $key }}">{{ $provider->name() }} project ID</x-lifna::label>
                        <x-lifna::input id="site_id-{{ $key }}" name="site_id" maxlength="64" spellcheck="false" class="font-mono"
                            :value="old('site_id', $repository->hosting_provider === $key ? $repository->hosting_site_id : '')" :invalid="$errors->has('site_id')" />
                        <x-lifna::field-error :messages="$errors->get('site_id')" />
                        @if ($repository->hosting_provider === $key && $repository->hosting_site_name)
                            <p class="mt-1 text-xs text-slate-600">Linked to <span class="font-medium">{{ $repository->hosting_site_name }}</span>.</p>
                        @endif
                        <p class="mt-1 text-xs text-slate-500">
                            @if ($key === 'upsun')
                                The ID is in the project's address in the Upsun Console, or run <code>upsun project:info id</code>.
                            @elseif ($key === 'vallic')
                                Use the project's machine name, as in the console address or <code>vallic.yaml</code>, or its number. Vallic Cloud has no pull request environments, so Pilot shows the development environment that tracks the task's branch.
                            @elseif ($key === 'lifna')
                                Use the site's slug, as in its Lifna address: <code>/sites/your-site</code>.
                            @endif
                            Leave it empty and save to unlink.
                        </p>
                    </div>
                    <x-lifna::button variant="secondary" icon="lucide:link">Save link</x-lifna::button>
                </form>
            @endif
        </x-lifna::card>
    @endforeach

    <x-lifna::card class="mt-6 max-w-3xl" title="Watch the live site" subtitle="Pilot checks the production site every 15 minutes and raises problems early, such as memory or disk filling up, more errors, or slower pages." data-site-watch>
        @if (! $canWatchSite)
            @if ($repository->hosting_site_id && ($linkedProvider = $hostingProviders[$repository->hosting_provider] ?? null))
                <p class="text-sm text-slate-600">Pilot can't read live site numbers from {{ $linkedProvider->name() }} yet. Link this repository to an Upsun project to watch its site.</p>
            @else
                <p class="text-sm text-slate-600">Link this repository to an Upsun project above first. Pilot reads the site's numbers with the same read-only token.</p>
            @endif
        @else
            <form method="POST" action="{{ route('projects.repositories.watch', [$project, $repository]) }}" class="space-y-5">
                @csrf
                @method('PUT')
                <fieldset>
                    <legend class="mb-1 block text-sm font-medium text-slate-700">Site watching</legend>
                    <div class="flex flex-wrap gap-4 text-sm text-slate-700">
                        <label class="inline-flex items-center gap-2"><input type="radio" name="watch_site" value="1" @checked((string) old('watch_site', (int) $repository->watch_site) === '1') class="text-purple-700 focus:ring-purple-700"> On</label>
                        <label class="inline-flex items-center gap-2"><input type="radio" name="watch_site" value="0" @checked((string) old('watch_site', (int) $repository->watch_site) === '0') class="text-purple-700 focus:ring-purple-700"> Off</label>
                    </div>
                    <x-lifna::field-error :messages="$errors->get('watch_site')" />
                </fieldset>
                <div>
                    <x-lifna::label for="watch_log_level">Log entries that count</x-lifna::label>
                    <select id="watch_log_level" name="watch_log_level" class="block w-full max-w-sm rounded-lg border-slate-300 text-sm shadow-sm focus:border-purple-700 focus:ring-purple-700">
                        <option value="warning" @selected(old('watch_log_level', $repository->watch_log_level) === 'warning')>Warnings and above</option>
                        <option value="error" @selected(old('watch_log_level', $repository->watch_log_level) === 'error')>Errors and above</option>
                        <option value="critical" @selected(old('watch_log_level', $repository->watch_log_level) === 'critical')>Critical only</option>
                    </select>
                    <p class="mt-1 text-xs text-slate-500">Pilot only counts log entries; it doesn't read or keep what they say.</p>
                </div>
                <div>
                    <x-lifna::label for="watch_sensitivity">Sensitivity</x-lifna::label>
                    <select id="watch_sensitivity" name="watch_sensitivity" class="block w-full max-w-sm rounded-lg border-slate-300 text-sm shadow-sm focus:border-purple-700 focus:ring-purple-700">
                        <option value="low" @selected(old('watch_sensitivity', $repository->watch_sensitivity) === 'low')>Low: only clear problems</option>
                        <option value="normal" @selected(old('watch_sensitivity', $repository->watch_sensitivity) === 'normal')>Normal</option>
                        <option value="high" @selected(old('watch_sensitivity', $repository->watch_sensitivity) === 'high')>High: raise problems earlier</option>
                    </select>
                    <p class="mt-1 text-xs text-slate-500">Normal raises memory or CPU above 85 to 90% of the limit, disk 80% full or full within 14 days, 2% of requests failing, errors at three times the usual rate, and pages twice as slow as usual and over a second.</p>
                </div>
                @if ($repository->watch_checked_at)
                    <p @class(['text-xs', 'text-red-700' => $repository->watch_error, 'text-slate-500' => ! $repository->watch_error])>
                        Last checked {{ $repository->watch_checked_at->diffForHumans() }}{{ $repository->watch_error ? ': '.$repository->watch_error : '.' }}
                    </p>
                @endif
                <x-lifna::button icon="lucide:check">Save site watching</x-lifna::button>
            </form>
        @endif
    </x-lifna::card>
    @foreach ($logProviders as $key => $provider)
        @php($on = $repository->log_provider === $key)
        <x-lifna::card class="mt-6 max-w-3xl" :title="'Error logs on '.$provider->name()" subtitle="Let the agent search this site's errors while it plans, so it can find the cause of a bug.">
            @if (! $logConnections->has($key))
                <p class="text-sm text-slate-600">
                    {{ $provider->name() }} isn't connected for this team yet.
                    @can('manageIntegrations', $project->organisation)
                        <a href="{{ route('settings.logs') }}" class="font-medium text-purple-700 hover:underline">Add a token in Logs settings</a>.
                    @else
                        Ask an owner or admin to add a token in Logs settings.
                    @endcan
                </p>
            @else
                <x-lifna::alert tone="info" class="mb-4">
                    When this is on, matching log lines are sent to the team's AI provider during live replies. Pilot masks email addresses, IP addresses, tokens, passwords, query strings, card and phone numbers and long ids first, sends at most a few searches of up to 20 grouped errors per reply, and never stores log text. Every search is on the audit trail.
                </x-lifna::alert>
                <form method="POST" action="{{ route('projects.repositories.logs', [$project, $repository]) }}" class="space-y-4">
                    @csrf
                    @method('PUT')
                    <input type="hidden" name="provider" value="{{ $key }}">
                    <input type="hidden" name="enabled" value="1">
                    <div>
                        <x-lifna::label for="log_scope-{{ $key }}">Which logs belong to this site</x-lifna::label>
                        <x-lifna::input id="log_scope-{{ $key }}" name="log_scope" maxlength="500" spellcheck="false" class="font-mono" required
                            placeholder="For example type:drupal AND env:production"
                            :value="old('log_scope', $on ? $repository->log_scope : '')" :invalid="$errors->has('log_scope')" />
                        <x-lifna::field-error :messages="$errors->get('log_scope')" />
                        <p class="mt-1 text-xs text-slate-500">A {{ $provider->name() }} search, as you would type it in its search bar. The agent only ever sees logs that match it.</p>
                    </div>
                    <div>
                        <x-lifna::label for="log_errors-{{ $key }}">What counts as an error</x-lifna::label>
                        <x-lifna::input id="log_errors-{{ $key }}" name="log_errors" maxlength="500" spellcheck="false" class="font-mono"
                            :value="old('log_errors', $on ? $repository->log_errors : \App\Services\Logs\LogSearch::DEFAULT_ERRORS)" :invalid="$errors->has('log_errors')" />
                        <x-lifna::field-error :messages="$errors->get('log_errors')" />
                        <p class="mt-1 text-xs text-slate-500">The default matches the usual level fields. Change it if your logs mark errors another way.</p>
                    </div>
                    <div class="flex flex-wrap gap-3">
                        <x-lifna::button variant="secondary" icon="lucide:check">{{ $on ? 'Save filters' : 'Turn on log search' }}</x-lifna::button>
                    </div>
                </form>
                @if ($on)
                    <form method="POST" action="{{ route('projects.repositories.logs', [$project, $repository]) }}" class="mt-3">
                        @csrf
                        @method('PUT')
                        <input type="hidden" name="provider" value="{{ $key }}">
                        <input type="hidden" name="enabled" value="0">
                        <x-lifna::button variant="ghost" icon="lucide:circle-off">Turn off log search</x-lifna::button>
                    </form>
                @endif
            @endif
        </x-lifna::card>
    @endforeach
</x-layouts.app>
