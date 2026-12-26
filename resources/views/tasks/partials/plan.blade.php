@php
    $status = $plan->status;
    $markdown = fn (?string $text) => \Illuminate\Support\Str::markdown((string) $text, ['html_input' => 'escape', 'allow_unsafe_links' => false]);
    $repositoryNames = $repositories->pluck('full_name')->filter()->values()->all();
    $versions = $plans->values()->sortBy('version')->values();
    $decide = $status === 'proposed' && $isLatest;
    // A comment can only take the plan's place where there is a ticket to comment on and no pull request still to finish.
    $canComment = $decide && $task->source === \App\Models\Task::SOURCE_JIRA && $project->organisation->hasJiraSite() && ! $task->hasOpenPullRequest();
    $reviewer = $decide ? $task->planReviewer : null;
    // Somebody else's pull request this plan adds to, if any (A75).
    $target = $decide ? $plan->target : null;
    // An open pull request whose code this plan needs, if any (A77).
    $buildsOn = $decide ? $plan->builds_on : null;
    $buildsOnLabel = $buildsOn ? $plan->buildsOnLabel() : null;
    $targetLabel = $target ? $plan->targetLabel() : null;
    $targetRepository = $target ? $repositories->firstWhere('id', $target['repository_id']) : null;
    // GitLab checks and conflicts aren't followed, so nothing is fixed there without a plan.
    $automatic = $target && ! $targetRepository?->isGitLab() ? app(\App\Services\Workflows\WorkflowService::class)->settingsFor($task) : null;
    $fixes = $automatic ? implode(' and ', array_filter([$automatic->fixFailedChecks ? 'failed checks' : null, $automatic->resolveConflicts ? 'merge conflicts' : null])) : '';
    $targetNote = ($fixes === '' ? '' : "After this, Pilot also fixes {$fixes} there without asking. ").'It adds new commits only, and never force-pushes or merges.';
    $ownPullRequest = $target ? ($task->legIn((int) $target['repository_id']) ?? $task) : null;
    $ownPullRequest = $ownPullRequest?->hasOpenPullRequest() ? ($targetRepository?->isGitLab() ? '!' : '#').$ownPullRequest->pull_request_number : null;
    $badgeFor = fn ($version) => match ($version->status) {
        'proposed' => $task->planReviewer ? ['neutral', 'With '.$task->planReviewer->name.' for review'] : ['warning', 'Awaiting approval'],
        'approved' => ['success', 'Approved'],
        'changes_requested' => ['neutral', 'Changes requested'],
        'rejected' => ['neutral', 'Rejected'],
        default => ['neutral', 'Replaced by v'.$versions->last()->version],
    };
    $historyNote = function ($version) use ($versions) {
        $parts = \App\Services\Tasks\PlanSections::present($version->body, []);

        return $parts['changed'] ?? ($version->version === $versions->first()->version ? 'First plan.' : 'Revised plan.');
    };
    $historyState = fn ($version) => match ($version->status) {
        'proposed' => 'Current, waiting for approval',
        'approved' => 'Approved by '.$version->approverName().' '.$version->decided_at?->diffForHumans(),
        'changes_requested' => 'Changes requested by '.($version->decider?->name ?? 'a former member'),
        'rejected' => 'Rejected by '.($version->decider?->name ?? 'a former member'),
        default => 'Replaced by a newer version',
    };
