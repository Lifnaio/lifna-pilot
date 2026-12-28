@php
    $testSteps ??= null;
    $testCandidates ??= collect();
    $testingReady ??= null;
    $afterMerge = $testingReady === 'after_merge';
@endphp
{{-- Testing inside Pilot, as designed: when the workflow's testing step is due, hand it to a tester or test it yourself;
     the tester records a pass or a fail against the commit they tested. --}}
@if ($openTest)
    <x-task.decision kicker="Testing requested" :title="$testingPlace['title']"
        :lead="($openTest->requester && ! $openTest->requester->is(auth()->user()) ? $openTest->requester->name.' asked you to test this. ' : '').'Record a pass, or a fail with a note saying what went wrong. A fail goes back to Pilot to fix.'"
        id="testing" data-open-test="{{ $openTest->id }}">
        @include('tasks.partials.testing-place')
        @if ($testSteps)
            @php($split = \App\Services\Tasks\TestSteps::split($testSteps))
            @if ($split['steps'] === [])
                <div><p class="text-xs text-fg-muted">Test steps</p><div class="whitespace-pre-line break-words text-fg">{{ $testSteps }}</div></div>
            @else
                <fieldset data-test-steps>
                    <legend class="text-xs text-fg-muted">Test steps. Tick each one you've done.</legend>
                    @if ($split['intro'] !== '')
                        <p class="clear-both pt-1 whitespace-pre-line break-words text-fg">{{ $split['intro'] }}</p>
                    @endif
                    <input type="hidden" form="record-test" name="steps_plan" value="{{ $testStepsPlanId }}">
                    <div class="clear-both pt-1 break-words [&_label_span>span]:whitespace-pre-line">
                        @foreach ($split['steps'] as $at => $step)<x-lifna::checkbox id="test-step-{{ $at }}" form="record-test" name="steps[]" :value="$at" :checked="in_array((string) $at, array_map('strval', (array) old('steps', [])), true)" :label="($at + 1).'. '.$step" />@endforeach
                    </div>
                </fieldset>
            @endif
        @endif
        <p class="text-xs text-fg-muted">The result is recorded against {{ $openTest->commitLabel() }}.</p>
        <form method="POST" action="{{ route('projects.tasks.testing.record', [$project, $task, $openTest]) }}" id="record-test" class="space-y-1.5">
            @csrf
            <x-lifna::label for="test-note">Note <span class="font-normal text-fg-muted">(needed for a fail)</span></x-lifna::label>
            <x-lifna::textarea id="test-note" name="note" rows="2" maxlength="5000">{{ old('note') }}</x-lifna::textarea>
            @if ($canPostTestResult ?? false)
                {{-- Sent when the box is unticked; a ticked box comes after it and wins. --}}
                <input type="hidden" name="post_result" value="0">
                <div class="pt-1.5"><x-lifna::checkbox id="test-post-result" name="post_result" value="1" :checked="old('post_result', '1') === '1'" :label="'Post the result to '.$task->external_id.' in Jira'" description="Your note and the steps you ticked go with it, so everyone who can see the ticket can read them." data-test-post-result /></div>
            @endif
        </form>
        <x-slot:actions>
            <x-lifna::button type="submit" form="record-test" name="result" value="passed" icon="lucide:check" class="max-sm:h-10" data-test-pass>Record a pass</x-lifna::button>
            <x-lifna::button type="submit" form="record-test" name="result" value="failed" variant="secondary" icon="lucide:x" class="max-sm:h-10" data-test-fail>Record a fail</x-lifna::button>
        </x-slot:actions>
    </x-task.decision>
