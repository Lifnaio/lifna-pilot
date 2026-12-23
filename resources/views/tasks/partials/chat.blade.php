@php
    use App\Models\TaskMessage;
    use App\Services\Tasks\ConflictResolver;
    use Illuminate\Support\Str;

    // A code block scrolls sideways on a phone, so the keyboard has to be able to reach it.
    $markdown = fn (?string $text) => str_replace('<pre>', '<pre tabindex="0">', Str::markdown((string) $text, ['html_input' => 'escape', 'allow_unsafe_links' => false]));
    // A failed check comes with the end of its log (PullRequestChecks::describe): text and logs in turn, the logs at odd places.
    $withLogs = fn (?string $text) => preg_split('/^End of the log:\n```\n(.*?)\n```$/ms', (string) $text, -1, PREG_SPLIT_DELIM_CAPTURE);
    $oneLine = fn (?string $text) => Str::limit(Str::squish(strip_tags($markdown($text))), 140);
    $ago = fn ($at) => $at?->diffForHumans();
    // Activity from outside Pilot folds to one short line: where it came from, then what it says.
    $activityTitle = fn (string $source, ?string $text) => new \Illuminate\Support\HtmlString('<span class="font-medium text-fg">'.e($source).'</span> '.e(Str::limit(Str::squish(strip_tags($markdown($text))), 90)));
    $latestId = $messages->last()?->id;
