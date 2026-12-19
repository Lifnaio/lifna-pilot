<x-layouts.app :title="$task->title">
    <x-lifna::page-header :title="$task->title" :subtitle="$task->repository?->full_name ?? 'No repository'" icon="lucide:message-square-text"
        :breadcrumbs="[['label' => 'Projects', 'url' => route('projects.index')], ['label' => $project->name, 'url' => route('projects.show', $project)], ['label' => $task->title]]" />

    <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_16rem]">
        <div class="space-y-6">
            @if ($task->isArchived())
                <div class="flex flex-wrap items-center gap-3 rounded-xl border border-slate-200 bg-slate-50 px-4 py-3" data-archived>
                    <iconify-icon icon="lucide:archive" class="text-xl text-slate-500"></iconify-icon>
                    <div class="min-w-0 flex-1 text-sm">
                        <p class="font-medium text-slate-900">Archived {{ $task->archived_at->diffForHumans() }}</p>
                        <p class="text-slate-600">It's out of the task list, the sidebar and reminder emails. Everything here is kept.</p>
                    </div>
                    @if ($canArchive)
                        <form method="POST" action="{{ route('projects.tasks.restore', [$project, $task]) }}">
                            @csrf
                            @method('DELETE')
                            <x-lifna::button type="submit" size="sm" variant="secondary" icon="lucide:archive-restore">Restore</x-lifna::button>
                        </form>
                    @endif
                </div>
            @endif

            @if ($task->isWaitingForPickup())
                <div class="flex flex-wrap items-center gap-3 rounded-xl border border-purple-200 bg-purple-50 px-4 py-3" data-planned-ahead>
                    <iconify-icon icon="{{ $task->needs_design !== null ? 'lucide:pen-tool' : 'lucide:moon' }}" class="text-xl text-purple-700"></iconify-icon>
                    <div class="min-w-0 flex-1 text-sm">
                        <p class="font-medium text-slate-900">{{ $task->needs_design !== null ? 'Needs design before it can be planned' : 'Planned ahead overnight' }}</p>
                        <p class="text-slate-600">Nobody has picked this ticket up yet. Whoever does gets this {{ $task->needs_design !== null ? 'note' : 'plan' }} and can carry on from here.</p>
                    </div>
                    @if ($canPickUp && $task->repository)
                        <form method="POST" action="{{ route('projects.jira.store', $project) }}">
                            @csrf
                            <input type="hidden" name="repository_id" value="{{ $task->repository->id }}">
                            <input type="hidden" name="key" value="{{ $task->external_id }}">
                            <x-lifna::button size="sm" icon="lucide:hand">Pick up</x-lifna::button>
                        </form>
                    @endif
                </div>
            @endif

            @include('tasks.partials.chat')

            @if ($canChat)
                <form id="composer" method="POST" action="{{ route('projects.tasks.messages.store', [$project, $task]) }}" enctype="multipart/form-data" data-chat-composer
                    data-max-images="{{ config('pilot.chat_images.per_message') }}" data-max-bytes="{{ config('pilot.chat_images.max_bytes') }}"
                    @class(['rounded-2xl bg-white p-2 shadow-lg ring-1 ring-slate-200 data-[dragging]:ring-2 data-[dragging]:ring-purple-400', 'sticky bottom-4' => ! $openQuestions])>
                    @csrf
                    <template data-sending-template>
                        <div class="flex scroll-mb-48 gap-3" data-sending-message>
                            <x-avatar :user="auth()->user()" class="h-8 w-8 rounded-full bg-purple-100 text-xs font-semibold text-purple-800" />
                            <div class="min-w-0 flex-1">
                                <p class="text-xs text-slate-500"><span class="font-medium text-slate-700">{{ auth()->user()->name }}</span> · <span class="inline-flex items-center gap-1"><iconify-icon icon="lucide:loader-circle" class="animate-spin"></iconify-icon> Sending…</span></p>
                                <div class="mt-1 whitespace-pre-line rounded-2xl rounded-tl-sm bg-white px-4 py-3 text-sm text-slate-800 shadow-sm ring-1 ring-slate-200" data-sending-body></div>
                                <div class="mt-2 flex flex-wrap gap-2 empty:hidden" data-sending-images></div>
                            </div>
                        </div>
                    </template>
                    <label for="body" class="sr-only">Message the agent</label>
                    <textarea id="body" name="body" rows="2" maxlength="20000" placeholder="{{ $openQuestions ? 'Or reply in your own words…' : 'Reply to the agent, paste a screenshot, or type @ to bring in a teammate…' }}" data-submit-on-enter
                        data-mention-people='@json($mentionPeople)'
                        class="block w-full resize-none border-0 text-sm focus:ring-0">{{ old('body') }}</textarea>
                    <input type="file" name="images[]" id="chat-images" accept="image/png,image/jpeg,image/gif,image/webp" multiple class="sr-only" data-chat-images>
                    <ul class="flex flex-wrap gap-2 px-2 empty:hidden" data-chat-image-previews></ul>
                    @php($composerError = session('composer_error') ?? ($errors->first('body') ?: ($errors->first('images') ?: $errors->first('images.*'))))
                    <p @class(['px-2 pt-1 text-xs text-red-700', 'hidden' => ! $composerError]) data-chat-image-error role="alert">{{ $composerError }}</p>
                    <div class="flex items-center justify-between gap-2 px-1 pb-0.5" data-composer-bar>
                        <div class="flex min-w-0 items-center gap-2">
                            <label for="chat-images" class="inline-flex h-8 w-8 flex-shrink-0 cursor-pointer items-center justify-center rounded-lg text-slate-500 hover:bg-slate-100 hover:text-slate-900" title="Attach screenshots. You can also paste or drop them here.">
                                <iconify-icon icon="lucide:image-plus" class="text-lg" aria-hidden="true"></iconify-icon>
                                <span class="sr-only">Attach screenshots</span>
                            </label>
                            @if ($collaborators->isNotEmpty())
                                @php($people = collect([$task->creator])->concat($collaborators)->filter()->values())
                                @php($peopleNames = Arr::join($collaborators->pluck('name')->prepend($task->creator?->name ?? 'A former member')->all(), ', ', ' and '))
                                <span class="flex flex-shrink-0 -space-x-1.5" title="Working on this: {{ $peopleNames }}" data-composer-people>
                                    @foreach ($people->take(4) as $person)
                                        <x-avatar :user="$person" class="h-6 w-6 rounded-full bg-slate-100 text-[10px] font-semibold text-slate-700 ring-2 ring-white" aria-hidden="true" data-composer-person />
                                    @endforeach
                                    @if ($people->count() > 4)
                                        <span class="flex h-6 w-6 items-center justify-center rounded-full bg-slate-100 text-[10px] font-semibold text-slate-600 ring-2 ring-white" aria-hidden="true">+{{ $people->count() - 4 }}</span>
                                    @endif
                                    <span class="sr-only">Working on this: {{ $peopleNames }}</span>
                                </span>
                            @endif
                            <p class="hidden truncate text-xs text-slate-400 md:block" data-composer-hint>Enter to send, Shift+Enter for a new line</p>
                        </div>
                        <div class="flex flex-shrink-0 items-center gap-1">
                            @if ($canShare && $shareCandidates->isNotEmpty())
                                @include('tasks.partials.add-person')
                            @endif
                            @if ($canFixAndPush)
                                {{-- The agent's plan for this message is approved as the sender and pushed to the pull request (A35). --}}
                                @php($checks = in_array($task->checks_state, [\App\Models\Task::CHECKS_PASSING, \App\Models\Task::CHECKS_FAILING], true) ? $task->checks_state : null)
                                <x-lifna::button size="sm" :variant="match ($checks) { 'passing' => 'primary', 'failing' => 'danger', default => 'secondary' }" icon="lucide:git-commit-horizontal" name="fix_and_push" value="1"
                                    @class(['!bg-emerald-600 !shadow-emerald-900/15 hover:!bg-emerald-700' => $checks === 'passing'])
                                    title="{{ match ($checks) { 'passing' => 'Checks passed on pull request #'.$task->pull_request_number.'. ', 'failing' => 'Checks failed on pull request #'.$task->pull_request_number.'. Press with nothing typed to have them fixed. ', default => '' } }}Pilot plans the change and pushes it to pull request #{{ $task->pull_request_number }} without waiting for approval"
                                    data-fix-and-push data-fix-and-push-checks="{{ $checks ?? 'unknown' }}">Fix and push</x-lifna::button>
                            @endif
                            <x-lifna::button size="sm" icon="lucide:send" data-send>Send</x-lifna::button>
                        </div>
                    </div>
                </form>
                @if ($canShare)
                    @foreach ($shareCandidates as $candidate)
                        <form id="add-person-{{ $candidate->id }}" method="POST" action="{{ route('projects.tasks.collaborators.store', [$project, $task]) }}" class="hidden">
                            @csrf
                            <input type="hidden" name="user_id" value="{{ $candidate->id }}">
                            <input type="hidden" name="from" value="chat">
                        </form>
                    @endforeach
                @endif
            @elseif (! $task->isWaitingForPickup())
                <p class="text-sm text-slate-500">You can follow this task. Owners, admins, developers and reviewers added to it can chat with the agent.</p>
            @endif
        </div>

        <aside class="space-y-4">
            @include('tasks.partials.progress')
            @include('tasks.partials.people')
            @if ($task->source === \App\Models\Task::SOURCE_JIRA)
                @include('tasks.partials.ticket-files')
            @endif
            @include('tasks.partials.preview')
            @include('tasks.partials.live-site')
            <x-lifna::card title="Details">
                <dl class="space-y-3 text-sm">
                    @if ($task->pull_request_url)
                        <div><dt class="text-xs text-slate-500">{{ $task->repository?->isGitLab() ? 'Merge request' : 'Pull request' }}</dt><dd><a href="{{ $task->pull_request_url }}" class="inline-flex items-center gap-1 font-medium text-purple-700 hover:underline" target="_blank" rel="noopener"><iconify-icon icon="lucide:git-pull-request"></iconify-icon> {{ $task->repository?->isGitLab() ? '!' : '#' }}{{ $task->pull_request_number }}</a></dd></div>
                    @endif
                    <div><dt class="text-xs text-slate-500">Source</dt><dd class="text-slate-800">
                        @if ($task->external_url)
                            <a href="{{ $task->external_url }}" class="inline-flex items-center gap-1 font-medium text-purple-700 hover:underline" target="_blank" rel="noopener"><iconify-icon icon="lucide:circle-dot"></iconify-icon> {{ $task->sourceLabel() }}</a>
                        @else
                            {{ $task->sourceLabel() }}
                        @endif
                        @if ($ticketDestinations['options'] !== [])
                            @php($onlyChoice = count($ticketDestinations['options']) === 1 ? array_key_first($ticketDestinations['options']) : null)
                            <form method="POST" action="{{ route('projects.tasks.ticket', [$project, $task]) }}" class="mt-2 space-y-2" data-create-ticket>
                                @csrf
                                @if ($onlyChoice)
                                    <input type="hidden" name="destination" value="{{ $onlyChoice }}">
                                @else
                                    <label for="ticket-destination" class="sr-only">Where to create the ticket</label>
                                    <select id="ticket-destination" name="destination" required class="block w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-purple-700 focus:ring-purple-700">
                                        @foreach ($ticketDestinations['options'] as $value => $label)
                                            <option value="{{ $value }}">{{ $label }}</option>
                                        @endforeach
                                    </select>
                                @endif
                                <x-lifna::button type="submit" size="sm" variant="secondary" icon="lucide:ticket-plus">{{ $onlyChoice ? 'Create '.$ticketDestinations['options'][$onlyChoice] : 'Create ticket' }}</x-lifna::button>
                                @error('ticket')
                                    <p class="text-xs text-red-700" role="alert">{{ $message }}</p>
                                @else
                                    <p class="text-xs text-slate-500">Tracks this task with the rest of your tickets. Pilot copies the title and description across, then keeps the ticket up to date as it would for one you picked up.</p>
                                @enderror
                            </form>
                        @elseif ($ticketDestinations['link_jira'])
                            <p class="mt-2 text-xs text-slate-500"><a href="{{ route('settings.jira') }}" class="font-medium text-purple-700 hover:underline">Link your Atlassian account</a> to create a Jira ticket for this task.</p>
                        @endif
                    </dd></div>
                    @if ($jiraUpdate)
                        <div data-jira-update="{{ $jiraUpdate['state'] }}"><dt class="text-xs text-slate-500">Jira updates</dt><dd class="text-slate-800">
                            @switch ($jiraUpdate['state'])
                                @case ('unlinked')
                                    <p>Pilot won't change this ticket: the {{ $jiraUpdate['key'] }} Jira project isn't linked to this project.</p>
                                    @break
                                @case ('off')
                                    <p>Pilot won't change this ticket: no status moves or comments are chosen for {{ $jiraUpdate['key'] }}.</p>
                                    @break
                                @case ('waiting')
                                    <p>Nothing sent to Jira yet.</p>
                                    @break
                                @case ('failed')
                                    <p class="flex items-start gap-1 text-red-700"><iconify-icon icon="lucide:triangle-alert" class="mt-0.5 shrink-0"></iconify-icon> <span>{{ $jiraUpdate['text'] }}</span></p>
                                    <p class="text-xs text-slate-500">{{ $jiraUpdate['at']->diffForHumans() }}</p>
                                    @break
                                @default
                                    <p class="flex items-start gap-1"><iconify-icon icon="lucide:check" class="mt-0.5 shrink-0 text-emerald-600"></iconify-icon> <span>{{ $jiraUpdate['text'] }}</span></p>
                                    <p class="text-xs text-slate-500">{{ $jiraUpdate['at']->diffForHumans() }}</p>
                            @endswitch
                            @if (in_array($jiraUpdate['state'], ['unlinked', 'off'], true) && auth()->user()->can('update', $project))
                                <a href="{{ route('projects.settings', $project) }}#jira" class="text-xs font-medium text-purple-700 hover:underline">Choose Jira updates in Settings</a>
                            @endif
                            @if ($canMoveToUat && $canApprove)
                                <form method="POST" action="{{ route('projects.tasks.jira.uat', [$project, $task]) }}" class="mt-2" data-move-to-uat>
                                    @csrf
                                    <x-lifna::button type="submit" size="sm" icon="lucide:flask-conical">Move to UAT</x-lifna::button>
                                    <p class="mt-1 text-xs text-slate-500">Moves {{ $task->external_id }} on for testers when you're ready. Pilot doesn't do this on its own.</p>
                                </form>
                            @endif
                            @if (in_array($jiraUpdate['state'], ['waiting', 'done', 'failed'], true) && $canApprove)
                                <form method="POST" action="{{ route('projects.tasks.jira', [$project, $task]) }}" class="mt-2">
                                    @csrf
                                    <x-lifna::button type="submit" variant="secondary" size="sm" icon="lucide:send">Send to Jira</x-lifna::button>
                                    <p class="mt-1 text-xs text-slate-500">Brings the ticket up to date with this task. Comments already posted aren't posted again.</p>
                                </form>
                            @endif
                        </dd></div>
                    @endif
                </dl>
            </x-lifna::card>
            @if ($canSeeSpend)
                @php($spend = $task->spendByStage())
                <x-lifna::card title="AI spend">
                    <dl class="space-y-3 text-sm" data-task-spend>
                        <div class="flex items-baseline justify-between gap-2"><dt class="text-xs text-slate-500">So far</dt><dd class="font-medium tabular-nums text-slate-900">~{{ \App\Services\Reports\AiCurrency::format($task->estimatedCost()) }}</dd></div>
                        @foreach ($spend['stages'] as $stage)
                            <div class="flex items-baseline justify-between gap-2">
                                <dt class="min-w-0">
                                    <span class="block text-slate-800">{{ $stage['label'] }}</span>
                                    <span class="block text-xs text-slate-500">{{ trans_choice('{1} :count call|[2,*] :count calls', $stage['calls']) }} · {{ number_format($stage['tokens']) }} tokens</span>
                                </dt>
                                <dd class="tabular-nums text-slate-800">~{{ \App\Services\Reports\AiCurrency::format($stage['cost']) }}</dd>
                            </div>
                        @endforeach
                        @if ($spend['stages'] !== [])
                            <p class="text-xs text-slate-500">{{ number_format($spend['cache_rate'] * 100) }}% of the prompt was served from cache, which costs a fraction of the normal price.</p>
                        @else
                            <p class="text-xs text-slate-500">No AI calls yet.</p>
                        @endif
                    </dl>
                </x-lifna::card>
            @endif
            @if ($canArchive && ! $task->isArchived())
                <form method="POST" action="{{ route('projects.tasks.archive', [$project, $task]) }}" class="px-1" data-archive-task>
                    @csrf
                    <x-lifna::button type="submit" size="sm" variant="ghost" icon="lucide:archive">Archive task</x-lifna::button>
                    @error('archive')
                        <p class="mt-1 text-xs text-red-700" role="alert">{{ $message }}</p>
                    @else
                        <p class="mt-1 text-xs text-slate-500">Tidies it out of the task list and the sidebar. Nothing is deleted, and you can restore it.</p>
                    @enderror
                </form>
            @endif
            @if ($task->isTriage())
                <p class="px-1 text-xs text-slate-500">Support triage: the agent reads the ticket, looks through the repository and drafts a comment. Nothing is posted to Jira until someone who can approve plans reviews it and posts it.</p>
            @else
                <p class="px-1 text-xs text-slate-500">The agent can look through the repository's files. It can't change code until the plan is approved. {{ $project->organisation->approversLabel() }} can approve it.</p>
            @endif
        </aside>
    </div>
</x-layouts.app>
