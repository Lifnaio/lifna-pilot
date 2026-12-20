<x-layouts.app :title="$task->title" flush>
    {{-- Before first paint, so a details panel the person closed doesn't flash open on every task. --}}
    <script nonce="{{ Vite::cspNonce() }}">try { if (localStorage.getItem('pilot-task-details') === 'closed') document.documentElement.setAttribute('data-details-closed', ''); } catch (e) {}</script>
    {{-- Which task, what is happening and whether it needs you: the only things above the conversation. --}}
    <header class="flex flex-shrink-0 items-center gap-3 border-b border-line bg-surface px-4 py-2 sm:px-6" data-task-header>
        <div class="min-w-0 flex-1">
            <h1 class="line-clamp-2 break-words text-sm font-semibold leading-5 text-fg sm:text-base sm:leading-6">{{ $task->title }}</h1>
            @include('tasks.partials.status')
        </div>
        {{-- A drawer below 64em, a column beside the conversation above it: one labelled control for each. --}}
        <x-lifna::nav-toggle for="task-details" icon="lucide:panel-right" data-details-open>
            Task details
            @if ($task->hasFailingChecks())
                <span class="h-2 w-2 rounded-full bg-danger" aria-hidden="true"></span><span class="sr-only">, a check is failing</span>
            @endif
        </x-lifna::nav-toggle>
        <button type="button" data-details-toggle aria-controls="task-details" aria-expanded="true"
            class="hidden h-8 flex-shrink-0 items-center gap-1.5 rounded-control border border-line-strong bg-surface px-3 text-sm font-medium text-fg shadow-surface transition-colors hover:bg-subtle lg:flex">
            <iconify-icon icon="lucide:panel-right" class="text-base" aria-hidden="true"></iconify-icon>
            Task details
            @if ($task->hasFailingChecks())
                <span class="h-2 w-2 rounded-full bg-danger" aria-hidden="true"></span><span class="sr-only">, a check is failing</span>
            @endif
        </button>
    </header>

    <div class="min-h-0 flex-1 overflow-y-auto overscroll-contain" data-task-thread tabindex="0" role="region" aria-label="Conversation">
        <div class="mx-auto max-w-3xl space-y-6 px-4 py-5 sm:px-6">
            @if ($task->isArchived())
                <div class="flex flex-wrap items-center gap-3 rounded-card border border-line bg-surface px-4 py-3" data-archived>
                    <iconify-icon icon="lucide:archive" class="text-lg text-fg-muted" aria-hidden="true"></iconify-icon>
                    <div class="min-w-0 flex-1 text-sm">
                        <p class="font-medium text-fg">Archived {{ $task->archived_at->diffForHumans() }}</p>
                        <p class="text-fg-muted">It's out of the task list, the sidebar and reminder emails. Everything here is kept.</p>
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
                <div class="flex flex-wrap items-center gap-3 rounded-card border border-line bg-surface px-4 py-3" data-planned-ahead>
                    <iconify-icon icon="{{ $task->needs_design !== null ? 'lucide:pen-tool' : 'lucide:moon' }}" class="text-lg text-fg-muted" aria-hidden="true"></iconify-icon>
                    <div class="min-w-0 flex-1 text-sm">
                        <p class="font-medium text-fg">{{ $task->needs_design !== null ? 'Needs design before it can be planned' : 'Planned ahead overnight' }}</p>
                        <p class="text-fg-muted">Nobody has picked this ticket up yet. Whoever does gets this {{ $task->needs_design !== null ? 'note' : 'plan' }} and can carry on from here.</p>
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
        </div>
    </div>

    @if ($canChat)
        <div class="flex-shrink-0 border-t border-line bg-canvas px-4 pb-[max(0.75rem,env(safe-area-inset-bottom))] pt-3 sm:px-6" data-composer-dock>
            <div class="mx-auto max-w-3xl">
                @include('tasks.partials.composer')
            </div>
        </div>
    @elseif (! $task->isWaitingForPickup())
        <p class="flex-shrink-0 border-t border-line bg-canvas px-4 py-3 text-center text-sm text-fg-muted sm:px-6">You can follow this task. Owners, admins, developers and reviewers added to it can chat with the agent.</p>
    @endif

    <x-slot:aside>
        <x-lifna::side-panel id="task-details" title="Task details" drawer width="22rem" class="pilot-details !bg-canvas">
            @include('tasks.partials.details')
        </x-lifna::side-panel>
    </x-slot:aside>
</x-layouts.app>