@endphp
<div id="task-chat" data-poll-url="{{ $pending ? route('projects.tasks.messages', [$project, $task]) : '' }}" class="space-y-5">
    @php($opening = app(\App\Services\Tasks\TaskDescription::class)->present($task))
    <x-task.message :author="$task->planned_ahead_at ? 'Planned ahead overnight' : ($task->creator?->name ?? 'A former member')" :user="$task->planned_ahead_at ? null : $task->creator" :time="$ago($task->created_at)">
        @if ($task->planned_ahead_at || $task->isImported())
            <x-slot:meta>
                {{ $task->planned_ahead_at ? 'from' : 'picked up' }} <a href="{{ $task->external_url }}" class="font-medium text-accent-fg hover:underline" target="_blank" rel="noopener">{{ $task->sourceLabel() }}</a>
            </x-slot:meta>
        @endif
        <div data-opening-post>
            @if ($opening['intro'] !== [] || $opening['labels'] !== [])
                <div class="mb-2 flex flex-wrap items-center gap-x-3 gap-y-1.5 text-xs text-fg-muted" data-ticket-summary>
                    @foreach ($opening['intro'] as $line)
                        <span>{{ $line }}</span>
                    @endforeach
                    @foreach ($opening['labels'] as $label)
                        <x-lifna::badge tone="neutral" icon="lucide:tag">{{ $label }}</x-lifna::badge>
                    @endforeach
                </div>
            @endif
            <div class="pilot-prose break-words">{{ $opening['body'] }}</div>
        </div>
    </x-task.message>

    @php($pendingNotes = $notes ?? collect())
    @php($pendingActivity = collect($activity ?? []))
    @foreach ($messages as $message)
        @while ($pendingNotes->isNotEmpty() && $pendingNotes->first()->created_at->lte($message->created_at))
            @include('tasks.partials.note', ['note' => $pendingNotes->shift()])
        @endwhile
        @while ($pendingActivity->isNotEmpty() && $pendingActivity->first()['at']->lte($message->created_at))
            @include('tasks.partials.activity-line', ['line' => $pendingActivity->shift()])
        @endwhile
        @if ($loop->last)
            {{-- Whoever wrote it: links to the latest message come here. --}}
            <span id="latest" class="sr-only scroll-mt-4"></span>
        @endif
        @if ($message->isFromGitHub())
            {{-- Pull request activity from GitHub folds to a line; the newest one, and a conflict that needs someone, stay open. --}}
            @php($needsAction = $message->id === ($conflictMessageId ?? null))
            <x-lifna::activity-summary :title="$activityTitle('GitHub', $message->body)" icon="lucide:github" :meta="$ago($message->created_at)" :open="$needsAction || $message->id === $latestId" data-github-activity :data-message="$message->id">
                @foreach ($withLogs($message->body) as $part)
                    @if ($loop->odd)
                        @if (trim($part) !== '')
                            <div class="pilot-prose leading-6">{!! $markdown($part) !!}</div>
                        @endif
                    @else
                        <x-lifna::log-viewer class="my-3" :id="'github-log-'.$message->id.'-'.$loop->index" :log="$part" source="End of the log" filename="check.log" max-height="max-h-72" />
                    @endif
                @endforeach
                @if ($needsAction)
                    <div class="mt-3 rounded-card border border-line bg-surface px-4 py-3" data-resolve-conflicts>
                        @if ($canApprove)
                            <p class="text-fg-muted">Pilot merges the latest changes into the pull request's branch and writes the resolved files as one commit. Nothing is merged into the base branch.</p>
                            <form method="POST" action="{{ route('projects.tasks.resolve-conflicts', [$project, $task]) }}" class="mt-2">
                                @csrf
                                <x-lifna::button size="sm" icon="lucide:git-merge">Resolve conflicts</x-lifna::button>
                            </form>
                        @else
                            <p class="text-xs text-fg-muted">{{ $project->organisation->approversLabel() }} can ask Pilot to resolve these conflicts.</p>
                        @endif
                    </div>
                @endif
            </x-lifna::activity-summary>
        @elseif ($message->isFromJira())
            <x-lifna::activity-summary :title="$activityTitle('Jira', $message->body)" icon="lucide:ticket" :meta="$ago($message->created_at)" :open="$message->id === $latestId" data-jira-activity :data-message="$message->id">
                <div class="pilot-prose leading-6">{!! $markdown($message->body) !!}</div>
            </x-lifna::activity-summary>
        @elseif ($message->role === TaskMessage::ROLE_USER)
            <x-task.message :author="$message->user?->name ?? 'A former member'" :user="$message->user" :time="$ago($message->created_at)" :data-message="$message->id">
                @if ($message->fix_and_push)
                    <x-slot:meta><span class="inline-flex items-center gap-1 font-medium text-fg" data-fix-and-push-message><iconify-icon icon="lucide:git-commit-horizontal" aria-hidden="true"></iconify-icon> Fix and push</span></x-slot:meta>
                @endif
                @if (filled($message->body))
                    <div class="whitespace-pre-line break-words">{{ $message->body }}</div>
                @endif
                @if ($message->files->isNotEmpty())
                    <div class="mt-1.5 flex flex-wrap gap-1.5" data-message-files>
                        @foreach ($message->files as $file)
                            <a href="{{ route('projects.tasks.files.show', [$project, $task, $file]) }}" class="inline-flex h-7 max-w-full items-center gap-1.5 rounded-control border border-line bg-surface px-2 font-mono text-xs text-fg-muted hover:border-line-strong hover:text-fg" download>
                                <iconify-icon icon="lucide:paperclip" class="flex-shrink-0 text-xs" aria-hidden="true"></iconify-icon><span class="truncate">{{ $file->filename }}</span><span class="sr-only">, download</span>
                            </a>
                        @endforeach
                    </div>
                @endif
                @if ($message->images->isNotEmpty())
                    <div class="mt-2 flex flex-wrap gap-2" data-chat-images-shown>
                        @foreach ($message->images as $image)
                            @php($url = route('projects.tasks.images.show', [$project, $task, $image]))
                            <a href="{{ $url }}" target="_blank" rel="noopener" class="block overflow-hidden rounded-control border border-line bg-subtle hover:border-line-strong" title="{{ $image->filename }}">
                                <img src="{{ $url }}" alt="Screenshot {{ $image->filename }}" loading="lazy" width="{{ $image->width }}" height="{{ $image->height }}" class="h-32 w-auto max-w-[16rem] object-cover object-top">
                            </a>
                        @endforeach
                    </div>
                @endif
            </x-task.message>
        @else
            <x-task.message author="Lifna Pilot" pilot :time="$ago($message->created_at)" :data-message="$message->id" :data-message-pending="$message->isPending()">
                @if ($message->isPending() && $task->status === \App\Models\Task::STATUS_IMPLEMENTING && ! str_starts_with((string) $message->external_id, ConflictResolver::PROGRESS_MARKER))
                    @include('tasks.partials.building')
                @elseif ($message->isPending())
                    <p class="inline-flex items-center gap-2 text-fg-muted" role="status" data-agent-working>
                        <iconify-icon icon="lucide:loader-circle" class="text-base text-accent motion-safe:animate-spin" aria-hidden="true"></iconify-icon> {{ match (true) {
                            str_starts_with((string) $message->external_id, ConflictResolver::PROGRESS_MARKER) => 'Resolving the merge conflicts…',
                            $task->status !== \App\Models\Task::STATUS_IMPLEMENTING => 'Thinking…',
                            filled($message->body) => $message->body.'…',
                            $task->hasOpenPullRequest() => 'Writing the follow-up and adding it to the pull request…',
                            default => 'Writing the change and opening a pull request…',
                        } }}
                    </p>
                @elseif ($message->isQueued())
                    <div class="rounded-card border border-line bg-surface px-4 py-3" data-queued-reply>
                        <p class="flex items-center gap-2 font-medium text-fg"><iconify-icon icon="lucide:moon" class="text-base text-fg-muted" aria-hidden="true"></iconify-icon> Planning overnight</p>
                        <p class="mt-1 text-fg-muted">This reply is queued at half price and is usually ready within a few hours. Check back later, or get it now at the normal price.</p>
                        @if ($canChat)
                            <form method="POST" action="{{ route('projects.tasks.reply-now', [$project, $task]) }}" class="mt-2">
                                @csrf
                                <x-lifna::button size="sm" variant="secondary" icon="lucide:zap">Reply now</x-lifna::button>
                            </form>
                        @endif
                    </div>
                @elseif ($message->status === TaskMessage::STATUS_FAILED)
                    {{-- Neutral like every card, as decided on 20 Dec: the red icon marks the failure, and Try again sits in the
                         card's footer where decisions keep their actions. --}}
                    <div class="overflow-hidden rounded-card border border-line bg-surface" data-failed-reply>
                        <div class="flex items-start gap-2.5 px-4 py-3 text-sm text-fg">
                            <iconify-icon icon="{{ $message->wasStoppedByPerson() ? 'lucide:circle-stop' : 'lucide:circle-x' }}" @class(['mt-0.5 flex-shrink-0 text-base', $message->wasStoppedByPerson() ? 'text-fg-muted' : 'text-danger']) aria-hidden="true"></iconify-icon>
                            <div class="min-w-0 flex-1">
                                <p class="font-medium">@unless ($message->wasStoppedByPerson())<span class="sr-only">Failed: </span>@endunless{{ $message->error }}</p>
                                @if ($canSeeErrorDetail && filled($message->error_detail))
                                    <x-lifna::log-viewer class="mt-2" id="error-detail-{{ $message->id }}" :log="$message->error_detail" source="Error output" :filename="'pilot-error-'.$message->id.'.log'" max-height="max-h-48" :expandable="false" data-error-detail />
                                @endif
                                @if (filled($message->body))
                                    {{-- The agent's own explanation of why it stopped, so the team can adjust the plan. --}}
                                    <div class="pilot-prose mt-2 text-fg" data-failure-explanation>{!! $markdown($message->body) !!}</div>
                                @endif
                            </div>
                        </div>
                        {{-- A failed conflict resolution is retried from the conflict notice, not by asking the agent. --}}
                        @if ($canChat && $loop->last && ! str_starts_with((string) $message->external_id, ConflictResolver::PROGRESS_MARKER))
                            @php($failedIn = collect($removableRepositories)->search(fn ($removable) => str_starts_with((string) $message->error, "In {$removable['name']}: ")))
                            <div class="flex flex-wrap items-center gap-2 border-t border-line bg-subtle px-4 py-2.5">
                                <form method="POST" action="{{ route('projects.tasks.retry', [$project, $task]) }}">
                                    @csrf
                                    <x-lifna::button size="sm" variant="secondary" icon="lucide:rotate-ccw" class="max-sm:h-10">Try again</x-lifna::button>
                                </form>
                                @if ($failedIn !== false)
                                    <x-lifna::button type="button" size="sm" variant="ghost" icon="lucide:x" class="max-sm:h-10" data-lifna-open="remove-repository-{{ $failedIn }}">Remove {{ $removableRepositories[$failedIn]['name'] }}</x-lifna::button>
                                @endif
                            </div>
                        @endif
                    </div>
                @else
                    @if (filled($message->body) || ! $message->questions)
                        <div class="pilot-prose break-words">{!! $markdown($message->body) !!}</div>
                    @endif
                    @if ($message->questions)
                        @include('tasks.partials.questions')
                    @endif
                    @if ($jiraComment = $jiraComments->get($message->id))
                        @include('tasks.partials.jira-comment', ['comment' => $jiraComment])
                    @endif
                @endif
            </x-task.message>
            {{-- A plan spans the conversation's full width, as designed, rather than sitting in the message's indent. --}}
            @if ($plan = $plans->get($message->id))
                @include('tasks.partials.plan', ['plan' => $plan, 'isLatest' => $plan->id === $latestPlanId])
            @endif
        @endif
    @endforeach
    @foreach ($pendingNotes as $note)
        @include('tasks.partials.note')
    @endforeach
    @foreach ($pendingActivity as $line)
        @include('tasks.partials.activity-line')
    @endforeach
    @if (isset($repositoryRows) && ! $pending && $task->status === \App\Models\Task::STATUS_PR_OPEN && $task->hasFailingChecks())
        @include('tasks.partials.check-failing')
    @endif
    @if (($reviewDue ?? false) && ! $pending)
        @include('tasks.partials.review')
    @endif
    @if ($notesUnsent ?? false)
        <x-task.decision kicker="Not in Jira yet" tone="danger" :title="'The testing notes didn\'t reach '.$task->external_id"
            :lead="'Retrying doesn\'t need another review, and never posts them twice.'.(($awaitingTicket ?? null) ? ' It then assigns the ticket to '.$awaitingTicket->name.'.' : '')" data-notes-unsent>
            <x-slot:actions>
                <form method="POST" action="{{ route('projects.tasks.review.jira', [$project, $task]) }}">
                    @csrf
                    <x-lifna::button icon="lucide:rotate-ccw" class="max-sm:h-10">Retry posting to Jira</x-lifna::button>
                </form>
            </x-slot:actions>
        </x-task.decision>
    @elseif ($awaitingTicket ?? null)
        @include('tasks.partials.ticket-unassigned')
    @endif
    @if (($openTest ?? null) || ($testingReady ?? null))
        @include('tasks.partials.testing')
    @endif
    @if ($ticketSuggestions->isNotEmpty())
        <div id="ticket-suggestions" class="scroll-mt-4 space-y-3">
            @include('tasks.partials.ticket-suggestions')
        </div>
    @endif

    @php($latestMessage = $messages->last())
    @if ($canChat && ! $openQuestions && $latestMessage?->role === TaskMessage::ROLE_ASSISTANT && $latestMessage->status === TaskMessage::STATUS_COMPLETE && $latestMessage->suggested_replies)
        {{-- Clicking a suggestion only fills the chat box, so the person can change it before sending. --}}
        <div class="flex flex-wrap gap-2" data-suggested-replies>
            <span class="sr-only">Suggested replies</span>
            @foreach ($latestMessage->suggested_replies as $suggestion)
                <button type="button" data-suggested-reply="{{ $suggestion }}" class="inline-flex min-h-8 max-w-full items-center gap-1.5 rounded-control border border-line-strong bg-surface px-2.5 py-1 text-left text-xs font-medium text-fg-muted shadow-surface hover:bg-subtle hover:text-fg">
                    <iconify-icon icon="lucide:corner-down-right" class="flex-shrink-0 text-fg-subtle" aria-hidden="true"></iconify-icon>
                    <span class="truncate">{{ $suggestion }}</span>
                </button>
            @endforeach
        </div>
    @endif
    @include('tasks.partials.remove-repository')
    @if (request()->ajax())
        {{-- The poller swaps these in so the header and the details keep up with the chat. --}}
        <template data-progress>@include('tasks.partials.progress')</template>
        <template data-task-status>@include('tasks.partials.status')</template>
    @endif
</div>
