<x-layouts.app :title="$task->title">
    <x-lifna::page-header :title="$task->title" :subtitle="$task->repository?->full_name ?? 'No repository'" icon="lucide:message-square-text"
        :breadcrumbs="[['label' => 'Projects', 'url' => route('projects.index')], ['label' => $project->name, 'url' => route('projects.show', $project)], ['label' => $task->title]]" />

    <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_16rem]">
        <div class="space-y-6">
            @include('tasks.partials.chat')

            @if ($canChat)
                <form method="POST" action="{{ route('projects.tasks.messages.store', [$project, $task]) }}" class="sticky bottom-4 rounded-2xl bg-white p-2 shadow-lg ring-1 ring-slate-200">
                    @csrf
                    <label for="body" class="sr-only">Message the agent</label>
                    <textarea id="body" name="body" rows="2" required maxlength="20000" placeholder="Reply to the agent…" data-submit-on-enter
                        class="block w-full resize-none border-0 text-sm focus:ring-0">{{ old('body') }}</textarea>
                    <div class="flex items-center justify-between px-2 pb-1">
                        <p class="text-xs text-slate-400">Enter to send, Shift+Enter for a new line</p>
                        <x-lifna::button size="sm" icon="lucide:send">Send</x-lifna::button>
                    </div>
                </form>
            @else
                <p class="text-sm text-slate-500">You can follow this task. Owners, admins and developers can chat with the agent.</p>
            @endif
        </div>

        <aside class="space-y-4">
            @include('tasks.partials.progress')
            @if ($task->source === \App\Models\Task::SOURCE_JIRA)
                @include('tasks.partials.ticket-files')
            @endif
            <x-lifna::card title="Details">
                <dl class="space-y-3 text-sm">
                    @if ($task->pull_request_url)
                        <div><dt class="text-xs text-slate-500">Pull request</dt><dd><a href="{{ $task->pull_request_url }}" class="inline-flex items-center gap-1 font-medium text-purple-700 hover:underline" target="_blank" rel="noopener"><iconify-icon icon="lucide:git-pull-request"></iconify-icon> #{{ $task->pull_request_number }}</a></dd></div>
                    @endif
                    <div><dt class="text-xs text-slate-500">Source</dt><dd class="text-slate-800">
                        @if ($task->external_url)
                            <a href="{{ $task->external_url }}" class="inline-flex items-center gap-1 font-medium text-purple-700 hover:underline" target="_blank" rel="noopener"><iconify-icon icon="lucide:circle-dot"></iconify-icon> {{ $task->sourceLabel() }}</a>
                        @else
                            {{ $task->sourceLabel() }}
                        @endif
                    </dd></div>
                    <div><dt class="text-xs text-slate-500">{{ $task->isImported() ? 'Picked up by' : 'Started by' }}</dt><dd class="text-slate-800">{{ $task->creator?->name ?? 'A former member' }}</dd></div>
                    @if ($canSeeSpend)
                        <div><dt class="text-xs text-slate-500">Spend so far</dt><dd class="text-slate-800">~${{ number_format($task->estimatedCost(), 2) }} · {{ number_format($task->tokensUsed()) }} tokens</dd></div>
                    @endif
                </dl>
            </x-lifna::card>
            @if ($task->isTriage())
                <p class="px-1 text-xs text-slate-500">Support triage: the agent reads the ticket and the repository's file list and README, and drafts a comment. Nothing is posted to Jira until someone who can approve plans reviews it and posts it.</p>
            @else
                <p class="px-1 text-xs text-slate-500">The agent can read the repository's file list and README. It can't change code until the plan is approved by {{ mb_strtolower($project->organisation->approverRole()->approverChoiceLabel()) }}.</p>
            @endif
        </aside>
    </div>
</x-layouts.app>
