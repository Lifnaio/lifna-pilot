@php
    $status = $plan->status;
    $markdown = fn (?string $text) => \Illuminate\Support\Str::markdown((string) $text, ['html_input' => 'escape', 'allow_unsafe_links' => false]);
    $parts = \App\Services\Tasks\PlanSections::split($plan->body);
    [$tone, $label] = match ($status) {
        'proposed' => ['warning', 'Awaiting approval'],
        'approved' => ['success', 'Approved'],
        'changes_requested' => ['neutral', 'Changes requested'],
        default => ['neutral', 'Replaced'],
    };
    $versions = $plans->values();
    $decide = $status === 'proposed' && $isLatest;
@endphp
@if (! $isLatest && $status === 'superseded')
    {{-- An older version folds to one line, so the thread reads as one plan with a history. --}}
    <details id="plan-v{{ $plan->version }}" class="group/old mt-3 scroll-mt-4 rounded-card border border-line bg-surface" data-plan="{{ $plan->id }}" data-plan-status="{{ $status }}">
        <summary class="flex min-h-10 cursor-pointer list-none items-center gap-2 px-4 py-2 text-sm [&::-webkit-details-marker]:hidden">
            <iconify-icon icon="lucide:chevron-right" class="text-sm text-fg-muted transition-transform group-open/old:rotate-90" aria-hidden="true"></iconify-icon>
            <span class="font-medium text-fg">Plan v{{ $plan->version }}</span>
            <span class="text-fg-muted">Replaced by a newer plan</span>
        </summary>
        <div class="pilot-prose border-t border-line px-4 py-3 text-sm leading-6 text-fg-muted">{!! $markdown($plan->body) !!}</div>
    </details>
