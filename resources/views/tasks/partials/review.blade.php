@php
    $gitlab = $task->repository?->isGitLab() ?? false;
    $openRows = $repositoryRows->filter(fn ($row) => $row['url'] && ! $row['merged'] && ! $row['closed'])->values();
    $several = $openRows->count() > 1;
    $what = $gitlab ? 'merge request' : 'pull request';
    $mark = $gitlab ? '!' : '#';
    $approvers = $task->reviewState() === \App\Models\Task::REVIEW_APPROVED ? $task->reviewers(\App\Models\Task::REVIEW_APPROVED) : [];
@endphp
{{-- Pilot opened a pull request: a person says it is reviewed, which brings out the testing notes, or says what to change. --}}
<x-task.decision kicker="Ready for review" :title="$several ? 'Review the '.$openRows->count().' '.$what.'s' : 'Review '.$what.' '.$mark.($openRows->first()['number'] ?? $task->pull_request_number)"
    :lead="($approvers !== [] ? 'Already approved on '.($gitlab ? 'GitLab' : 'GitHub').' by @'.implode(', @', $approvers).'. ' : '').($reviewNotes ? 'Reviewed records it here and posts the testing notes. ' : 'Reviewed records it here. ').'Make changes tells Pilot what to do differently. Merging stays with you.'"
    id="review" data-review-card>
    <ul class="space-y-1.5" data-review-links>
        @foreach ($openRows as $row)
            <li class="min-w-0"><a href="{{ $row['url'] }}" target="_blank" rel="noopener noreferrer" class="break-all font-medium text-accent-fg hover:underline">{{ $row['repository']->full_name }} {{ $mark }}{{ $row['number'] }}</a></li>
        @endforeach
    </ul>
    @if ($reviewNotes)
        <details class="group/fold" data-review-notes>
            <summary class="flex min-h-11 cursor-pointer list-none items-center gap-2 text-sm font-medium text-fg sm:min-h-8 [&::-webkit-details-marker]:hidden">
                <iconify-icon icon="lucide:chevron-right" class="text-sm text-fg-muted transition-transform group-open/fold:rotate-90" aria-hidden="true"></iconify-icon> Testing notes
            </summary>
            <div class="pilot-prose pl-6 leading-6 text-fg">{!! \Illuminate\Support\Str::markdown($reviewNotes->test_steps, ['html_input' => 'escape', 'allow_unsafe_links' => false]) !!}</div>
        </details>
    @else
        <p class="text-fg-muted">The approved plan has no testing notes. Ask Pilot for some if a tester needs them.</p>
    @endif
    <form id="record-review" method="POST" action="{{ route('projects.tasks.review', [$project, $task]) }}">
        @csrf
        <input type="hidden" name="commits" value="{{ $reviewCommits }}">
        @if ($reviewCanPost)
            <x-lifna::checkbox id="review-jira" name="post_to_jira" value="1" :checked="$reviewPostsByDefault" :label="'Post the testing notes to '.$task->external_id.' in Jira'"
                :description="$reviewPostsByDefault ? null : 'Off to start with, because test step comments are off for this Jira project in Settings.'" data-review-jira />
        @elseif ($reviewNotes?->test_steps_posted_at)
            <p class="text-xs text-fg-muted">These testing notes are already on {{ $task->external_id }}.</p>
        @endif
    </form>
    <x-slot:actions>
        <div class="flex flex-wrap items-center gap-2" data-plan-buttons>
            <x-lifna::button type="submit" form="record-review" icon="lucide:check" class="max-sm:h-10" data-reviewed>Reviewed</x-lifna::button>
            <x-lifna::button type="button" variant="secondary" icon="lucide:pencil" class="max-sm:h-10" data-plan-mode="changes" aria-expanded="false" aria-controls="review-changes">Make changes</x-lifna::button>
        </div>
        <form id="review-changes" method="POST" action="{{ route('projects.tasks.messages.store', [$project, $task]) }}" class="w-full" hidden data-plan-panel="changes">
            @csrf
            <label for="review-changes-body" class="text-sm font-medium text-fg">What should change?</label>
            <x-lifna::textarea id="review-changes-body" name="body" rows="3" required maxlength="20000" class="mt-1.5" aria-describedby="review-changes-hint" />
            <p id="review-changes-hint" class="mt-1.5 text-xs text-fg-muted">Pilot answers with a plan for you to approve.{{ $canFixAndPush ? ' Fix and push skips that and adds the change to the '.$what.' straight away.' : '' }}</p>
            <div class="mt-2 flex flex-wrap gap-2">
                <x-lifna::button icon="lucide:send" class="max-sm:h-10">Send to Pilot</x-lifna::button>
                @if ($canFixAndPush)
                    <x-lifna::button variant="secondary" icon="lucide:git-commit-horizontal" name="fix_and_push" value="1" class="max-sm:h-10">Fix and push</x-lifna::button>
                @endif
                <x-lifna::button type="button" variant="ghost" class="max-sm:h-10" data-plan-mode="">Cancel</x-lifna::button>
            </div>
        </form>
    </x-slot:actions>
</x-task.decision>
