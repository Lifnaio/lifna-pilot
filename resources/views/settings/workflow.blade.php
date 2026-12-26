@php
    use App\Services\Workflows\WorkflowSettings;
    $problems = $settings->problems();
    $bag = $errors->getBag('workflow'.$workflow->id);
    $version = $workflow->latestVersion->version;
    $steps = [
        'plan' => ['Plan', 'How should Pilot plan the work?', 'Pilot reads the code, asks what it needs to know and writes a plan with test steps.'],
        'build' => ['Build', 'What happens once a plan is approved?', 'Pilot works on its own branch, never on your main one.'],
        'followups' => ['Pull request', 'What may Pilot do while its pull request is open?', 'Anything you turn off still shows in the task, and you can ask for it in the chat.'],
        'uat' => ['Testing', 'When does someone test the change?', 'One person tests it and signs it off. This is often called UAT.'],
        'tickets' => ['Jira ticket', 'How should comments reach the Jira ticket?', 'Pilot always asks before it moves a ticket to another status.'],
        'scan' => ['Security scan', 'Should Pilot look for vulnerable packages every day?', 'When it finds one, it starts a task to update the package. That task follows this workflow.'],
        'check' => ['Check and publish', $canManage ? 'Check your workflow' : 'What this workflow does', 'This is what happens to every new task, from start to finish.'],
    ];
    // What the version in use says, so the last step can show what a draft or an unsaved change does to it.
    $values = fn (WorkflowSettings $of) => [
        'live_site' => $of->liveSite ? '1' : '0', 'plan_approvals' => (string) $of->planApprovals, 'build' => $of->build ? '1' : '0',
        'answer_reviews' => $of->answerReviews, 'fix_failed_checks' => $of->fixFailedChecks, 'check_fix_limit' => (string) $of->checkFixLimit, 'resolve_conflicts' => $of->resolveConflicts,
        'testing' => ! $of->uat ? 'none' : ($of->uatBeforeMerge ? 'before' : 'after'), 'ticket_updates' => $of->ticketUpdates,
        'security_scan' => $of->securityScan, 'security_tickets' => $of->securityTickets,
        ...collect(['project' => $of->securityTicketProject, 'type' => $of->securityTicketType, 'labels' => $of->securityTicketLabels, 'priority' => $of->securityTicketPriority, 'assignee' => $of->securityTicketAssignee])
            ->mapWithKeys(fn ($value, $field) => ['security_ticket_'.$field => $value])->all(),
    ];
    // Everything a task goes through, in order. Rows without a step can't be changed.
    $summary = [
        'Plan' => [
            ['scan', 'lucide:shield-check', 'Security scan', ''],
            ['plan', 'lucide:clipboard-list', 'Plan', 'reads'],
            ['plan', 'lucide:clipboard-check', 'Plan approval', 'approvals'],
        ],
        'Implement' => [
            ['build', 'lucide:hammer', 'Build', ''],
            ['followups', 'lucide:message-square-code', 'Pull request', ''],
        ],
        'Awaiting feedback' => [
            [null, 'lucide:eye', 'Code review', 'People review the pull request'],
            ['uat', 'lucide:flask-conical', 'Testing', ''],
            [null, 'lucide:git-merge', 'Merge', 'A person merges. Pilot never merges or deploys'],
        ],
        'Done' => [
            ['tickets', 'lucide:ticket', 'Jira ticket', ''],
        ],
    ];