@else
    {{-- The card is always neutral; the badge says where the plan stands. --}}
    <section id="plan-v{{ $plan->version }}" class="mt-3 scroll-mt-4 rounded-card border border-line bg-surface shadow-surface" aria-label="Plan version {{ $plan->version }}" data-plan="{{ $plan->id }}" data-plan-status="{{ $status }}">
        <header class="flex flex-wrap items-center gap-x-3 gap-y-1 px-4 py-3">
            <h3 class="text-sm font-semibold text-fg">Plan v{{ $plan->version }}</h3>
            <x-lifna::badge :tone="$tone">{{ $label }}</x-lifna::badge>
            <p class="min-w-0 flex-1 text-xs text-fg-muted">
                @switch($status)
                    @case('proposed')
                        @if (($planApprovalsNeeded ?? 1) > 1)
                            <span data-plan-approvals>{{ $plan->approvers->count() }} of {{ $planApprovalsNeeded }} approvals{{ $plan->approvers->isNotEmpty() ? ' ('.$plan->approvers->pluck('name')->join(', ', ' and ').')' : '' }}</span>
                        @else
                            Waiting for approval
                        @endif
                        @break
                    @case('approved') Approved by {{ $plan->approverName() }} {{ $plan->decided_at?->diffForHumans() }} @break
                    @case('changes_requested') Changes requested by {{ $plan->decider?->name ?? 'a former member' }} @break
                    @default Replaced by a newer plan
                @endswitch
            </p>
        </header>

        @if ($decide && ($checkFixPause ?? null))
            <div class="border-t border-line px-4 py-3" data-check-fix-pause>
                <x-lifna::alert tone="warning" title="Pilot has stopped fixing the checks on its own">
                    It tried {{ $checkFixPause['attempts'] }} {{ str('time')->plural($checkFixPause['attempts']) }} in a row and the checks still fail, which is this workflow's limit.
                    This plan is what it would try next. Approve it to let Pilot carry on, or say what to do instead.
                </x-lifna::alert>
            </div>
        @endif

        @if ($parts['summary'] !== '')
            <div class="pilot-prose border-t border-line px-4 py-3 text-sm leading-6 text-fg" data-plan-summary>{!! $markdown($parts['summary']) !!}</div>
        @endif

        @foreach ($parts['sections'] as $section)
            <details class="group/fold border-t border-line" @if ($parts['summary'] === '' && $loop->first) open @endif data-plan-section>
                <summary class="flex min-h-10 cursor-pointer list-none items-center gap-2 px-4 py-2 text-sm font-medium text-fg hover:bg-subtle [&::-webkit-details-marker]:hidden">
                    <iconify-icon icon="lucide:chevron-right" class="text-sm text-fg-muted transition-transform group-open/fold:rotate-90" aria-hidden="true"></iconify-icon>
                    {{ $section['title'] }}
                </summary>
                <div class="pilot-prose px-4 pb-3 pl-10 text-sm leading-6 text-fg">{!! $markdown($section['body']) !!}</div>
            </details>
        @endforeach

        @if ($plan->test_steps)
            <details class="group/fold border-t border-line" data-plan-testing>
                <summary class="flex min-h-10 cursor-pointer list-none items-center gap-2 px-4 py-2 text-sm font-medium text-fg hover:bg-subtle [&::-webkit-details-marker]:hidden">
                    <iconify-icon icon="lucide:chevron-right" class="text-sm text-fg-muted transition-transform group-open/fold:rotate-90" aria-hidden="true"></iconify-icon>
                    How to test it
                </summary>
                <div class="pilot-prose px-4 pb-3 pl-10 text-sm leading-6 text-fg">
                    {!! $markdown($plan->test_steps) !!}
                    @if ($plan->test_steps_posted_at)
                        <p class="text-xs text-fg-muted">Posted to {{ $task->external_id }} for testers {{ $plan->test_steps_posted_at->diffForHumans() }}.</p>
                    @endif
                </div>
            </details>
        @endif

        @if ($isLatest && $versions->count() > 1)
            <details class="group/fold border-t border-line" data-plan-history>
                <summary class="flex min-h-10 cursor-pointer list-none items-center gap-2 px-4 py-2 text-sm font-medium text-fg hover:bg-subtle [&::-webkit-details-marker]:hidden">
                    <iconify-icon icon="lucide:chevron-right" class="text-sm text-fg-muted transition-transform group-open/fold:rotate-90" aria-hidden="true"></iconify-icon>
                    Version history
                    <span class="font-mono text-xs font-normal text-fg-muted">{{ $versions->count() }}</span>
                </summary>
                <ul class="px-4 pb-3 pl-10 text-sm">
                    @foreach ($versions->sortByDesc('version') as $version)
                        <li class="flex flex-wrap items-baseline gap-x-2 py-1">
                            @if ($version->is($plan))
                                <span class="font-medium text-fg">v{{ $version->version }}</span>
                                <span class="text-fg-muted">This version</span>
                            @else
                                <a href="#plan-v{{ $version->version }}" class="font-medium text-accent-fg hover:underline">v{{ $version->version }}</a>
                                <span class="text-fg-muted">{{ match ($version->status) { 'approved' => 'Approved by '.$version->approverName(), 'changes_requested' => 'Changes requested by '.($version->decider?->name ?? 'a former member'), 'proposed' => 'Waiting for approval', default => 'Replaced' } }}</span>
                            @endif
                            <span class="text-xs text-fg-muted">{{ $version->created_at->diffForHumans() }}</span>
                        </li>
                    @endforeach
                </ul>
            </details>
        @endif

        @if ($decide)
            {{-- Pinned to the bottom of the conversation while the plan is on screen, so the decision is never under the composer. --}}
            <footer class="sticky bottom-0 z-10 rounded-b-card border-t border-line bg-surface px-4 py-3" data-plan-actions>
                @if ($canApprove)
                    <div class="flex flex-wrap items-start gap-2">
                        <form method="POST" action="{{ route('projects.tasks.plans.approve', [$project, $task, $plan]) }}" class="order-first">
                            @csrf
                            @if ($task->hasOpenPullRequest())
                                {{-- A follow-up goes on to the open pull request, so say where it will land. --}}
                                <x-lifna::button size="sm" icon="lucide:git-pull-request">Approve and add to #{{ $task->pull_request_number }}</x-lifna::button>
                            @else
                                <x-lifna::button size="sm" icon="lucide:check">Approve plan</x-lifna::button>
                            @endif
                        </form>
                        <details class="group/changes min-w-0 open:basis-full" data-request-changes>
                            <summary class="inline-flex h-7 cursor-pointer list-none items-center gap-1.5 rounded-control border border-line-strong bg-surface px-2.5 text-xs font-medium text-fg shadow-surface hover:bg-subtle [&::-webkit-details-marker]:hidden">
                                <iconify-icon icon="lucide:pencil" aria-hidden="true"></iconify-icon> Request changes
                            </summary>
                            <form method="POST" action="{{ route('projects.tasks.plans.changes', [$project, $task, $plan]) }}" class="mt-2 space-y-2">
                                @csrf
                                <label for="note-{{ $plan->id }}" class="sr-only">What should change?</label>
                                <x-lifna::textarea id="note-{{ $plan->id }}" name="note" rows="3" required maxlength="5000" placeholder="What should change? The agent will revise the plan." />
                                <x-lifna::button size="sm" variant="secondary" icon="lucide:send">Send to the agent</x-lifna::button>
                            </form>
                        </details>
                        @if ($canShare ?? false)
                            <a href="#task-people" data-lifna-drawer-open="task-details" data-open-details class="inline-flex h-7 items-center gap-1.5 rounded-control px-2 text-xs font-medium text-fg-muted hover:bg-subtle hover:text-fg" data-ask-reviewer>
                                <iconify-icon icon="lucide:user-plus" aria-hidden="true"></iconify-icon> Ask someone to review
                            </a>
                        @endif
                    </div>
                @else
                    <p class="text-xs text-fg-muted">{{ $project->organisation->approversLabel() }} can approve this plan.</p>
                @endif
            </footer>
        @elseif ($status === 'changes_requested' && $plan->decision_note)
            <p class="border-t border-line px-4 py-2 text-sm text-fg-muted"><span class="sr-only">Requested change: </span>“{{ $plan->decision_note }}”</p>
        @endif
    </section>
@endif
