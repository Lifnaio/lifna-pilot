@php($status = $plan->status)
<div @class([
    'mt-3 overflow-hidden rounded-2xl ring-2',
    'ring-purple-300' => $status === 'proposed',
    'ring-emerald-300' => $status === 'approved',
    'ring-amber-200' => $status === 'changes_requested',
    'ring-slate-200 opacity-70' => $status === 'superseded',
])>
    <div @class([
        'flex flex-wrap items-center gap-2 px-4 py-2.5 text-sm',
        'bg-purple-50 text-purple-900' => $status === 'proposed',
        'bg-emerald-50 text-emerald-900' => $status === 'approved',
        'bg-amber-50 text-amber-900' => $status === 'changes_requested',
        'bg-slate-50 text-slate-600' => $status === 'superseded',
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
    <div class="bg-white px-4 py-3 text-sm leading-relaxed text-slate-800
        [&_a]:text-purple-700 [&_a]:underline [&_code]:rounded [&_code]:bg-slate-100 [&_code]:px-1 [&_code]:text-[0.85em] [&_h1]:mt-3 [&_h1]:font-semibold [&_h2]:mt-3 [&_h2]:font-semibold [&_h3]:mt-3 [&_h3]:font-semibold
        [&_li]:my-0.5 [&_ol]:my-2 [&_ol]:list-decimal [&_ol]:pl-5 [&_p]:my-2 [&_pre]:my-2 [&_pre]:overflow-x-auto [&_pre]:rounded-lg [&_pre]:bg-slate-900 [&_pre]:p-3 [&_pre]:text-slate-100 [&_pre_code]:bg-transparent [&_pre_code]:p-0 [&_ul]:my-2 [&_ul]:list-disc [&_ul]:pl-5 [&>*:first-child]:mt-0 [&>*:last-child]:mb-0">
        {!! \Illuminate\Support\Str::markdown($plan->body, ['html_input' => 'escape', 'allow_unsafe_links' => false]) !!}
    </div>
    @if ($plan->test_steps)
        <div class="border-t border-slate-100 bg-white px-4 py-3 text-sm leading-relaxed text-slate-800
            [&_li]:my-0.5 [&_ol]:my-2 [&_ol]:list-decimal [&_ol]:pl-5 [&_p]:my-2 [&_ul]:my-2 [&_ul]:list-disc [&_ul]:pl-5 [&>*:first-child]:mt-0 [&>*:last-child]:mb-0">
            <p class="flex items-center gap-1.5 font-semibold text-slate-900"><iconify-icon icon="lucide:list-checks"></iconify-icon> How to test it</p>
            {!! \Illuminate\Support\Str::markdown($plan->test_steps, ['html_input' => 'escape', 'allow_unsafe_links' => false]) !!}
            @if ($plan->test_steps_posted_at)
                <p class="text-xs text-slate-500">Posted to {{ $task->external_id }} for testers {{ $plan->test_steps_posted_at->diffForHumans() }}.</p>
            @endif
        </div>
    @endif

    @if ($status === 'proposed' && $isLatest)
        <div class="border-t border-slate-100 bg-slate-50 px-4 py-3">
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
                        <summary class="inline-flex cursor-pointer list-none items-center gap-1.5 rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-sm font-medium text-slate-700 hover:bg-slate-50">
                            <iconify-icon icon="lucide:pencil"></iconify-icon> Request changes
                        </summary>
                        <form method="POST" action="{{ route('projects.tasks.plans.changes', [$project, $task, $plan]) }}" class="mt-2 space-y-2">
                            @csrf
                            <label for="note-{{ $plan->id }}" class="sr-only">What should change?</label>
                            <textarea id="note-{{ $plan->id }}" name="note" rows="3" required maxlength="5000" placeholder="What should change? The agent will revise the plan."
                                class="block w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-purple-700 focus:ring-purple-700"></textarea>
                            <x-lifna::button size="sm" variant="secondary" icon="lucide:send">Send to the agent</x-lifna::button>
                        </form>
                    </details>
                </div>
            @else
                <p class="text-xs text-slate-500">{{ $project->organisation->approversLabel() }} can approve this plan.</p>
            @endif
        </div>
    @elseif ($status === 'changes_requested' && $plan->decision_note)
        <p class="border-t border-slate-100 bg-amber-50/50 px-4 py-2 text-xs text-amber-900">“{{ $plan->decision_note }}”</p>
    @endif
</div>
