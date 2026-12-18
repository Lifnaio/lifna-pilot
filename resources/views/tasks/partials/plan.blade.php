@php($status = $plan->status)
<div @class([
    'mt-3 overflow-hidden rounded-card ring-1',
    'ring-accent-line' => $status === 'proposed',
    'ring-success-line' => $status === 'approved',
    'ring-warning-line' => $status === 'changes_requested',
    'ring-line opacity-70' => $status === 'superseded',
])>
    <div @class([
        'flex flex-wrap items-center gap-2 px-4 py-2.5 text-sm',
        'bg-accent-soft text-accent-fg' => $status === 'proposed',
        'bg-success-soft text-success-fg' => $status === 'approved',
        'bg-warning-soft text-warning-fg' => $status === 'changes_requested',
        'bg-subtle text-fg-muted' => $status === 'superseded',
    ])>
        <iconify-icon icon="lucide:clipboard-list"></iconify-icon>
        <span class="font-semibold">Plan v{{ $plan->version }}</span>
        <span>·</span>
        <span>
            @switch($status)
                @case('proposed') Waiting for approval @break
                @case('approved') Approved by {{ $plan->approverName() }} {{ $plan->decided_at?->diffForHumans() }} @break
                @case('changes_requested') Changes requested by {{ $plan->decider?->name ?? 'a former member' }} @break
                @default Replaced by a newer plan
            @endswitch
        </span>
    </div>
    <div class="bg-surface px-4 py-3 text-sm leading-relaxed text-fg
        [&_a]:text-accent-fg [&_a]:underline [&_code]:rounded [&_code]:bg-subtle [&_code]:px-1 [&_code]:text-[0.85em] [&_h1]:mt-3 [&_h1]:font-semibold [&_h2]:mt-3 [&_h2]:font-semibold [&_h3]:mt-3 [&_h3]:font-semibold
        [&_li]:my-0.5 [&_ol]:my-2 [&_ol]:list-decimal [&_ol]:pl-5 [&_p]:my-2 [&_pre]:my-2 [&_pre]:overflow-x-auto [&_pre]:rounded-control [&_pre]:bg-subtle [&_pre]:p-3 [&_pre]:text-fg [&_pre_code]:bg-transparent [&_pre_code]:p-0 [&_ul]:my-2 [&_ul]:list-disc [&_ul]:pl-5 [&>*:first-child]:mt-0 [&>*:last-child]:mb-0">
        {!! \Illuminate\Support\Str::markdown($plan->body, ['html_input' => 'escape', 'allow_unsafe_links' => false]) !!}
    </div>
    @if ($plan->test_steps)
        <div class="border-t border-line bg-surface px-4 py-3 text-sm leading-relaxed text-fg
            [&_li]:my-0.5 [&_ol]:my-2 [&_ol]:list-decimal [&_ol]:pl-5 [&_p]:my-2 [&_ul]:my-2 [&_ul]:list-disc [&_ul]:pl-5 [&>*:first-child]:mt-0 [&>*:last-child]:mb-0">
            <p class="flex items-center gap-1.5 font-semibold text-fg"><iconify-icon icon="lucide:list-checks"></iconify-icon> How to test it</p>
            {!! \Illuminate\Support\Str::markdown($plan->test_steps, ['html_input' => 'escape', 'allow_unsafe_links' => false]) !!}
            @if ($plan->test_steps_posted_at)
                <p class="text-xs text-fg-muted">Posted to {{ $task->external_id }} for testers {{ $plan->test_steps_posted_at->diffForHumans() }}.</p>
            @endif
        </div>
    @endif

    @if ($status === 'proposed' && $isLatest)
        <div class="border-t border-line bg-subtle px-4 py-3">
            @if ($canApprove)
                <div class="flex flex-wrap items-start gap-2">
                    <form method="POST" action="{{ route('projects.tasks.plans.approve', [$project, $task, $plan]) }}">
                        @csrf
                        @if ($task->hasOpenPullRequest())
                            {{-- A follow-up goes on to the open pull request, so say where it will land. --}}
                            <x-lifna::button size="sm" icon="lucide:git-pull-request">Approve and add to #{{ $task->pull_request_number }}</x-lifna::button>
                        @else
                            <x-lifna::button size="sm" icon="lucide:check">Approve plan</x-lifna::button>
                        @endif
                    </form>
                    <details class="group min-w-64 flex-1">
                        <summary class="inline-flex cursor-pointer list-none items-center gap-1.5 rounded-control border border-line-strong bg-surface px-3 py-1.5 text-sm font-medium text-fg-muted hover:bg-subtle">
                            <iconify-icon icon="lucide:pencil"></iconify-icon> Request changes
                        </summary>
                        <form method="POST" action="{{ route('projects.tasks.plans.changes', [$project, $task, $plan]) }}" class="mt-2 space-y-2">
                            @csrf
                            <label for="note-{{ $plan->id }}" class="sr-only">What should change?</label>
                            <textarea id="note-{{ $plan->id }}" name="note" rows="3" required maxlength="5000" placeholder="What should change? The agent will revise the plan."
                                class="block w-full rounded-control border-line-control text-sm shadow-surface focus:border-accent focus:ring-accent"></textarea>
                            <x-lifna::button size="sm" variant="secondary" icon="lucide:send">Send to the agent</x-lifna::button>
                        </form>
                    </details>
                </div>
            @else
                <p class="text-xs text-fg-muted">{{ $project->organisation->approversLabel() }} can approve this plan.</p>
            @endif
        </div>
    @elseif ($status === 'changes_requested' && $plan->decision_note)
        <p class="border-t border-line bg-warning-soft/50 px-4 py-2 text-xs text-warning-fg">“{{ $plan->decision_note }}”</p>
    @endif
</div>
