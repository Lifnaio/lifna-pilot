<x-layouts.app :title="$task->title" flush>
    {{-- Before first paint, so a details panel the person closed doesn't flash open on every task. --}}
    <script nonce="{{ Vite::cspNonce() }}">try { if (localStorage.getItem('pilot-task-details') === 'closed') document.documentElement.setAttribute('data-details-closed', ''); } catch (e) {}</script>
    {{-- Which task, what is happening and whether it needs you: the only things above the conversation. --}}
    <header class="flex-shrink-0 border-b border-line px-4 py-2 md:px-8" data-task-header>
        <div class="mx-auto flex max-w-3xl items-center gap-x-3 gap-y-2" data-task-header-row>
        <div class="min-w-0 flex-1">
            <h1 class="line-clamp-2 break-words text-[0.9375rem] font-semibold leading-5 text-fg lg:truncate lg:text-base lg:leading-6">{{ $task->title }}</h1>
            @include('tasks.partials.status')
        </div>
        @include('tasks.partials.next-action')
        {{-- A drawer below 64em, a column beside the conversation above it: one labelled control for each. --}}
        <x-lifna::nav-toggle for="task-details" icon="lucide:panel-right" data-details-open>
            <span class="max-sm:sr-only"><span class="sr-only">Task </span>Details</span>
            @if ($task->hasFailingChecks())
                <span class="h-2 w-2 rounded-full bg-danger" aria-hidden="true"></span><span class="sr-only">, a check is failing</span>
            @endif
        </x-lifna::nav-toggle>
        <button type="button" data-details-toggle aria-controls="task-details" aria-expanded="true"
            class="hidden h-8 flex-shrink-0 items-center gap-1.5 rounded-control border border-line-strong bg-surface px-3 text-sm font-medium text-fg shadow-surface transition-colors hover:bg-subtle lg:flex">
            <iconify-icon icon="lucide:panel-right" class="text-base" aria-hidden="true"></iconify-icon>
            <span class="max-sm:sr-only"><span class="sr-only">Task </span>Details</span>
            @if ($task->hasFailingChecks())
                <span class="h-2 w-2 rounded-full bg-danger" aria-hidden="true"></span><span class="sr-only">, a check is failing</span>
            @endif
        </button>
        </div>
    </header>

    {{-- Relative, so text hidden for screen readers stays inside: otherwise it makes the page itself taller, and a link to a
         plan or a question scrolls the header and the message box off the screen. --}}
    <div class="relative min-h-0 flex-1 overflow-y-auto overscroll-contain" data-task-thread tabindex="0" role="region" aria-label="Conversation">
        <div class="mx-auto max-w-3xl space-y-5 px-4 py-5 md:px-8">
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

    {{-- Floats over the end of the conversation when a message arrives while someone is reading further up (new-message.js). --}}
    <div class="relative flex-shrink-0">
        <p class="sr-only" role="status" data-new-message-status></p>
        <div class="pointer-events-none absolute inset-x-0 bottom-2 z-10 flex justify-center data-[docked]:static">
            <div class="pointer-events-auto rounded-control bg-canvas shadow-overlay [[data-docked]>&]:mt-2 [[data-docked]>&]:shadow-none" data-new-message hidden>
                <x-lifna::button type="button" variant="secondary" icon="lucide:arrow-down" class="max-sm:h-10">New message</x-lifna::button>
            </div>
            {{-- The way back down after reading further up (thread-end.js). --}}
            <div class="pointer-events-auto rounded-control bg-canvas shadow-overlay" data-to-latest hidden>
                <x-lifna::button type="button" variant="secondary" icon="lucide:arrow-down" class="max-sm:h-10">Latest message</x-lifna::button>
            </div>
        </div>
    </div>

    @if ($canChat)
        <div class="flex-shrink-0 bg-canvas px-3 pb-[calc(0.75rem+env(safe-area-inset-bottom))] pt-2 md:px-8" data-composer-dock>
            <div class="mx-auto max-w-3xl">
                @include('tasks.partials.composer')
            </div>
        </div>
    @elseif (! $task->isWaitingForPickup())
        <p class="flex-shrink-0 border-t border-line bg-canvas px-4 py-3 text-center text-sm text-fg-muted sm:px-6">You can follow this task. Owners, admins, developers and reviewers added to it can chat with the agent.</p>
    @endif

    @include('tasks.partials.design-dialogs')
    @include('tasks.partials.deploy-logs-dialog')
    @include('tasks.partials.ticket-draft-dialog')

    <x-slot:aside>
        <x-lifna::side-panel id="task-details" title="Task details" drawer width="22rem" class="pilot-details !bg-canvas [&>div:first-child]:bg-surface">
            <x-slot:actions>
                @if ($canArchive && ! $task->isArchived())
                    {{-- Secondary task actions live in one menu, so the panel's cards carry only the task's state. --}}
                    <x-lifna::dropdown id="task-actions" variant="ghost" size="sm" icon="lucide:ellipsis" ariaLabel="More task actions" align="right" width="lg" data-task-actions>
                        @if ($task->awaitsTestingAfterMerge())
                            <x-lifna::dropdown-item icon="lucide:archive" disabled description="Its workflow needs testing to pass after merging first." data-archive-blocked>Archive task</x-lifna::dropdown-item>
                        @else
                            <x-lifna::dropdown-item icon="lucide:archive" description="Out of the task list and sidebar. Nothing is deleted, and you can restore it." data-submits="archive-task" data-archive-task>Archive task</x-lifna::dropdown-item>
                        @endif
                    </x-lifna::dropdown>
                    <form id="archive-task" method="POST" action="{{ route('projects.tasks.archive', [$project, $task]) }}" hidden>@csrf</form>
                @endif
                {{-- On a narrow phone the details cover the conversation, so the way out reads as going back to it (see app.css). --}}
                <button type="button" data-lifna-drawer-close data-details-back class="-ml-2 hidden min-h-10 items-center gap-1.5 rounded-control px-2 text-sm text-fg-muted hover:bg-subtle hover:text-fg">
                    <iconify-icon icon="lucide:arrow-left" class="text-base" aria-hidden="true"></iconify-icon>
                    Conversation
                </button>
                <button type="button" data-details-close class="-mr-2 hidden h-8 w-8 items-center justify-center rounded-control text-fg-muted transition-colors hover:bg-subtle hover:text-fg lg:flex">
                    <iconify-icon icon="lucide:x" class="text-base" aria-hidden="true"></iconify-icon>
                    <span class="sr-only">Close task details</span>
                </button>
            </x-slot:actions>
            @include('tasks.partials.details')
        </x-lifna::side-panel>
    </x-slot:aside>
</x-layouts.app>