@endphp
<x-layouts.app :title="$workflow->name.' workflow'" width="max-w-5xl" settings="workflows">
    <x-lifna::page-header :title="$workflow->name" icon="lucide:workflow"
        :breadcrumbs="[['label' => 'Workflows', 'url' => route('settings.workflows')], ['label' => $workflow->name]]">
        <x-slot:subtitle>
            <span class="flex flex-wrap items-center gap-2">
                @if ($workflow->is_default)
                    <x-lifna::badge>Team default</x-lifna::badge>
                @endif
                @if ($isDraft)
                    <x-lifna::badge tone="warning" data-workflow-state="draft">Draft not published</x-lifna::badge>
                @endif
                <span>Version {{ $version }} is in use</span>
            </span>
        </x-slot:subtitle>
        @if ($canManage && $isDraft)
            <x-slot:actions>
                <x-lifna::button type="submit" form="discard-draft" variant="secondary">Discard draft</x-lifna::button>
            </x-slot:actions>
        @endif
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

    <form method="POST" action="{{ route('settings.workflows.update', $workflow) }}" id="workflow-form" data-workflow-builder data-busy-on-submit data-draft="{{ $isDraft ? 'true' : 'false' }}" data-published="{{ json_encode($values($published)) }}" @unless ($canManage) data-view-only @endunless>
        @csrf
        @method('PUT')
        <input type="hidden" name="step" value="">
        <div @class(['grid gap-4', 'lg:grid-cols-[15rem_minmax(0,1fr)] lg:gap-8' => $canManage])>
            {{-- Wide screens list every step with its answer, and any of them can be opened. --}}
            <nav aria-label="Workflow steps" class="max-lg:hidden" data-steps hidden>
                <ol class="space-y-0.5">
                    @foreach ($steps as $key => [$title])
                        <li>
                            <button type="button" data-go="{{ $key }}" data-rail="{{ $key }}" class="flex w-full items-start gap-3 rounded-control px-2.5 py-2 text-left transition-colors hover:bg-subtle focus-visible:outline focus-visible:outline-2 focus-visible:outline-accent aria-[current=step]:bg-subtle disabled:cursor-default disabled:hover:bg-transparent">
                                <span class="mt-px flex h-5 w-5 flex-shrink-0 items-center justify-center rounded-full bg-subtle font-mono text-2xs text-fg-muted [[aria-current=step]>&]:bg-fg [[aria-current=step]>&]:text-fg-inverse" data-number aria-hidden="true">{{ $loop->iteration }}</span>
                                <span class="min-w-0">
                                    <span class="block text-sm font-medium text-fg [:disabled>span>&]:text-fg-muted">{{ $title }}</span>
                                    <span class="mt-0.5 block text-xs text-fg-muted" data-answer="{{ $key }}"></span>
                                    <span class="mt-0.5 flex items-center gap-1.5 text-xs text-fg" data-changed="{{ $key }}" hidden><x-lifna::status-dot tone="warning" aria-hidden="true" /> Changed</span>
                                </span>
                            </button>
                        </li>
                    @endforeach
                </ol>
            </nav>

            <div class="min-w-0">
                {{-- Phones and tablets get the position and a way straight to the end. --}}
                <div class="mb-3 lg:hidden" data-progress hidden>
                    <div class="flex min-h-11 items-center justify-between gap-3 text-sm">
                        <p class="text-fg-muted" data-position></p>
                        <button type="button" data-go="check" data-skip class="min-h-11 font-medium text-fg underline-offset-4 hover:underline">Skip to the end</button>
                    </div>
                    <div class="flex gap-1.5" aria-hidden="true">
                        @foreach ($steps as $key => $step)
                            <span class="h-1 flex-1 rounded-full bg-line-strong data-[on]:bg-fg" data-segment="{{ $key }}"></span>
                        @endforeach
                    </div>
                </div>

                <fieldset @disabled(! $canManage) class="rounded-card border border-line bg-surface shadow-surface">
                    @foreach ($steps as $key => [$title, $question, $help])
                        <section data-step-panel="{{ $key }}" id="step-{{ $key }}" aria-labelledby="question-{{ $key }}" class="p-5 sm:p-7">
                            <h2 id="question-{{ $key }}" tabindex="-1" class="text-lg font-semibold text-fg outline-none">{{ $question }}</h2>
                            <p class="mt-1 text-sm text-fg-muted">{{ $help }}</p>
                            <div class="mt-5">
                            @switch($key)
                                @case('plan')
                                    <fieldset>
                                        <legend class="mb-2 text-sm font-medium text-fg">What it reads</legend>
                                        <div class="grid gap-2">
                                            <x-lifna::choice-card name="live_site" value="0" label="The code" :checked="! $settings->liveSite" />
                                            <x-lifna::choice-card name="live_site" value="1" label="The code, and the live site's errors and logs" description="Good for bugs. Works where a repository is linked to its hosting." :checked="$settings->liveSite" />
                                        </div>
                                    </fieldset>
                                    <fieldset class="mt-6">
                                        <legend class="mb-2 text-sm font-medium text-fg">How many people approve each plan</legend>
                                        <div class="grid grid-cols-3 gap-2">
                                            @foreach ([1 => 'One', 2 => 'Two', 3 => 'Three'] as $count => $label)
                                                <x-lifna::choice-card name="plan_approvals" :value="$count" :label="$label" :checked="$settings->planApprovals === $count" />
                                            @endforeach
                                        </div>
                                        <p class="mt-2 text-xs text-fg-muted">Pilot writes no code until a plan is approved. That can't be turned off.</p>
                                    </fieldset>
                                    @break
                                @case('build')
                                    <div class="grid gap-2" role="radiogroup" aria-labelledby="question-build">
                                        <x-lifna::choice-card name="build" value="1" label="Pilot writes the change" description="It opens a pull request for your team to review." :checked="$settings->build" />
                                        <x-lifna::choice-card name="build" value="0" label="Stop at the plan" description="For investigations. The approved plan is the result and no code is written." :checked="! $settings->build" />
                                    </div>
                                    @break
                                @case('followups')
                                    <div class="divide-y divide-line border-y border-line">
                                        @foreach ([
                                            ['answer_reviews', $settings->answerReviews, 'Answer reviews and comments', 'If a reply needs a code change, Pilot writes a new plan for approval first.'],
                                            ['fix_failed_checks', $settings->fixFailedChecks, 'Fix failed checks', 'Without waiting for approval.'],
                                            ['resolve_conflicts', $settings->resolveConflicts, 'Resolve merge conflicts', 'Once for each commit.'],
                                        ] as [$name, $on, $label, $description])
                                            <div class="py-3.5">
                                                <div class="flex items-start justify-between gap-4">
                                                    <label for="{{ $name }}" class="min-w-0 cursor-pointer">
                                                        <span class="block text-sm font-medium text-fg">{{ $label }}</span>
                                                        <span class="mt-0.5 block text-xs text-fg-muted">{{ $description }}</span>
                                                    </label>
                                                    <input type="hidden" name="{{ $name }}" value="0">
                                                    <x-lifna::toggle :id="$name" :name="$name" value="1" :checked="$on" />
                                                </div>
                                                @if ($name === 'fix_failed_checks')
                                                    <div class="mt-3 flex flex-wrap items-center gap-2 text-sm text-fg" data-fix-limit>
                                                        <label for="check-fix-limit">Stop and ask me after</label>
                                                        <x-lifna::select id="check-fix-limit" name="check_fix_limit" class="!w-auto">
                                                            @foreach (range(1, WorkflowSettings::MAX_CHECK_FIX_LIMIT) as $count)
                                                                <option value="{{ $count }}" @selected($settings->checkFixLimit === $count)>{{ $count }} {{ $count === 1 ? 'try' : 'tries' }}</option>
                                                            @endforeach
                                                        </x-lifna::select>
                                                    </div>
                                                @endif
                                            </div>
                                        @endforeach
                                    </div>
                                    @break
                                @case('uat')
                                    <div class="grid gap-2" role="radiogroup" aria-labelledby="question-uat">
                                        <x-lifna::choice-card name="testing" value="before" label="Before it's merged" description="They test a preview of the pull request. Most teams choose this." :checked="$values($settings)['testing'] === 'before'" />
                                        <x-lifna::choice-card name="testing" value="after" label="After it's merged" description="For teams that test on a shared test site." :checked="$values($settings)['testing'] === 'after'" />
                                        <x-lifna::choice-card name="testing" value="none" label="No testing step" description="Code review is the last check before merging." :checked="$values($settings)['testing'] === 'none'" />
                                    </div>
                                    @break
                                @case('tickets')
                                    <div class="grid gap-2" role="radiogroup" aria-labelledby="question-tickets">
                                        <x-lifna::choice-card name="ticket_updates" value="suggest" label="Ask me first" description="Accept, change or decline each comment. Approved plans are posted straight away if plan comments are on for the Jira project." :checked="$settings->ticketUpdates === 'suggest'" />
                                        <x-lifna::choice-card name="ticket_updates" value="automatic" label="Post them automatically" description="Pilot posts the comments chosen for each Jira project in the repository defaults." :checked="$settings->ticketUpdates === 'automatic'" />
                                    </div>
                                    @break
                                @case('scan')
                                    <div class="grid gap-2" role="radiogroup" aria-labelledby="question-scan">
                                        <x-lifna::choice-card name="security_scan" value="off" label="No" description="Someone can still start a scan by hand." :checked="$settings->securityScan === 'off'" />
                                        <x-lifna::choice-card name="security_scan" value="daily" label="Yes, every day" description="Scans the repositories that follow this workflow." :checked="$settings->securityScan === 'daily'" />
                                    </div>
                                    {{-- Scans started by hand follow these too, so they stay in reach when the daily scan is off. --}}
                                    <details class="group/tickets mt-5" data-scan-tickets @if ($settings->securityScan !== 'off') open @endif>
                                        <summary class="flex min-h-11 cursor-pointer list-none items-center gap-1.5 text-sm font-medium text-fg [&::-webkit-details-marker]:hidden">
                                            <iconify-icon icon="lucide:chevron-right" class="text-base text-fg-muted transition-transform group-open/tickets:rotate-90 motion-reduce:transition-none" aria-hidden="true"></iconify-icon>
                                            Jira tickets for what a scan finds
                                        </summary>
                                        <div class="mt-2 space-y-4">
                                        <div>
                                            <x-lifna::label for="security-tickets">Make a Jira ticket for each vulnerability</x-lifna::label>
                                            <x-lifna::select id="security-tickets" name="security_tickets" class="sm:!w-72">
                                                @foreach (['suggest' => 'Ask me first', 'create' => 'Yes, automatically', 'none' => 'No'] as $value => $label)
                                                    <option value="{{ $value }}" @selected($settings->securityTickets === $value)>{{ $label }}</option>
                                                @endforeach
                                            </x-lifna::select>
                                        </div>
                                        <div class="grid gap-4 sm:grid-cols-2" data-when-tickets>
                                            @foreach ([['project', 'Jira project key', $settings->securityTicketProject, 'SEC', 20], ['type', 'Issue type', $settings->securityTicketType, 'Task', 60], ['labels', 'Labels', $settings->securityTicketLabels, 'security', 190], ['priority', 'Priority (optional)', $settings->securityTicketPriority, 'High', 60], ['assignee', 'Assignee (optional)', $settings->securityTicketAssignee, 'Jira account ID', 128]] as [$field, $label, $value, $placeholder, $max])
                                                <div>
                                                    <x-lifna::label :for="'security-ticket-'.$field">{{ $label }}</x-lifna::label>
                                                    <x-lifna::input :id="'security-ticket-'.$field" :name="'security_ticket_'.$field" :value="$value" :placeholder="$placeholder" :maxlength="$max" />
                                                </div>
                                            @endforeach
                                        </div>
                                        <p class="text-xs text-fg-muted">Pilot never makes a second ticket for the same vulnerability in the same repository. Leave the project empty if your team has no Jira.</p>
                                        </div>
                                    </details>
                                    @break
                                @case('check')
                                    @if ($canManage)
                                    <div class="mb-6 max-w-sm">
                                        <x-lifna::label for="workflow-name">Name</x-lifna::label>
                                        <x-lifna::input id="workflow-name" name="name" :value="old('name', $workflow->name)" maxlength="80" required :invalid="$bag->has('name')" />
                                        <x-lifna::field-error :messages="$bag->get('name')" />
                                    </div>
                                    @endif
                                    <div class="space-y-5" data-summary hidden>
                                        @foreach ($summary as $state => $rows)
                                            <div data-state-group>
                                                <h3 class="text-xs font-medium text-fg-muted">{{ $state }}</h3>
                                                <ul class="mt-1.5 divide-y divide-line border-y border-line">
                                                    @foreach ($rows as [$step, $icon, $label, $text])
                                                        @php $id = $step ? $step.($text ? '-'.$text : '') : null; @endphp
                                                        <li class="flex items-start gap-3 py-2.5" data-row="{{ $id ?? 'always' }}">
                                                            <iconify-icon icon="{{ $icon }}" class="mt-0.5 text-base text-fg-muted" aria-hidden="true"></iconify-icon>
                                                            <div class="min-w-0 flex-1 text-sm sm:flex sm:gap-4">
                                                                <p class="font-medium text-fg sm:w-28 sm:flex-shrink-0">{{ $label }}</p>
                                                                <div class="min-w-0 text-fg-muted">
                                                                    <p @if ($id) data-value="{{ $id }}" @endif>{{ $step ? '' : $text }}</p>
                                                                    @if ($id)<p class="mt-0.5 flex items-center gap-1.5 text-xs text-fg" data-was="{{ $id }}" hidden><x-lifna::status-dot tone="warning" aria-hidden="true" /><span data-was-text></span></p>@endif
                                                                </div>
                                                            </div>
                                                            @if ($step && $canManage)
                                                                <button type="button" data-go="{{ $step }}" class="-my-1 min-h-8 flex-shrink-0 text-sm font-medium text-fg underline underline-offset-4 hover:no-underline">Change<span class="sr-only"> {{ $label }}</span></button>
                                                            @elseif (! $step)
                                                                <span class="flex-shrink-0 text-xs leading-5 text-fg-muted">Always</span>
                                                            @endif
                                                        </li>
                                                    @endforeach
                                                </ul>
                                            </div>
                                        @endforeach
                                    </div>
                                    <p class="mt-5 text-sm text-fg-muted">
                                        @if ($repositories->isEmpty())
                                            No repositories follow it yet. Choose it in a repository's settings.
                                        @else
                                            Used by {{ $repositories->pluck('full_name')->join(', ', ' and ') }}.
                                        @endif
                                        Tasks already under way keep the version they started with.
                                    </p>
                                    <details class="group/versions mt-3" data-workflow-versions>
                                        <summary class="flex min-h-11 cursor-pointer list-none items-center gap-1.5 text-sm font-medium text-fg [&::-webkit-details-marker]:hidden">
                                            <iconify-icon icon="lucide:chevron-right" class="text-base text-fg-muted transition-transform group-open/versions:rotate-90 motion-reduce:transition-none" aria-hidden="true"></iconify-icon>
                                            Published versions
                                        </summary>
                                        <ul class="divide-y divide-line border-y border-line">
                                            @foreach ($versions as $item)
                                                <li class="flex items-center justify-between gap-3 py-2.5 text-sm">
                                                    <span class="font-medium text-fg">Version {{ $item->version }}@if ($loop->first) <span class="font-normal text-fg-muted">in use</span>@endif</span>
                                                    <span class="text-xs text-fg-muted">{{ $item->creator?->name ?? 'Pilot' }} · {{ $item->created_at?->diffForHumans() }}</span>
                                                </li>
                                            @endforeach
                                        </ul>
                                    </details>
                                    @break
                            @endswitch
                            </div>
                        </section>
                    @endforeach

                    @if ($canManage)
                    <div class="sticky bottom-0 z-10 flex flex-wrap items-center gap-2 rounded-b-card border-t border-line bg-surface px-5 py-3 sm:px-7" data-workflow-actions>
                        <x-lifna::button type="button" variant="secondary" icon="lucide:arrow-left" class="max-sm:h-11" data-back hidden>Back</x-lifna::button>
                        <x-lifna::button name="action" value="draft" variant="ghost" class="max-sm:h-11" data-workflow-save>Save draft</x-lifna::button>
                        <span class="flex-1"></span>
                        <p class="text-sm text-fg-muted max-sm:order-first max-sm:basis-full" data-clean-note hidden>Nothing has changed.</p>
                        <x-lifna::button type="button" iconRight="lucide:arrow-right" class="max-sm:h-11" data-next hidden><span>Next<span class="max-sm:sr-only" data-next-label></span></span></x-lifna::button>
                        <x-lifna::button name="action" value="publish" icon="lucide:check" class="max-sm:h-11" data-workflow-publish>Publish</x-lifna::button>
                        <x-lifna::button :href="route('settings.workflows')" class="max-sm:h-11" data-finish hidden>Done</x-lifna::button>
                    </div>
                    @endif
                </fieldset>
                @unless ($canManage)
                    <p class="mt-4 text-sm text-fg-muted">Owners and admins can change workflows.</p>
                @endunless
            </div>
        </div>
    </form>
    @if ($canManage && $isDraft)
        <form id="discard-draft" method="POST" action="{{ route('settings.workflows.draft.destroy', $workflow) }}">
            @csrf
            @method('DELETE')
        </form>
    @endif
</x-layouts.app>
