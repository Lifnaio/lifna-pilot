<div id="task-chat" data-poll-url="{{ $pending ? route('projects.tasks.messages', [$project, $task]) : '' }}" class="space-y-5">
    <div class="flex gap-3">
        <x-avatar :user="$task->creator" class="h-8 w-8 rounded-full bg-purple-100 text-xs font-semibold text-purple-800" />
        <div class="min-w-0 flex-1">
            <p class="text-xs text-slate-500"><span class="font-medium text-slate-700">{{ $task->planned_ahead_at ? 'Planned ahead overnight' : ($task->creator?->name ?? 'A former member') }}</span>@if ($task->planned_ahead_at) from <a href="{{ $task->external_url }}" class="text-purple-700 hover:underline" target="_blank" rel="noopener">{{ $task->sourceLabel() }}</a>@elseif ($task->isImported()) picked up <a href="{{ $task->external_url }}" class="text-purple-700 hover:underline" target="_blank" rel="noopener">{{ $task->sourceLabel() }}</a>@endif · {{ $task->created_at->diffForHumans() }}</p>
            @php($opening = app(\App\Services\Tasks\TaskDescription::class)->present($task))
            <div class="mt-1 rounded-2xl rounded-tl-sm bg-white text-sm text-slate-800 shadow-sm ring-1 ring-slate-200" data-opening-post>
                @if ($opening['intro'] !== [] || $opening['labels'] !== [])
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1.5 border-b border-slate-100 px-4 py-2.5 text-xs text-slate-500" data-ticket-summary>
                        @foreach ($opening['intro'] as $line)
                            <span>{{ $line }}</span>
                        @endforeach
                        @foreach ($opening['labels'] as $label)
                            <x-lifna::badge tone="neutral" icon="lucide:tag">{{ $label }}</x-lifna::badge>
                        @endforeach
                    </div>
                @endif
                <div class="px-4 py-3 leading-relaxed break-words
                    [&_a]:text-purple-700 [&_a]:underline [&_blockquote]:border-l-2 [&_blockquote]:border-slate-300 [&_blockquote]:pl-3 [&_blockquote]:text-slate-700 [&_code]:rounded [&_code]:bg-slate-100 [&_code]:px-1 [&_code]:text-[0.85em]
                    [&_h1]:mb-1 [&_h1]:mt-5 [&_h1]:font-semibold [&_h1]:text-slate-900 [&_h2]:mb-1 [&_h2]:mt-5 [&_h2]:font-semibold [&_h2]:text-slate-900 [&_h3]:mb-1 [&_h3]:mt-5 [&_h3]:font-semibold [&_h3]:text-slate-900 [&_h4]:mb-1 [&_h4]:mt-4 [&_h4]:font-semibold
                    [&_li]:my-0.5 [&_ol]:my-2 [&_ol]:list-decimal [&_ol]:pl-5 [&_p]:my-2 [&_pre]:my-2 [&_pre]:max-h-64 [&_pre]:overflow-auto [&_pre]:rounded-lg [&_pre]:bg-slate-900 [&_pre]:p-3 [&_pre]:text-xs [&_pre]:text-slate-100 [&_pre_code]:bg-transparent [&_pre_code]:p-0
                    [&_table]:my-2 [&_table]:block [&_table]:overflow-x-auto [&_td]:border [&_td]:border-slate-200 [&_td]:px-2 [&_td]:py-1 [&_th]:border [&_th]:border-slate-200 [&_th]:px-2 [&_th]:py-1 [&_ul]:my-2 [&_ul]:list-disc [&_ul]:pl-5 [&>*:first-child]:mt-0 [&>*:last-child]:mb-0">
                    {{ $opening['body'] }}
                </div>
            </div>
        </div>
    </div>

    @php($pendingNotes = $notes ?? collect())
    @foreach ($messages as $message)
        @while ($pendingNotes->isNotEmpty() && $pendingNotes->first()->created_at->lte($message->created_at))
            @include('tasks.partials.note', ['note' => $pendingNotes->shift()])
        @endwhile
        @if ($message->isFromGitHub())
            {{-- Pull request activity from GitHub, shown apart from the team's own messages. --}}
            <div class="flex gap-3" data-github-activity>
                <span class="flex h-8 w-8 flex-shrink-0 items-center justify-center rounded-full bg-slate-900 text-white"><iconify-icon icon="lucide:github" class="text-sm"></iconify-icon></span>
                <div class="min-w-0 flex-1">
                    <p class="text-xs text-slate-500"><span class="font-medium text-slate-700">GitHub</span> · {{ $message->created_at->diffForHumans() }}</p>
                    <div class="mt-1 rounded-2xl rounded-tl-sm bg-slate-50 px-4 py-3 text-sm leading-relaxed text-slate-800 ring-1 ring-slate-200
                        [&_a]:text-purple-700 [&_a]:underline [&_blockquote]:border-l-2 [&_blockquote]:border-slate-300 [&_blockquote]:pl-3 [&_blockquote]:text-slate-700 [&_code]:rounded [&_code]:bg-white [&_code]:px-1 [&_code]:text-[0.85em] [&_h3]:mt-3 [&_h3]:font-semibold
                        [&_li]:my-0.5 [&_p]:my-2 [&_pre]:my-2 [&_pre]:max-h-64 [&_pre]:overflow-auto [&_pre]:rounded-lg [&_pre]:bg-slate-900 [&_pre]:p-3 [&_pre]:text-xs [&_pre]:text-slate-100 [&_pre_code]:bg-transparent [&_pre_code]:p-0 [&_ul]:my-2 [&_ul]:list-disc [&_ul]:pl-5 [&>*:first-child]:mt-0 [&>*:last-child]:mb-0">
                        {!! \Illuminate\Support\Str::markdown((string) $message->body, ['html_input' => 'escape', 'allow_unsafe_links' => false]) !!}
                    </div>
                    @if ($message->id === ($conflictMessageId ?? null))
                        <div class="mt-2 rounded-xl bg-white px-4 py-3 text-sm ring-1 ring-slate-200" data-resolve-conflicts>
                            @if ($canApprove)
                                <p class="text-slate-600">Pilot merges the latest changes into the pull request's branch and writes the resolved files as one commit. Nothing is merged into the base branch.</p>
                                <form method="POST" action="{{ route('projects.tasks.resolve-conflicts', [$project, $task]) }}" class="mt-2">
                                    @csrf
                                    <x-lifna::button size="sm" icon="lucide:git-merge">Resolve conflicts</x-lifna::button>
                                </form>
                            @else
                                <p class="text-xs text-slate-500">{{ $project->organisation->approversLabel() }} can ask Pilot to resolve these conflicts.</p>
                            @endif
                        </div>
                    @endif
                </div>
            </div>
        @elseif ($message->isFromJira())
            {{-- Comments on the Jira ticket, shown apart from the team's own messages. --}}
            <div class="flex gap-3" data-jira-activity>
                <span class="flex h-8 w-8 flex-shrink-0 items-center justify-center rounded-full bg-blue-600 text-white"><iconify-icon icon="lucide:ticket" class="text-sm"></iconify-icon></span>
                <div class="min-w-0 flex-1">
                    <p class="text-xs text-slate-500"><span class="font-medium text-slate-700">Jira</span> · {{ $message->created_at->diffForHumans() }}</p>
                    <div class="mt-1 rounded-2xl rounded-tl-sm bg-slate-50 px-4 py-3 text-sm leading-relaxed text-slate-800 ring-1 ring-slate-200
                        [&_a]:text-purple-700 [&_a]:underline [&_blockquote]:border-l-2 [&_blockquote]:border-slate-300 [&_blockquote]:pl-3 [&_blockquote]:text-slate-700 [&_p]:my-2 [&>*:first-child]:mt-0 [&>*:last-child]:mb-0">
                        {!! \Illuminate\Support\Str::markdown((string) $message->body, ['html_input' => 'escape', 'allow_unsafe_links' => false]) !!}
                    </div>
                </div>
            </div>
        @elseif ($message->role === \App\Models\TaskMessage::ROLE_USER)
            <div class="flex gap-3">
                <x-avatar :user="$message->user" class="h-8 w-8 rounded-full bg-purple-100 text-xs font-semibold text-purple-800" />
                <div class="min-w-0 flex-1">
                    <p class="text-xs text-slate-500"><span class="font-medium text-slate-700">{{ $message->user?->name ?? 'A former member' }}</span> · {{ $message->created_at->diffForHumans() }}@if ($message->fix_and_push) · <span class="inline-flex items-center gap-1 font-medium text-purple-700" data-fix-and-push-message><iconify-icon icon="lucide:git-commit-horizontal"></iconify-icon> Fix and push</span>@endif</p>
                    @if (filled($message->body))
                        <div class="mt-1 whitespace-pre-line rounded-2xl rounded-tl-sm bg-white px-4 py-3 text-sm text-slate-800 shadow-sm ring-1 ring-slate-200">{{ $message->body }}</div>
                    @endif
                    @if ($message->images->isNotEmpty())
                        <div class="mt-2 flex flex-wrap gap-2" data-chat-images-shown>
                            @foreach ($message->images as $image)
                                @php($url = route('projects.tasks.images.show', [$project, $task, $image]))
                                <a href="{{ $url }}" target="_blank" rel="noopener" class="block overflow-hidden rounded-xl bg-slate-100 ring-1 ring-slate-200 hover:ring-purple-300" title="{{ $image->filename }}">
                                    <img src="{{ $url }}" alt="Screenshot {{ $image->filename }}" loading="lazy" width="{{ $image->width }}" height="{{ $image->height }}" class="h-32 w-auto max-w-[16rem] object-cover object-top">
                                </a>
                            @endforeach
                        </div>
                    @endif
                </div>
            </div>
        @else
            <div class="flex gap-3" @if ($loop->last) id="latest" @endif>
                <span class="flex h-8 w-8 flex-shrink-0 items-center justify-center rounded-full bg-gradient-to-br from-purple-600 to-fuchsia-500 text-white"><iconify-icon icon="lucide:sparkles" class="text-sm"></iconify-icon></span>
                <div class="min-w-0 flex-1">
                    <p class="text-xs text-slate-500"><span class="font-medium text-slate-700">Pilot agent</span> · {{ $message->created_at->diffForHumans() }}</p>
                    @if ($message->isPending())
                        <div class="mt-1 inline-flex items-center gap-2 rounded-2xl rounded-tl-sm bg-purple-50 px-4 py-3 text-sm text-purple-800 ring-1 ring-purple-100">
                            <iconify-icon icon="lucide:loader-circle" class="animate-spin"></iconify-icon> {{ match (true) {
                                str_starts_with((string) $message->external_id, \App\Services\Tasks\ConflictResolver::PROGRESS_MARKER) => 'Resolving the merge conflicts…',
                                $task->status !== \App\Models\Task::STATUS_IMPLEMENTING => 'Thinking…',
                                filled($message->body) => $message->body.'…',
                                $task->hasOpenPullRequest() => 'Writing the follow-up and adding it to the pull request…',
                                default => 'Writing the change and opening a pull request…',
                            } }}
                        </div>
                    @elseif ($message->isQueued())
                        <div class="mt-1 rounded-2xl rounded-tl-sm bg-indigo-50 px-4 py-3 text-sm text-indigo-900 ring-1 ring-indigo-100">
                            <p class="flex items-center gap-2 font-medium"><iconify-icon icon="lucide:moon"></iconify-icon> Planning overnight</p>
                            <p class="mt-1 text-indigo-800">This reply is queued at half price and is usually ready within a few hours. Check back later, or get it now at the normal price.</p>
                            @if ($canChat)
                                <form method="POST" action="{{ route('projects.tasks.reply-now', [$project, $task]) }}" class="mt-2">
                                    @csrf
                                    <x-lifna::button size="sm" variant="secondary" icon="lucide:zap">Reply now</x-lifna::button>
                                </form>
                            @endif
                        </div>
                    @elseif ($message->status === \App\Models\TaskMessage::STATUS_FAILED)
                        <div class="mt-1 rounded-2xl rounded-tl-sm bg-red-50 px-4 py-3 text-sm text-red-800 ring-1 ring-red-100">
                            {{ $message->error }}
                            @if ($canSeeErrorDetail && filled($message->error_detail))
                                <p class="mt-1 break-words text-xs text-red-700" data-error-detail>{{ $message->error_detail }}</p>
                            @endif
                            @if (filled($message->body))
                                {{-- The agent's own explanation of why it stopped, so the team can adjust the plan. --}}
                                <div class="mt-2 border-t border-red-100 pt-2 text-slate-700 [&_code]:rounded [&_code]:bg-white [&_code]:px-1 [&_code]:text-[0.85em] [&_li]:my-0.5 [&_ol]:my-2 [&_ol]:list-decimal [&_ol]:pl-5 [&_p]:my-2 [&_ul]:my-2 [&_ul]:list-disc [&_ul]:pl-5 [&>*:first-child]:mt-0 [&>*:last-child]:mb-0" data-failure-explanation>
                                    {!! \Illuminate\Support\Str::markdown((string) $message->body, ['html_input' => 'escape', 'allow_unsafe_links' => false]) !!}
                                </div>
                            @endif
                            {{-- A failed conflict resolution is retried from the conflict notice, not by asking the agent. --}}
                            @if ($canChat && $loop->last && ! str_starts_with((string) $message->external_id, \App\Services\Tasks\ConflictResolver::PROGRESS_MARKER))
                                <form method="POST" action="{{ route('projects.tasks.retry', [$project, $task]) }}" class="mt-2">
                                    @csrf
                                    <x-lifna::button size="sm" variant="secondary" icon="lucide:rotate-ccw">Try again</x-lifna::button>
                                </form>
                            @endif
                        </div>
                    @else
                        @if (filled($message->body) || ! $message->questions)
                            <div class="mt-1 rounded-2xl rounded-tl-sm bg-white px-4 py-3 text-sm leading-relaxed text-slate-800 shadow-sm ring-1 ring-slate-200
                                [&_a]:text-purple-700 [&_a]:underline [&_code]:rounded [&_code]:bg-slate-100 [&_code]:px-1 [&_code]:text-[0.85em] [&_h1]:mt-3 [&_h1]:font-semibold [&_h2]:mt-3 [&_h2]:font-semibold [&_h3]:mt-3 [&_h3]:font-semibold
                                [&_li]:my-0.5 [&_ol]:my-2 [&_ol]:list-decimal [&_ol]:pl-5 [&_p]:my-2 [&_pre]:my-2 [&_pre]:overflow-x-auto [&_pre]:rounded-lg [&_pre]:bg-slate-900 [&_pre]:p-3 [&_pre]:text-slate-100 [&_pre_code]:bg-transparent [&_pre_code]:p-0 [&_ul]:my-2 [&_ul]:list-disc [&_ul]:pl-5 [&>*:first-child]:mt-0 [&>*:last-child]:mb-0">
                                {!! \Illuminate\Support\Str::markdown((string) $message->body, ['html_input' => 'escape', 'allow_unsafe_links' => false]) !!}
                            </div>
                        @endif
                        @if ($message->questions)
                            @include('tasks.partials.questions')
                        @endif
                        @if ($plan = $plans->get($message->id))
                            @include('tasks.partials.plan', ['plan' => $plan, 'isLatest' => $plan->id === $latestPlanId])
                        @endif
                        @if ($jiraComment = $jiraComments->get($message->id))
                            @include('tasks.partials.jira-comment', ['comment' => $jiraComment])
                        @endif
                        @if ($canSeeSpend && $message->model)
                            <p class="mt-1 text-[11px] text-slate-400">{{ $message->model }} · {{ number_format($message->input_tokens + $message->cache_read_tokens + $message->cache_write_tokens) }} in ({{ number_format($message->cache_read_tokens) }} from cache{{ $message->cache_write_tokens ? ', '.number_format($message->cache_write_tokens).' cached for next time' : '' }}) · {{ number_format($message->output_tokens) }} out · ~{{ \App\Services\Reports\AiCurrency::format($message->estimatedCost(), 4) }}@if ($message->helperRuns->isNotEmpty()) · {{ trans_choice('{1} :count helper|[2,*] :count helpers', $message->helperRuns->count()) }} on {{ $message->helperRuns->first()->model }} ~{{ \App\Services\Reports\AiCurrency::format($message->helperRuns->sum(fn ($run) => $run->estimatedCost()), 4) }}@endif</p>
                        @endif
                    @endif
                </div>
            </div>
        @endif
    @endforeach
    @foreach ($pendingNotes as $note)
        @include('tasks.partials.note')
    @endforeach
    @php($latestMessage = $messages->last())
    @if ($canChat && ! $openQuestions && $latestMessage?->role === \App\Models\TaskMessage::ROLE_ASSISTANT && $latestMessage->status === \App\Models\TaskMessage::STATUS_COMPLETE && $latestMessage->suggested_replies)
        {{-- Clicking a suggestion only fills the chat box, so the person can change it before sending. --}}
        <div class="flex flex-wrap gap-2 pl-11" data-suggested-replies>
            <span class="sr-only">Suggested replies</span>
            @foreach ($latestMessage->suggested_replies as $suggestion)
                <button type="button" data-suggested-reply="{{ $suggestion }}" class="inline-flex max-w-full items-center gap-1.5 rounded-full bg-white px-3 py-1.5 text-left text-xs font-medium text-slate-700 shadow-sm ring-1 ring-slate-200 hover:bg-purple-50 hover:text-purple-800 hover:ring-purple-200">
                    <iconify-icon icon="lucide:corner-down-right" class="flex-shrink-0 text-purple-600" aria-hidden="true"></iconify-icon>
                    <span class="truncate">{{ $suggestion }}</span>
                </button>
            @endforeach
        </div>
    @endif
    @if (request()->ajax())
        {{-- The poller swaps this into the sidebar so the progress steps keep up with the chat. --}}
        <template data-progress>@include('tasks.partials.progress')</template>
    @endif
</div>
