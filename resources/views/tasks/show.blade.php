<x-layouts.app :title="$task->title">
    <x-lifna::page-header :title="$task->title" :subtitle="$task->repository?->full_name ?? 'No repository'" icon="lucide:message-square-text"
        :breadcrumbs="[['label' => 'Projects', 'url' => route('projects.index')], ['label' => $project->name, 'url' => route('projects.show', $project)], ['label' => $task->title]]" />

    <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_16rem]">
        <div class="space-y-6">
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
                <form method="POST" action="{{ route('projects.tasks.messages.store', [$project, $task]) }}" enctype="multipart/form-data" data-chat-composer
                    data-max-images="{{ config('pilot.chat_images.per_message') }}" data-max-bytes="{{ config('pilot.chat_images.max_bytes') }}"
                    @class(['rounded-2xl bg-white p-2 shadow-lg ring-1 ring-slate-200 data-[dragging]:ring-2 data-[dragging]:ring-purple-400', 'sticky bottom-4' => ! $openQuestions])>
                    @csrf
                    <label for="body" class="sr-only">Message the agent</label>
                    <textarea id="body" name="body" rows="2" maxlength="20000" placeholder="{{ $openQuestions ? 'Or reply in your own words…' : 'Reply to the agent, paste a screenshot, or type @ to bring in a teammate…' }}" aria-describedby="composer-keys" data-submit-on-enter
                        data-mention-people='@json($mentionPeople)'
                        class="block w-full resize-none border-0 text-sm focus:ring-0">{{ old('body') }}</textarea>
                    <input type="file" name="images[]" id="chat-images" accept="image/png,image/jpeg,image/gif,image/webp" multiple class="sr-only" data-chat-images>
                    <ul class="flex flex-wrap gap-2 px-2 empty:hidden" data-chat-image-previews></ul>
                    <p class="hidden px-2 pt-1 text-xs text-red-700" data-chat-image-error role="alert"></p>
                    <p id="composer-keys" class="sr-only">Enter sends, Shift+Enter starts a new line. You can paste or drop screenshots into the message.</p>
                    <div class="flex items-center justify-between gap-2 px-1 pt-1">
                        <div class="flex min-w-0 items-center gap-1">
                            <label for="chat-images" class="flex flex-shrink-0 cursor-pointer items-center gap-1.5 rounded-lg px-2.5 py-1.5 text-sm font-medium text-slate-600 hover:bg-slate-100 hover:text-purple-700" title="Attach screenshots, or paste or drop them into the message">
                                <iconify-icon icon="lucide:image-plus"></iconify-icon>
                                <span>Screenshot</span>
                            </label>
                            @if ($collaborators->isNotEmpty())
                                @php($people = Arr::join($collaborators->pluck('name')->prepend($task->creator?->name ?? 'A former member')->all(), ', ', ' and '))
                                <span class="hidden min-w-0 items-center gap-1.5 truncate px-2 text-xs text-slate-500 sm:flex" title="Working on this task: {{ $people }}" data-composer-people>
                                    <iconify-icon icon="lucide:users" class="flex-shrink-0"></iconify-icon>
                                    <span class="truncate">{{ $people }}</span>
                                </span>
                            @endif
                        </div>
                        <div class="flex flex-shrink-0 items-center gap-1">
                            @if ($canShare && $shareCandidates->isNotEmpty())
                                @include('tasks.partials.add-person')
                            @endif
                            @if ($canFixAndPush)
                                {{-- The agent's plan for this message is approved as the sender and pushed to the pull request (A35). --}}
                                <x-lifna::button size="sm" variant="secondary" icon="lucide:git-commit-horizontal" name="fix_and_push" value="1"
                                    title="Pilot plans the change and pushes it to pull request #{{ $task->pull_request_number }} without waiting for approval" data-fix-and-push>Fix and push</x-lifna::button>
                            @endif
                            <x-lifna::button size="sm" icon="lucide:send" title="Send (Enter). Shift+Enter starts a new line.">Send</x-lifna::button>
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
                    </dd></div>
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
            @if ($task->isTriage())
                <p class="px-1 text-xs text-slate-500">Support triage: the agent reads the ticket, looks through the repository and drafts a comment. Nothing is posted to Jira until someone who can approve plans reviews it and posts it.</p>
            @else
                <p class="px-1 text-xs text-slate-500">The agent can look through the repository's files. It can't change code until the plan is approved. {{ $project->organisation->approversLabel() }} can approve it.</p>
            @endif
        </aside>
    </div>
</x-layouts.app>
