@php
    use App\Services\Workflows\WorkflowSettings;
    $lanes = \App\Services\Workflows\WorkflowSteps::lanes($settings);
    $problems = $settings->problems();
    $bag = $errors->getBag('workflow'.$workflow->id);
    $check = 'mt-0.5 h-4 w-4 flex-shrink-0 rounded-[4px] border-line-control bg-surface text-accent transition-colors focus:ring-2 focus:ring-accent/25 focus:ring-offset-0';
    $radio = 'h-4 w-4 border-line-control bg-surface text-accent-fg focus:ring-accent';
@endphp
<x-layouts.app :title="$workflow->name.' workflow'" width="max-w-6xl" settings="workflows">
    <x-lifna::page-header :title="$workflow->name" icon="lucide:workflow"
        :breadcrumbs="[['label' => 'Workflows', 'url' => route('settings.workflows')], ['label' => $workflow->name]]">
        <x-slot:subtitle>
            <span class="flex flex-wrap items-center gap-2">
                @if ($workflow->is_default)
                    <x-lifna::badge tone="accent">Team default</x-lifna::badge>
                @endif
                <x-lifna::badge :tone="$isDraft ? 'warning' : 'success'" data-workflow-state="{{ $isDraft ? 'draft' : 'published' }}">{{ $isDraft ? 'Draft changes' : 'Published' }}</x-lifna::badge>
                <span>Version {{ $workflow->latestVersion->version }} is in use{{ $isDraft && $workflow->draft_at ? '. Draft saved '.$workflow->draft_at->diffForHumans().($workflow->draftAuthor ? ' by '.$workflow->draftAuthor->name : '') : '' }}.</span>
            </span>
        </x-slot:subtitle>
    </x-lifna::page-header>

    @if ($problems)
        <x-lifna::alert tone="warning" title="Fix these before publishing" class="mb-6" data-workflow-problems>
            <ul class="list-disc space-y-1 pl-5">
                @foreach ($problems as $problem)
                    <li>{{ $problem }}</li>
                @endforeach
            </ul>
        </x-lifna::alert>
    @endif

    <form method="POST" action="{{ route('settings.workflows.update', $workflow) }}" id="workflow-form" data-workflow-builder>
        @csrf
        @method('PUT')

        <div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_22rem]">
            <div class="min-w-0 space-y-6">
                @if ($canManage)
                    <div class="max-w-sm">
                        <x-lifna::label for="workflow-name">Name</x-lifna::label>
                        <x-lifna::input id="workflow-name" name="name" :value="old('name', $workflow->name)" maxlength="80" required :invalid="$bag->has('name')" />
                        <x-lifna::field-error :messages="$bag->get('name')" />
                    </div>
                @endif

                {{-- The four states never change. Steps sit inside them, joined in the order a task meets them. --}}
                <ol class="grid gap-3 md:grid-cols-2 2xl:grid-cols-4" aria-label="Workflow steps by Pilot state" data-workflow-lanes>
                    @foreach ($lanes as $lane)
                        <li class="rounded-card border border-line bg-surface" data-lane="{{ $lane['key'] }}">
                            <h2 class="flex items-center gap-2 border-b border-line px-3 py-2.5 text-sm font-semibold text-fg">
                                <span class="flex h-5 w-5 items-center justify-center rounded-full bg-subtle font-mono text-2xs text-fg-muted" aria-hidden="true">{{ $loop->iteration }}</span>
                                {{ $lane['title'] }}
                            </h2>
                            <ol class="space-y-0 p-2">
                                @foreach ($lane['steps'] as $step)
                                    <li class="relative">
                                        @unless ($loop->first)
                                            <span class="ml-[1.375rem] block h-3 w-px bg-line-strong" aria-hidden="true"></span>
                                        @endunless
                                        <a href="#step-{{ $step['key'] }}" data-step="{{ $step['key'] }}" data-step-state="{{ $step['state'] }}"
                                            @class([
                                                'group flex min-h-11 items-start gap-2.5 rounded-control border px-2.5 py-2 text-left transition-colors hover:border-line-strong hover:bg-subtle aria-[current=true]:border-fg aria-[current=true]:bg-subtle',
                                                'border-line bg-surface' => $step['state'] !== 'off',
                                                'border-dashed border-line-strong bg-transparent' => $step['state'] === 'off',
                                            ])>
                                            <iconify-icon icon="{{ $step['state'] === 'off' ? 'lucide:plus' : $step['icon'] }}" @class(['mt-0.5 text-base', 'text-fg-muted' => true]) aria-hidden="true"></iconify-icon>
                                            <span class="min-w-0 flex-1">
                                                <span class="flex flex-wrap items-center gap-x-1.5 text-sm font-medium {{ $step['state'] === 'off' ? 'text-fg-muted' : 'text-fg' }}">
                                                    {{ $step['title'] }}
                                                    @if ($step['state'] === 'off')
                                                        <span class="text-xs font-normal">Off</span>
                                                    @elseif ($step['gate'] ?? false)
                                                        <span class="inline-flex items-center gap-1 text-xs font-normal text-fg-muted"><iconify-icon icon="lucide:user-check" aria-hidden="true"></iconify-icon>Approval</span>
                                                    @endif
                                                </span>
                                                <span class="mt-0.5 block text-xs leading-5 text-fg-muted">{{ $step['detail'] }}</span>
                                            </span>
                                        </a>
                                    </li>
                                @endforeach
                            </ol>
                        </li>
                    @endforeach
                </ol>

                <div class="grid gap-6 md:grid-cols-2">
                    <x-lifna::card :level="2" title="Used by" padding="p-0">
                        @forelse ($repositories as $repository)
                            <p class="border-t border-line px-5 py-2.5 font-mono text-sm text-fg">{{ $repository->full_name }}</p>
                        @empty
                            <p class="px-5 pb-5 text-sm text-fg-muted">No repositories follow it yet. Choose it in a repository's settings.</p>
                        @endforelse
                    </x-lifna::card>
                    <x-lifna::card :level="2" title="Published versions" padding="p-0" data-workflow-versions>
                        @foreach ($versions as $version)
                            <p class="flex items-center justify-between gap-3 border-t border-line px-5 py-2.5 text-sm">
                                <span class="font-medium text-fg">Version {{ $version->version }}@if ($loop->first) <span class="font-normal text-fg-muted">in use</span>@endif</span>
                                <span class="text-xs text-fg-muted">{{ $version->creator?->name ?? 'Pilot' }} · {{ $version->created_at?->diffForHumans() }}</span>
                            </p>
                        @endforeach
                    </x-lifna::card>
                </div>
            </div>

            {{-- Settings for the step chosen on the left. Without JavaScript every step's settings show, one after another. --}}
            <aside class="min-w-0 xl:sticky xl:top-20 xl:self-start" aria-label="Step settings" data-step-panels>
                <fieldset @disabled(! $canManage) class="space-y-4">
                    <x-lifna::card :level="2" id="step-scan" title="Security scan" subtitle="Looks for dependencies with known vulnerabilities and starts a task to update them." data-step-panel="scan">
                        <x-lifna::label for="security-scan">Scan the repositories that follow this workflow</x-lifna::label>
                        <x-lifna::select id="security-scan" name="security_scan" data-step-input>
                            @foreach (WorkflowSettings::SECURITY_SCANS as $value => $label)
                                <option value="{{ $value }}" @selected($settings->securityScan === $value)>{{ $label }}</option>
                            @endforeach
                        </x-lifna::select>
                        <div class="mt-4">
                            <x-lifna::label for="security-tickets">Ticket for each vulnerability</x-lifna::label>
                            <x-lifna::select id="security-tickets" name="security_tickets" data-step-input>
                                @foreach (WorkflowSettings::SECURITY_TICKETS as $value => $label)
                                    <option value="{{ $value }}" @selected($settings->securityTickets === $value)>{{ $label }}</option>
                                @endforeach
                            </x-lifna::select>
                            <p class="mt-1.5 text-xs text-fg-muted">Pilot never makes a second ticket for the same vulnerability in the same repository, and the workflow runs without a ticket provider.</p>
                        </div>
                        <div class="mt-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-1" data-security-ticket-destination>
                            <div>
                                <x-lifna::label for="security-ticket-project">Jira project key</x-lifna::label>
                                <x-lifna::input id="security-ticket-project" name="security_ticket_project" :value="$settings->securityTicketProject" placeholder="SEC" maxlength="20" autocapitalize="characters" data-step-input />
                            </div>
                            <div>
                                <x-lifna::label for="security-ticket-type">Issue type</x-lifna::label>
                                <x-lifna::input id="security-ticket-type" name="security_ticket_type" :value="$settings->securityTicketType" placeholder="Task" maxlength="60" data-step-input />
                            </div>
                            <div>
                                <x-lifna::label for="security-ticket-labels">Labels</x-lifna::label>
                                <x-lifna::input id="security-ticket-labels" name="security_ticket_labels" :value="$settings->securityTicketLabels" placeholder="security, dependencies" maxlength="190" data-step-input />
                            </div>
                            <div>
                                <x-lifna::label for="security-ticket-priority">Priority</x-lifna::label>
                                <x-lifna::input id="security-ticket-priority" name="security_ticket_priority" :value="$settings->securityTicketPriority" placeholder="High" maxlength="60" data-step-input />
                            </div>
                            <div class="sm:col-span-2 xl:col-span-1">
                                <x-lifna::label for="security-ticket-assignee">Default assignee</x-lifna::label>
                                <x-lifna::input id="security-ticket-assignee" name="security_ticket_assignee" :value="$settings->securityTicketAssignee" placeholder="Jira account ID" maxlength="128" data-step-input />
                                <p class="mt-1.5 text-xs text-fg-muted">Leave the project empty when your team has no ticket provider. Priority and assignee are optional.</p>
                            </div>
                        </div>
                    </x-lifna::card>

                    <x-lifna::card :level="2" id="step-plan" title="Plan" subtitle="Pilot reads the code, asks what it needs to and writes a plan with test steps." data-step-panel="plan">
                        <label class="flex items-start gap-2 text-sm text-fg">
                            <input type="hidden" name="live_site" value="0">
                            <input type="checkbox" name="live_site" value="1" @checked($settings->liveSite) class="mt-0.5 h-4 w-4 flex-shrink-0 rounded-[4px] border-line-control bg-surface text-accent transition-colors focus:ring-2 focus:ring-accent/25 focus:ring-offset-0" data-step-input>
                            <span>Read the live site's errors and logs while planning, where a repository is linked to its hosting</span>
                        </label>
                    </x-lifna::card>

                    <x-lifna::card :level="2" id="step-review" title="Plan review" subtitle="A person always approves the plan before any code is written. This step can't be removed." data-step-panel="review">
                        <x-lifna::label for="plan-approvals">Approvers needed</x-lifna::label>
                        <x-lifna::select id="plan-approvals" name="plan_approvals" class="max-w-[8rem]" data-step-input>
                            @foreach (range(1, WorkflowSettings::MAX_PLAN_APPROVALS) as $count)
                                <option value="{{ $count }}" @selected($settings->planApprovals === $count)>{{ $count }}</option>
                            @endforeach
                        </x-lifna::select>
                        <p class="mt-1.5 text-xs text-fg-muted">Each approval must come from a different person your team chose as an approver. A plan that changes materially after approval needs approving again.</p>
                    </x-lifna::card>

                    <x-lifna::card :level="2" id="step-build" title="Build" subtitle="Pilot writes the approved change on a branch and opens a pull request." data-step-panel="build">
                        <label class="flex items-start gap-2 text-sm text-fg">
                            <input type="hidden" name="build" value="0">
                            <input type="checkbox" name="build" value="1" @checked($settings->build) class="mt-0.5 h-4 w-4 flex-shrink-0 rounded-[4px] border-line-control bg-surface text-accent transition-colors focus:ring-2 focus:ring-accent/25 focus:ring-offset-0" data-step-input>
                            <span>Write the change and open a pull request</span>
                        </label>
                        <p class="mt-1.5 pl-6 text-xs text-fg-muted">Turned off, this is an investigation-only workflow: the approved plan is the outcome and no code is written.</p>
                    </x-lifna::card>

                    <x-lifna::card :level="2" id="step-followups" title="Pull request follow-ups" subtitle="What Pilot may do while its pull request is open." data-step-panel="followups">
                        <div class="space-y-3 text-sm text-fg">
                            <label class="flex items-start gap-2">
                                <input type="hidden" name="answer_reviews" value="0">
                                <input type="checkbox" name="answer_reviews" value="1" @checked($settings->answerReviews) class="mt-0.5 h-4 w-4 flex-shrink-0 rounded-[4px] border-line-control bg-surface text-accent transition-colors focus:ring-2 focus:ring-accent/25 focus:ring-offset-0" data-step-input>
                                <span>Answer reviews and comments from people with write access. Any change it suggests is a new plan that needs approval.</span>
                            </label>
                            <label class="flex items-start gap-2">
                                <input type="hidden" name="fix_failed_checks" value="0">
                                <input type="checkbox" name="fix_failed_checks" value="1" @checked($settings->fixFailedChecks) class="mt-0.5 h-4 w-4 flex-shrink-0 rounded-[4px] border-line-control bg-surface text-accent transition-colors focus:ring-2 focus:ring-accent/25 focus:ring-offset-0" data-step-input>
                                <span>Fix failed checks on its own, without waiting for approval.</span>
                            </label>
                            <div class="flex flex-wrap items-center gap-2 pl-6 text-fg-muted">
                                <label for="check-fix-limit">Stop and ask after</label>
                                <input type="number" id="check-fix-limit" name="check_fix_limit" min="1" max="{{ WorkflowSettings::MAX_CHECK_FIX_LIMIT }}" value="{{ old('check_fix_limit', $settings->checkFixLimit) }}" data-step-input
                                    class="w-16 rounded-control border-line-control bg-surface py-1 text-sm text-fg shadow-surface focus:border-accent focus:ring-accent">
                                <span>automatic attempts. Pilot then explains what it tried and waits for you.</span>
                            </div>
                            <label class="flex items-start gap-2">
                                <input type="hidden" name="resolve_conflicts" value="0">
                                <input type="checkbox" name="resolve_conflicts" value="1" @checked($settings->resolveConflicts) class="mt-0.5 h-4 w-4 flex-shrink-0 rounded-[4px] border-line-control bg-surface text-accent transition-colors focus:ring-2 focus:ring-accent/25 focus:ring-offset-0" data-step-input>
                                <span>Resolve merge conflicts on its own, once per commit. Turned off, people can still ask it to from the task.</span>
                            </label>
                        </div>
                        <p class="mt-3 text-xs text-fg-muted">Turned off, Pilot still shows the activity in the task, and you can ask for a follow-up in the chat.</p>
                    </x-lifna::card>

                    <x-lifna::card :level="2" id="step-code-review" title="Code review" subtitle="People review the pull request on GitHub or GitLab. Pilot records approvals and requests for changes, and never approves its own work." data-step-panel="code-review">
                        <p class="text-sm text-fg-muted">There is nothing to set here. Branch protection in your Git host decides who must review.</p>
                    </x-lifna::card>

                    <x-lifna::card :level="2" id="step-uat" title="UAT" subtitle="Someone tests the change and signs it off." data-step-panel="uat">
                        <label class="flex items-start gap-2 text-sm text-fg">
                            <input type="hidden" name="uat" value="0">
                            <input type="checkbox" name="uat" value="1" @checked($settings->uat) class="mt-0.5 h-4 w-4 flex-shrink-0 rounded-[4px] border-line-control bg-surface text-accent transition-colors focus:ring-2 focus:ring-accent/25 focus:ring-offset-0" data-step-input>
                            <span>Someone tests the change before it's done</span>
                        </label>
                        <fieldset class="mt-3 pl-6">
                            <legend class="text-xs font-medium text-fg-muted">Where it sits</legend>
                            <div class="mt-1.5 space-y-2 text-sm text-fg">
                                <label class="flex items-center gap-2"><input type="radio" name="uat_before_merge" value="1" @checked($settings->uatBeforeMerge) class="{{ $radio }}" data-step-input> Before the pull request is merged</label>
                                <label class="flex items-center gap-2"><input type="radio" name="uat_before_merge" value="0" @checked(! $settings->uatBeforeMerge) class="{{ $radio }}" data-step-input> After it's merged</label>
                            </div>
                        </fieldset>
                        <p class="mt-2 pl-6 text-xs text-fg-muted">Most teams test a preview of the pull request first. Choose after if UAT happens on a shared test site once changes are merged.</p>
                    </x-lifna::card>

                    <x-lifna::card :level="2" id="step-merge" title="Merge" subtitle="People merge in GitHub or GitLab. Pilot never merges or deploys, and no setting changes that." data-step-panel="merge">
                        <p class="text-sm text-fg-muted">This step can't be removed or automated.</p>
                    </x-lifna::card>

                    <x-lifna::card :level="2" id="step-tickets" title="Ticket updates" subtitle="What happens to the task's Jira ticket as the task moves on. Pilot's own states never depend on the ticket." data-step-panel="tickets">
                        <div class="space-y-2 text-sm text-fg">
                            <label class="flex items-start gap-2"><input type="radio" name="ticket_updates" value="suggest" @checked($settings->ticketUpdates === 'suggest') class="{{ $radio }} mt-0.5" data-step-input>
                                <span>Suggest each update<span class="block text-xs text-fg-muted">A person accepts, changes or declines every status move and comment.</span></span></label>
                            <label class="flex items-start gap-2"><input type="radio" name="ticket_updates" value="automatic" @checked($settings->ticketUpdates === 'automatic') class="{{ $radio }} mt-0.5" data-step-input>
                                <span>Send updates automatically<span class="block text-xs text-fg-muted">Uses the moves and comments chosen for each Jira project in the repository defaults.</span></span></label>
                        </div>
                    </x-lifna::card>
                </fieldset>
            </aside>
        </div>

        @if ($canManage)
            {{-- Pinned so saving is in reach however long the page is; it never covers a control because the form ends above it. --}}
            <div class="sticky bottom-0 z-10 -mx-4 mt-6 flex flex-wrap items-center gap-2 border-t border-line bg-canvas/95 px-4 py-3 backdrop-blur sm:-mx-6 sm:px-6 lg:-mx-8 lg:px-8" data-workflow-actions>
                <x-lifna::button name="action" value="publish" icon="lucide:check">Publish</x-lifna::button>
                <x-lifna::button name="action" value="draft" variant="secondary" icon="lucide:save">Save draft</x-lifna::button>
                @if ($isDraft)
                    <x-lifna::button type="submit" form="discard-draft" variant="ghost">Discard draft</x-lifna::button>
                @endif
                <p class="hidden min-w-0 flex-1 text-xs text-fg-muted sm:block">Publishing makes a new version for new tasks. Tasks under way keep the version they started with.</p>
            </div>
        @else
            <p class="mt-6 text-sm text-fg-muted">Owners and admins can change workflows.</p>
        @endif
    </form>
    @if ($canManage && $isDraft)
        <form id="discard-draft" method="POST" action="{{ route('settings.workflows.draft.destroy', $workflow) }}">
            @csrf
            @method('DELETE')
        </form>
    @endif
</x-layouts.app>