@endphp
@if (! $isLatest)
    {{-- An earlier version is one line in the thread; its text stays one click away in the latest card's version switcher. --}}
    <x-lifna::activity-summary :title="'Plan v'.$plan->version.' · '.$historyState($plan)" icon="lucide:clipboard-list" :meta="$plan->created_at->diffForHumans()"
        id="plan-v{{ $plan->version }}" class="mt-3" data-plan="{{ $plan->id }}" data-plan-status="{{ $status }}">
        <div class="pilot-prose leading-6 text-fg-muted">{!! $markdown($plan->body) !!}</div>
    </x-lifna::activity-summary>
@else
    {{-- The card is always neutral; the badge says where the plan stands. Each version is a panel the switcher shows. --}}
    <section id="plan-v{{ $plan->version }}" class="scroll-mt-4 rounded-card border border-line bg-surface shadow-surface" aria-label="Plan" data-plan="{{ $plan->id }}" data-plan-status="{{ $status }}" data-plan-card>
        @foreach ($versions as $version)
            @php
                $parts = \App\Services\Tasks\PlanSections::present($version->body, $repositoryNames);
                $current = $version->is($plan);
                [$tone, $label] = $badgeFor($version);
                $designSection = $version->designs ? collect($parts['sections'])->first(fn ($section) => strcasecmp($section['title'], \App\Services\Tasks\PlanSections::DESIGN) === 0) : null;
            @endphp
            <div @if (! $current) hidden @endif data-plan-version="{{ $version->version }}" aria-label="Plan version {{ $version->version }}" role="group">
                <header class="flex flex-wrap items-center gap-x-2.5 gap-y-2 border-b border-line px-4 py-2.5">
                    <iconify-icon icon="lucide:clipboard-list" class="text-base text-fg-muted" aria-hidden="true"></iconify-icon>
                    <h2 class="text-sm font-semibold text-fg">Plan v{{ $version->version }}</h2>
                    <x-lifna::badge :tone="$tone">{{ $label }}</x-lifna::badge>
                    @if ($current && $status === 'proposed' && ($planApprovalsNeeded ?? 1) > 1)
                        <span class="text-xs text-fg-muted" data-plan-approvals>{{ $plan->approvers->count() }} of {{ $planApprovalsNeeded }} approvals{{ $plan->approvers->isNotEmpty() ? ' ('.$plan->approvers->pluck('name')->join(', ', ' and ').')' : '' }}</span>
                    @elseif ($current && $status === 'approved')
                        <span class="text-xs text-fg-muted">by {{ $plan->approverName() }} {{ $plan->decided_at?->diffForHumans() }}</span>
                    @endif
                    <span class="flex-1"></span>
                    @if ($versions->count() > 1)
                        <div class="inline-flex items-center gap-px rounded-control border border-line bg-subtle p-0.5" role="group" aria-label="Plan version">
                            @foreach ($versions as $option)
                                <button type="button" data-plan-show="{{ $option->version }}" aria-pressed="{{ $option->is($version) ? 'true' : 'false' }}"
                                    class="flex h-9 min-w-9 items-center justify-center rounded-[4px] px-2 font-mono text-xs text-fg-muted transition-colors hover:text-fg aria-pressed:bg-surface aria-pressed:text-fg aria-pressed:shadow-surface sm:h-7">v{{ $option->version }}</button>
                            @endforeach
                        </div>
                    @endif
                </header>

                @if ($current && $decide && ($checkFixPause ?? null))
                    <div class="flex items-start gap-2.5 border-b border-line px-4 py-3 text-sm" data-check-fix-pause>
                        <iconify-icon icon="lucide:circle-pause" class="mt-0.5 flex-shrink-0 text-base text-warning" aria-hidden="true"></iconify-icon>
                        <div class="min-w-0">
                            <p class="font-medium text-fg">Pilot has stopped fixing the checks on its own</p>
                            <p class="mt-0.5 text-fg-muted">It tried {{ $checkFixPause['attempts'] }} {{ str('time')->plural($checkFixPause['attempts']) }} in a row and the checks still fail, which is this workflow's limit.
                                This plan is what it would try next. Approve it to let Pilot carry on, or say what to do instead.</p>
                        </div>
                    </div>
                @endif

                <div class="px-4 py-3.5">
                    @if ($parts['summary'] !== '')
                        <div class="pilot-prose text-sm leading-6 text-fg" data-plan-summary>{!! $markdown($parts['summary']) !!}</div>
                    @endif
                    @if ($parts['changed'] && $version->version > $versions->first()->version)
                        <p class="mt-2 text-sm leading-6 text-fg-muted" data-plan-changed><span class="font-medium text-fg">Changed in v{{ $version->version }}:</span> {{ $parts['changed'] }}</p>
                    @endif
                    <dl class="mt-3 grid grid-cols-2 gap-x-4 gap-y-2 sm:grid-cols-4" data-plan-facts>
                        @foreach ($parts['facts'] as [$fact, $value])
                            <div class="min-w-0"><dt class="text-xs text-fg-muted">{{ $fact }}</dt><dd class="truncate text-sm font-medium text-fg">{{ $value }}</dd></div>
                        @endforeach
                    </dl>
                </div>

                <div class="divide-y divide-line border-t border-line">
                    @if ($version->designs)
                        @include('tasks.partials.plan-design', ['section' => $designSection, 'snapshots' => app(\App\Services\Tasks\DesignContext::class)->usedBy($version)])
                    @endif
                    @foreach ($parts['sections'] as $section)
                        @continue($section === $designSection)
                        {{-- Shown open beside Approve plan while the plan is waiting. --}}
                        @continue($current && $decide && strcasecmp($section['title'], \App\Services\Tasks\PlanSections::CONCERNS) === 0)
                        {{-- Nobody should approve a deletion without having had it in front of them. --}}
                        <details class="group/fold" data-plan-section @if ($section['deletes']) data-plan-deletes @if ($current && $decide) open @endif @endif>
                            <summary class="flex min-h-11 cursor-pointer list-none items-center gap-2 px-4 text-left text-sm sm:min-h-10 [&::-webkit-details-marker]:hidden">
                                <iconify-icon icon="lucide:chevron-right" class="text-sm text-fg-muted transition-transform group-open/fold:rotate-90" aria-hidden="true"></iconify-icon>
                                <span @class(['min-w-0 flex-1 truncate font-medium text-fg', 'font-mono text-xs' => $section['repository']])>{{ $section['title'] }}</span>
                                @if ($section['meta'])
                                    <span class="flex-shrink-0 font-mono text-xs tabular-nums text-fg-muted">{{ $section['meta'] }}</span>
                                @endif
                            </summary>
                            <div class="pilot-prose px-4 pb-3 pl-10 text-sm leading-6 text-fg">{!! $markdown($section['body']) !!}</div>
                        </details>
                    @endforeach
                    @if ($version->test_steps)
                        <details class="group/fold" data-plan-testing>
                            <summary class="flex min-h-11 cursor-pointer list-none items-center gap-2 px-4 text-left text-sm sm:min-h-10 [&::-webkit-details-marker]:hidden">
                                <iconify-icon icon="lucide:chevron-right" class="text-sm text-fg-muted transition-transform group-open/fold:rotate-90" aria-hidden="true"></iconify-icon>
                                <span class="min-w-0 flex-1 truncate font-medium text-fg">Test steps for a tester</span>
                                @php(preg_match_all('/^\s*\d+[.)]\s+/m', $version->test_steps, $steps))
                                @if (count($steps[0]))
                                    <span class="flex-shrink-0 font-mono text-xs tabular-nums text-fg-muted">{{ count($steps[0]) }} {{ str('step')->plural(count($steps[0])) }}</span>
                                @endif
                            </summary>
                            <div class="pilot-prose px-4 pb-3 pl-10 text-sm leading-6 text-fg">
                                {!! $markdown($version->test_steps) !!}
                                @if ($version->test_steps_posted_at)
                                    <p class="text-xs text-fg-muted">Posted to {{ $task->external_id }} for testers {{ $version->test_steps_posted_at->diffForHumans() }}.</p>
                                @endif
                            </div>
                        </details>
                    @endif
                    @if ($versions->count() > 1)
                        <details class="group/fold" data-plan-history>
                            <summary class="flex min-h-11 cursor-pointer list-none items-center gap-2 px-4 text-left text-sm sm:min-h-10 [&::-webkit-details-marker]:hidden">
                                <iconify-icon icon="lucide:chevron-right" class="text-sm text-fg-muted transition-transform group-open/fold:rotate-90" aria-hidden="true"></iconify-icon>
                                <span class="min-w-0 flex-1 truncate font-medium text-fg">Version history</span>
                                <span class="flex-shrink-0 font-mono text-xs tabular-nums text-fg-muted">{{ $versions->count() }} versions</span>
                            </summary>
                            <ol class="space-y-2 px-4 pb-3 pl-10 text-sm leading-6 text-fg">
                                @foreach ($versions->sortByDesc('version') as $entry)
                                    <li class="flex items-baseline gap-2">
                                        <span class="flex-shrink-0 font-mono text-xs text-fg-muted">v{{ $entry->version }}</span>
                                        <span class="min-w-0 flex-1">{{ $historyNote($entry) }}<span class="block text-xs text-fg-muted">{{ $historyState($entry) }} · {{ $entry->created_at->diffForHumans() }}</span></span>
                                    </li>
                                @endforeach
                            </ol>
                        </details>
                    @endif
                </div>

                @unless ($current)
                    <footer class="flex flex-wrap items-center gap-2 rounded-b-card border-t border-line bg-subtle px-4 py-3">
                        <p class="min-w-0 flex-1 text-xs text-fg-muted">An older version. Approvals belong to one version only.</p>
                        <x-lifna::button variant="secondary" class="max-sm:h-10" data-plan-show="{{ $plan->version }}">Back to v{{ $plan->version }}</x-lifna::button>
                    </footer>
                @endunless
            </div>
        @endforeach

        @include('tasks.partials.design-changed')
        @if ($decide && ($concerns = \App\Services\Tasks\PlanSections::concerns((string) $plan->body)))
            <div class="border-t border-line p-4" data-plan-concerns>
                <x-lifna::alert tone="warning" :live="false" title="Check before approving">
                    <div class="pilot-prose text-sm leading-6">{!! $markdown($concerns) !!}</div>
                    {{-- An investigation ends when it is approved: nothing is built. --}}
                    @if (app(\App\Services\Workflows\WorkflowService::class)->settingsFor($task)->build)
                        <p class="mt-2">If you approve now, Pilot builds the plan as it is and notes this in the pull request.</p>
                    @endif
                </x-lifna::alert>
            </div>
        @endif
        @if ($decide && ($cannotWrite ?? collect())->isNotEmpty())
            <div class="space-y-3 border-t border-line p-4" data-cannot-write>
                @foreach ($cannotWrite as $repository)
                    <x-lifna::alert tone="warning" :live="false" :title="'Pilot can\'t open a merge request in '.$repository->full_name">
                        This plan changes files there, but its GitLab token can only read. {{ $repository->gitlabConnection->user->name }} can replace it with a token that has the api scope{{ isset($removableRepositories[$repository->id]) ? ', or you can take the repository off this task' : '' }}. If you approve now, Pilot stops when it reaches this repository.
                        <x-slot:actions>
                            @can('createProject', $project->organisation)
                                <x-lifna::button size="sm" variant="secondary" icon="lucide:key-round" class="max-sm:h-10" :href="route('projects.repositories.create', $project)">Replace token</x-lifna::button>
                            @endcan
                            @isset($removableRepositories[$repository->id])
                                <x-lifna::button type="button" size="sm" variant="ghost" icon="lucide:x" class="max-sm:h-10" data-lifna-open="remove-repository-{{ $repository->id }}">Remove from task</x-lifna::button>
                            @endisset
                        </x-slot:actions>
                    </x-lifna::alert>
                @endforeach
            </div>
        @endif
        {{-- Offered, never done by itself: the plan is the agent's words, and only a person takes a repository off a task. --}}
        @if ($isLatest && ($leftAlone = collect($removableRepositories ?? [])->filter(fn ($removable) => \App\Services\Tasks\PlanSections::leavesAlone((string) $plan->body, $removable['name'])))->isNotEmpty())
            <div class="space-y-3 border-t border-line p-4" data-left-alone>
                @foreach ($leftAlone as $id => $removable)
                    <x-lifna::alert tone="info" :live="false" :title="'Nothing changes in '.$removable['name']">
                        Take it off this task if it isn't needed. This plan stays as it is.
                        <x-slot:actions>
                            <x-lifna::button type="button" size="sm" variant="secondary" icon="lucide:x" class="max-sm:h-10" data-lifna-open="remove-repository-{{ $id }}">Remove from task</x-lifna::button>
                        </x-slot:actions>
                    </x-lifna::alert>
                @endforeach
            </div>
        @endif
        @if ($target && $target['blocked'])
            <div class="border-t border-line p-4" data-plan-target-blocked>
                <x-lifna::alert tone="warning" :live="false" :title="'Pilot can\'t add commits to '.$targetLabel">
                    {{ $target['blocked'] }}{{ $target['temporary'] ? '' : ' Pilot can put this work in '.($ownPullRequest ?? 'a new pull request').' instead.' }}
                    @if ($canApprove)
                        <x-slot:actions>
                            @if ($target['temporary'])
                                <form method="POST" action="{{ route('projects.tasks.plans.approve', [$project, $task, $plan]) }}">
                                    @csrf
                                    <x-lifna::button size="sm" variant="secondary" icon="lucide:refresh-cw" class="max-sm:h-10">Check again</x-lifna::button>
                                </form>
                            @else
                                <form method="POST" action="{{ route('projects.tasks.plans.changes', [$project, $task, $plan]) }}">
                                    @csrf
                                    <input type="hidden" name="note" value="Pilot can't push to {{ $targetLabel }}, so plan this for {{ $ownPullRequest ? "{$ownPullRequest}, this task's own pull request," : 'a new pull request' }} instead.">
                                    <x-lifna::button size="sm" variant="secondary" icon="lucide:git-pull-request" class="max-sm:h-10">{{ $ownPullRequest ? "Add to {$ownPullRequest} instead" : 'Open a new one instead' }}</x-lifna::button>
                                </form>
                            @endif
                        </x-slot:actions>
                    @endif
                </x-lifna::alert>
            </div>
        @elseif ($target)
            <div class="flex items-start gap-3 border-t border-line px-4 py-3.5 text-sm" data-plan-target>
                <iconify-icon icon="lucide:git-pull-request-arrow" class="mt-0.5 flex-shrink-0 text-base text-fg-muted" aria-hidden="true"></iconify-icon>
                <div class="min-w-0 flex-1">
                    <p class="font-medium text-fg [overflow-wrap:anywhere]">Adds to <a href="{{ $target['url'] }}" target="_blank" rel="noopener" class="underline underline-offset-2">{{ $targetLabel }} {{ $target['title'] }}</a></p>
                    <p class="mt-0.5 text-fg-muted">Opened by {{ $target['author'] }}, not by this task. Branch <span class="font-mono text-xs text-fg [overflow-wrap:anywhere]">{{ $target['branch'] }}</span> into <span class="font-mono text-xs text-fg [overflow-wrap:anywhere]">{{ $target['base'] }}</span>.</p>
                    <p class="mt-0.5 text-fg-muted">This task then follows {{ $targetLabel }}.{{ $ownPullRequest ? " {$ownPullRequest} stays open for you to close." : '' }}</p>
                </div>
            </div>
        @endif
        @if ($buildsOn && $buildsOn['blocked'])
            <div class="border-t border-line p-4" data-plan-builds-on-blocked>
                <x-lifna::alert tone="warning" :live="false" :title="'Pilot can\'t build on '.$buildsOnLabel.' yet'">
                    This plan needs code from {{ $buildsOnLabel }}. {{ $buildsOn['blocked'] }}
                    @if ($canApprove && ($buildsOn['temporary'] || ($buildsOn['unnamed'] ?? false)))
                        <x-slot:actions>
                            @if ($buildsOn['temporary'])
                                <form method="POST" action="{{ route('projects.tasks.plans.approve', [$project, $task, $plan]) }}">
                                    @csrf
                                    <x-lifna::button size="sm" variant="secondary" icon="lucide:refresh-cw" class="max-sm:h-10">Check again and approve</x-lifna::button>
                                </form>
                            @else
                                <form method="POST" action="{{ route('projects.tasks.plans.changes', [$project, $task, $plan]) }}">
                                    @csrf
                                    <input type="hidden" name="note" value="Read {{ $buildsOnLabel }}, then update the plan to build on it.">
                                    <x-lifna::button size="sm" variant="secondary" icon="lucide:git-pull-request" class="max-sm:h-10">Read {{ $buildsOnLabel }} and update the plan</x-lifna::button>
                                </form>
                            @endif
                        </x-slot:actions>
                    @endif
                </x-lifna::alert>
            </div>
        @elseif ($buildsOn)
            <div class="flex items-start gap-3 border-t border-line px-4 py-3.5 text-sm" data-plan-builds-on>
                <iconify-icon icon="lucide:git-pull-request-arrow" class="mt-0.5 flex-shrink-0 text-base text-fg-muted" aria-hidden="true"></iconify-icon>
                <div class="min-w-0 flex-1">
                    <p class="font-medium text-fg [overflow-wrap:anywhere]">Builds on <a href="{{ $buildsOn['url'] }}" target="_blank" rel="noopener" class="underline underline-offset-2">{{ $buildsOnLabel }} {{ $buildsOn['title'] }}</a>, which is still open</p>
                    <p class="mt-0.5 text-fg-muted">Pilot starts from its branch, <span class="font-mono text-xs text-fg [overflow-wrap:anywhere]">{{ $buildsOn['branch'] }}</span>, and opens a separate pull request. Merge {{ $buildsOnLabel }} first.</p>
                </div>
            </div>
        @endif
        @if ($isLatest && ($planParts ?? []) !== [])
            @php($count = collect($planParts)->map(fn ($parts) => count($parts)))
            {{-- Said before approval, because approving once starts every part. --}}
            <div class="flex items-start gap-3 border-t border-line px-4 py-3.5 text-sm" data-plan-parts>
                <iconify-icon icon="lucide:layers" class="mt-0.5 flex-shrink-0 text-base text-fg-muted" aria-hidden="true"></iconify-icon>
                <div class="min-w-0 flex-1">
                    @foreach ($planParts as $name => $parts)
                        <p class="font-medium text-fg [overflow-wrap:anywhere] {{ $loop->first ? '' : 'mt-3' }}">Pilot builds {{ $repositories->count() > 1 ? $name : 'this' }} in {{ count($parts) }} parts</p>
                        <ol class="mt-1.5 space-y-1 text-fg">
                            @foreach ($parts as $part)
                                <li class="flex gap-2"><span class="flex-shrink-0 font-mono text-xs leading-5 text-fg-muted" aria-hidden="true">{{ $loop->iteration }}</span><span class="min-w-0 flex-1 [overflow-wrap:anywhere]">{{ $part['title'] }}</span><span class="flex-shrink-0 font-mono text-xs leading-5 tabular-nums text-fg-muted">{{ count($part['files']) }} {{ count($part['files']) === 1 ? 'file' : 'files' }}</span></li>
                            @endforeach
                        </ol>
                    @endforeach
                    <p class="mt-1.5 text-fg-muted">You approve once. Each part is its own commit on the same pull request, and it is ready for review when {{ $count->sum() === 2 ? 'both' : 'all' }} are in.</p>
                </div>
            </div>
        @endif
        @if ($decide)
            {{-- Pinned to the bottom of the conversation while the plan is on screen, so the decision is never under the composer. --}}
            <footer class="sticky bottom-0 z-10 rounded-b-card border-t border-line bg-subtle px-4 py-3" data-plan-actions>
                @if ($canApprove)
                    @if ($reviewer)
                        <p class="mb-2 text-xs text-fg-muted" data-plan-reviewer>{{ $reviewer->is(auth()->user()) ? 'You were asked to review this version. Approve it or ask for changes.' : $reviewer->name.' can approve this version or ask for changes. You can still approve it yourself.' }}</p>
                    @endif
                    <div class="flex flex-wrap items-center gap-2" data-plan-buttons>
                        @if ($target && ! $target['blocked'])
                            <x-lifna::button type="button" icon="lucide:git-pull-request" class="max-sm:h-10" data-lifna-open="add-to-pull-request-{{ $plan->id }}">Approve and add to {{ $targetLabel }}</x-lifna::button>
                        @elseif (! $target && ! ($buildsOn['blocked'] ?? null))
                        <form method="POST" action="{{ route('projects.tasks.plans.approve', [$project, $task, $plan]) }}">
                            @csrf
                            @if ($task->hasOpenPullRequest())
                                {{-- A follow-up goes on to the open pull request, so say where it will land. --}}
                                <x-lifna::button icon="lucide:git-pull-request" class="max-sm:h-10">Approve and add to #{{ $task->pull_request_number }}</x-lifna::button>
                            @else
                                <x-lifna::button icon="lucide:check" class="max-sm:h-10">Approve plan</x-lifna::button>
                            @endif
                        </form>
                        @endif
                        <x-lifna::button variant="secondary" icon="lucide:pencil" class="max-sm:h-10" data-plan-mode="changes" aria-expanded="false" aria-controls="plan-changes-{{ $plan->id }}">Request changes</x-lifna::button>
                        <x-lifna::button variant="ghost" icon="lucide:circle-x" class="max-sm:h-10" data-plan-mode="reject" aria-expanded="false" aria-controls="plan-reject-{{ $plan->id }}">Reject plan</x-lifna::button>
                        @if (($reviewCandidates ?? collect())->isNotEmpty() && ! $reviewer)
                            <x-lifna::button variant="ghost" icon="lucide:user-plus" class="max-sm:h-10" data-plan-mode="review" data-ask-reviewer aria-expanded="false" aria-controls="plan-review-{{ $plan->id }}">Ask someone to review</x-lifna::button>
                        @endif
                    </div>
                    <form id="plan-changes-{{ $plan->id }}" method="POST" action="{{ route('projects.tasks.plans.changes', [$project, $task, $plan]) }}" hidden data-plan-panel="changes" data-request-changes>
                        @csrf
                        <label for="note-{{ $plan->id }}" class="text-sm font-medium text-fg">What should change?</label>
                        <x-lifna::textarea id="note-{{ $plan->id }}" name="note" rows="3" required maxlength="5000" placeholder="Pilot will revise the plan and ask again." class="mt-1.5" />
                        <div class="mt-2 flex flex-wrap gap-2">
                            <x-lifna::button icon="lucide:send" class="max-sm:h-10">Send to Pilot</x-lifna::button>
                            <x-lifna::button type="button" variant="ghost" class="max-sm:h-10" data-plan-mode="">Cancel</x-lifna::button>
                        </div>
                    </form>
                    <form id="plan-reject-{{ $plan->id }}" method="POST" action="{{ route('projects.tasks.plans.reject', [$project, $task, $plan]) }}" hidden data-plan-panel="reject" data-reject-plan>
                        @csrf
                        @if ($canComment)
                            <fieldset class="space-y-2">
                                <legend class="mb-2 text-sm font-medium text-fg">Reject plan v{{ $plan->version }}. What should happen instead?</legend>
                                @foreach ([
                                    ['1', "Comment on {$task->external_id}", 'Pilot drafts the comment. You read and edit it before it is posted, then the task is done.'],
                                    ['0', 'Finish without a comment', 'The task is done and nothing is sent to Jira.'],
                                ] as [$value, $choice, $consequence])
                                    <label class="flex cursor-pointer items-start gap-2.5 rounded-control border border-line bg-surface px-3 py-2.5 has-[:checked]:border-fg">
                                        <input type="radio" name="comment" value="{{ $value }}" @checked($value === '1') class="mt-0.5 h-4 w-4 border-line-control text-accent focus:ring-accent">
                                        <span class="min-w-0 text-sm"><span class="block font-medium text-fg">{{ $choice }}</span><span class="block text-xs text-fg-muted">{{ $consequence }}</span></span>
                                    </label>
                                @endforeach
                            </fieldset>
                        @else
                            <p class="text-sm font-medium text-fg">Reject plan v{{ $plan->version }}?</p>
                            <p class="mt-0.5 text-xs text-fg-muted">{{ $task->hasOpenPullRequest() ? 'Nothing is added, and the open pull request stays as it is.' : 'Nothing is built, and the task is done.' }}</p>
                        @endif
                        <label for="reason-{{ $plan->id }}" class="mt-3 block text-sm font-medium text-fg">Why isn't it needed? <span class="font-normal text-fg-muted">Optional</span></label>
                        <x-lifna::textarea id="reason-{{ $plan->id }}" name="reason" rows="2" maxlength="5000" :placeholder="$canComment ? 'Pilot uses this in the comment.' : ''" class="mt-1.5" />
                        <div class="mt-2 flex flex-wrap gap-2">
                            <x-lifna::button icon="lucide:circle-x" class="max-sm:h-10">Reject plan</x-lifna::button>
                            <x-lifna::button type="button" variant="ghost" class="max-sm:h-10" data-plan-mode="">Cancel</x-lifna::button>
                        </div>
                    </form>
                    @if (($reviewCandidates ?? collect())->isNotEmpty() && ! $reviewer)
                        <form id="plan-review-{{ $plan->id }}" method="POST" action="{{ route('projects.tasks.plans.reviewer', [$project, $task, $plan]) }}" hidden data-plan-panel="review">
                            @csrf
                            <fieldset class="space-y-2">
                                <legend class="text-sm font-medium text-fg">Who should review plan v{{ $plan->version }}?</legend>
                                @foreach ($reviewCandidates as $candidate)
                                    <label @class(['flex items-start gap-2.5 rounded-control border border-line bg-surface px-3 py-2.5 has-[:checked]:border-fg', 'cursor-not-allowed opacity-60' => ! $candidate['allowed'], 'cursor-pointer' => $candidate['allowed']])>
                                        <input type="radio" name="reviewer_id" value="{{ $candidate['user']->id }}" required @disabled(! $candidate['allowed']) class="mt-0.5 h-4 w-4 border-line-control text-accent focus:ring-accent">
                                        <span class="min-w-0 text-sm"><span class="block font-medium text-fg">{{ $candidate['user']->name }}</span><span class="block text-xs text-fg-muted">{{ $candidate['note'] }}</span></span>
                                    </label>
                                @endforeach
                            </fieldset>
                            <p class="mt-2 text-xs text-fg-muted">Reviewers are checked for repository access before they can be asked. They get an email and see the plan under Needs you.</p>
                            <div class="mt-2 flex flex-wrap gap-2">
                                <x-lifna::button icon="lucide:user-plus" class="max-sm:h-10">Ask to review</x-lifna::button>
                                <x-lifna::button type="button" variant="ghost" class="max-sm:h-10" data-plan-mode="">Cancel</x-lifna::button>
                            </div>
                        </form>
                    @endif
                @else
                    <p class="text-xs text-fg-muted">{{ $project->organisation->approversLabel() }} can approve this plan.</p>
                @endif
            </footer>
        @elseif ($status === 'changes_requested' && $plan->decision_note)
            <p class="border-t border-line px-4 py-2 text-sm text-fg-muted"><span class="sr-only">Requested change: </span>“{{ $plan->decision_note }}”</p>
        @elseif ($status === 'rejected')
            <p class="border-t border-line px-4 py-2 text-sm text-fg-muted" data-plan-rejected>Rejected by {{ $plan->decider?->name ?? 'a former member' }}{{ $plan->decision_note ? ': “'.$plan->decision_note.'”' : '' }}</p>
        @endif
    </section>
    @if ($target && ! $target['blocked'] && $canApprove)
        {{-- In a box of its own, as for removing a repository, so the conversation's spacing leaves the dialog centred. --}}
        <div>
            <x-lifna::confirm-modal :id="'add-to-pull-request-'.$plan->id" :title="'Add commits to '.$targetLabel.'?'" confirm-tone="warning"
                :message="$target['author'].' opened this pull request, not this task. Approving plan v'.$plan->version.' lets Pilot push to its branch.'"
                :confirm-label="'Approve and push to '.$targetLabel" :action="route('projects.tasks.plans.approve', [$project, $task, $plan])">
                <x-slot:extra>
                    <dl class="space-y-2 rounded-control border border-line bg-subtle px-3 py-2.5">
                        <div><dt class="text-xs text-fg-muted">Pull request</dt><dd class="font-medium text-fg [overflow-wrap:anywhere]">{{ $targetLabel }} {{ $target['title'] }}</dd></div>
                        <div><dt class="text-xs text-fg-muted">Branch</dt><dd class="font-mono text-xs text-fg [overflow-wrap:anywhere]">{{ $target['branch'] }}</dd></div>
                        <div><dt class="text-xs text-fg-muted">Repository</dt><dd class="font-mono text-xs text-fg [overflow-wrap:anywhere]">{{ $targetRepository?->full_name }}</dd></div>
                        @if ($targetDeletes = count(\App\Services\Tasks\PlanSections::deletions((string) $plan->body, $repositories->count() > 1 ? $targetRepository?->full_name : null)))
                            <div data-target-deletes><dt class="text-xs text-fg-muted">Files deleted</dt><dd class="font-medium text-fg">{{ $targetDeletes }}, listed in the plan</dd></div>
                        @endif
                    </dl>
                    <p class="mt-3 text-fg-muted">{{ $targetNote }}</p>
                </x-slot:extra>
                <x-slot:form>
                    <input type="hidden" name="pull_request" value="{{ $target['number'] }}">
                    <input type="hidden" name="branch" value="{{ $target['branch'] }}">
                </x-slot:form>
            </x-lifna::confirm-modal>
        </div>
    @endif
@endif