@elseif ($testingReady)
    @php($allowed = $testCandidates->where('allowed', true))
    <x-task.decision kicker="Ready for testing" :title="$testingPlace['title']"
        :lead="($afterMerge ? 'Merged. This workflow tests after merging, so the task is done once testing passes.' : ($task->checks_state === \App\Models\Task::CHECKS_PASSING ? 'Every check passes. ' : '').'This workflow tests before merging.').' Test it yourself, or hand it to a tester.'.($task->ticket_in_uat && $task->ticket_assignee ? ' Jira has the ticket in UAT with '.$task->ticket_assignee.'.' : '')"
        id="testing" data-testing-ready="{{ $testingReady }}">
        @include('tasks.partials.testing-place')
        @if ($testSteps)
            <div><p class="text-xs text-fg-muted">Test steps</p><div class="whitespace-pre-line break-words text-fg">{{ $testSteps }}</div></div>
        @endif
        {{-- Shown at once without scripts; with them it opens from Delegate testing, as designed. --}}
        <form method="POST" action="{{ route('projects.tasks.testing.store', [$project, $task]) }}" class="space-y-2" id="testing-picker" data-testing-picker>
            @csrf
            <fieldset class="space-y-1.5">
                <legend class="mb-1 text-xs font-medium text-fg">Who should test this?</legend>
                @foreach ($testCandidates->reject(fn ($c) => $c['user']->is(auth()->user())) as $candidate)
                    <label class="flex items-start gap-2.5 rounded-control border border-line px-3 py-2 {{ $candidate['allowed'] ? 'cursor-pointer hover:bg-subtle' : 'opacity-60' }}">
                        <input type="radio" name="tester_id" value="{{ $candidate['user']->id }}" class="mt-0.5 border-line-control text-accent focus:ring-accent" @disabled(! $candidate['allowed']) required>
                        <span class="min-w-0"><span class="block text-sm text-fg">{{ $candidate['user']->name }}</span><span class="block text-xs text-fg-muted">{{ $candidate['note'] }}</span></span>
                    </label>
                @endforeach
            </fieldset>
            <div class="space-y-2 pt-1">
                {{-- Sent when the box is unticked; a ticked box comes after it and wins. --}}
                <input type="hidden" name="email" value="0">
                <x-lifna::checkbox id="testing-email" name="email" value="1" checked label="Also email the tester" description="They always see it under Needs you in Pilot." />
                @if (($canMoveToUat ?? false) && ($canApprove ?? false))
                    <x-lifna::checkbox id="testing-uat" name="move_to_uat" value="1" checked :label="'Move '.$task->external_id.' to UAT in Jira'" description="Suggested for this step. Pilot's own state doesn't depend on it." data-testing-uat />
                @endif
                {{-- Ticked even where the Jira project's own test step comments are off: that is only the default for new links, and handing over is the person's go-ahead (A63). --}}
                @if (($canPostNotes ?? false) && ($canApprove ?? false))
                    <x-lifna::checkbox id="testing-notes" name="post_notes" value="1" checked :label="'Post the testing notes to '.$task->external_id.' in Jira'" data-testing-notes />
                @endif
                @if (($canAssignTester ?? false) && ($canApprove ?? false))
                    <x-lifna::checkbox id="testing-assign" name="assign_ticket" value="1" checked :label="'Assign '.$task->external_id.' to the tester in Jira'" :description="($canPostNotes ?? false) ? 'After the testing notes are posted.' : null" data-testing-assign />
                @endif
            </div>
            <div class="flex flex-wrap gap-2"><x-lifna::button size="sm" icon="lucide:send" class="max-sm:h-10">Ask to test</x-lifna::button><x-lifna::button type="button" size="sm" variant="ghost" class="max-sm:h-10" data-testing-cancel>Cancel</x-lifna::button></div>
        </form>
        <x-slot:actions>
            <x-lifna::button type="button" icon="lucide:user-check" class="max-sm:h-10" aria-controls="testing-picker" aria-expanded="false" data-testing-delegate>Delegate testing</x-lifna::button>
            @if ($allowed->contains(fn ($c) => $c['user']->is(auth()->user())))
                <form method="POST" action="{{ route('projects.tasks.testing.store', [$project, $task]) }}">
                    @csrf
                    <input type="hidden" name="tester_id" value="{{ auth()->id() }}">
                    <x-lifna::button variant="secondary" icon="lucide:flask-conical" class="max-sm:h-10" data-test-myself>I'll test it myself</x-lifna::button>
                </form>
            @endif
        </x-slot:actions>
    </x-task.decision>
@endif
