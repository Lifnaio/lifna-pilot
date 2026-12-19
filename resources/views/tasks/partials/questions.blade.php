@php($questions = $message->questions)
@php($open = $openQuestions?->id === $message->id)
@php($total = count($questions))
@if ($open && $canChat)
    <form id="questions" method="POST" action="{{ route('projects.tasks.messages.answer', [$project, $task, $message]) }}" data-question-card
        class="mt-2 scroll-mt-20 rounded-card bg-surface lg:scroll-mt-6 shadow-surface ring-2 ring-warning-line">
        @csrf
        <div class="flex items-center justify-between gap-3 border-b border-line px-4 py-3">
            <p class="flex items-center gap-2 text-sm font-semibold text-fg">
                <iconify-icon icon="lucide:message-circle-question" class="text-lg text-warning-fg"></iconify-icon>
                {{ $total === 1 ? 'The agent has a question for you' : "The agent has {$total} questions for you" }}
            </p>
            @if ($total > 1)
                <p class="hidden text-xs text-fg-muted" data-question-counter>Question <span data-question-number>1</span> of {{ $total }}</p>
            @endif
        </div>

        @if (session('question_error'))
            <x-lifna::alert tone="danger" class="mx-4 mt-4" data-question-error>{{ session('question_error') }}</x-lifna::alert>
        @endif

        @foreach ($questions as $i => $question)
            <fieldset class="p-4" data-question-step="{{ $i }}">
                <legend class="sr-only">Question {{ $i + 1 }} of {{ $total }}</legend>
                <p class="text-sm font-medium text-fg">@if ($total > 1)<span class="text-fg-subtle">{{ $i + 1 }}.</span> @endif{{ $question['question'] }}</p>
                @if ($question['context'])
                    <p class="mt-1 text-xs text-fg-muted">{{ $question['context'] }}</p>
                @endif
                <div class="mt-3 space-y-2">
                    @foreach ($question['options'] as $j => $option)
                        <label class="flex cursor-pointer items-start gap-3 rounded-card px-3 py-2.5 ring-1 ring-line hover:bg-subtle has-[:checked]:bg-accent-soft has-[:checked]:ring-2 has-[:checked]:ring-accent">
                            <input type="radio" name="answers[{{ $i }}][choice]" value="{{ $j }}" class="peer sr-only" @checked(old("answers.{$i}.choice") === (string) $j)>
                            <span class="mt-0.5 flex h-5 w-5 flex-shrink-0 items-center justify-center rounded-control bg-subtle text-[11px] font-semibold text-fg-muted peer-checked:bg-accent-solid peer-checked:text-accent-on">{{ $j + 1 }}</span>
                            <span class="min-w-0 flex-1">
                                <span class="flex flex-wrap items-center gap-2 text-sm font-medium text-fg">
                                    {{ $option['label'] }}
                                    @if ($question['recommended'] === $j)
                                        <x-lifna::badge tone="success">Recommended</x-lifna::badge>
                                    @endif
                                </span>
                                @if ($option['description'])
                                    <span class="mt-0.5 block text-xs text-fg-muted">{{ $option['description'] }}</span>
                                @endif
                            </span>
                        </label>
                    @endforeach
                    {{-- The answer box sits under the option, not inside it, and only once it is picked, so the card stays calm. --}}
                    <div class="group rounded-card ring-1 ring-line has-[:checked]:bg-accent-soft has-[:checked]:ring-2 has-[:checked]:ring-accent">
                        <label class="flex cursor-pointer items-start gap-3 rounded-card px-3 py-2.5 hover:bg-subtle group-has-[:checked]:hover:bg-transparent">
                            <input type="radio" name="answers[{{ $i }}][choice]" value="{{ \App\Services\Tasks\AgentQuestions::OTHER }}" class="peer sr-only" data-other-choice @checked(old("answers.{$i}.choice") === \App\Services\Tasks\AgentQuestions::OTHER)>
                            <span class="mt-0.5 flex h-5 w-5 flex-shrink-0 items-center justify-center rounded-control bg-subtle text-fg-muted peer-checked:bg-accent-solid peer-checked:text-accent-on"><iconify-icon icon="lucide:pencil" class="text-[11px]"></iconify-icon></span>
                            <span class="min-w-0 flex-1 text-sm font-medium text-fg">Something else</span>
                        </label>
                        <div class="hidden px-3 pb-3 pl-11 group-has-[:checked]:block">
                            <x-lifna::input name="answers[{{ $i }}][other]" :value="old('answers.'.$i.'.other')" maxlength="2000" placeholder="Write your own answer" aria-label="Your own answer" data-other-text />
                        </div>
                    </div>
                </div>
            </fieldset>
        @endforeach

        <div class="space-y-3 px-4 pb-4" data-question-finish>
            <div>
                <label for="answer-note" class="text-xs font-medium text-fg-muted">Anything else the agent should know? <span class="font-normal text-fg-subtle">(optional)</span></label>
                <textarea id="answer-note" name="note" rows="2" maxlength="5000" class="mt-1 block w-full resize-none rounded-control border-line text-sm focus:border-accent focus:ring-accent">{{ old('note') }}</textarea>
            </div>
            <p class="text-xs text-fg-muted">Questions you leave blank are left to the agent's judgement.</p>
        </div>

        <div class="flex items-center justify-between gap-2 rounded-b-2xl border-t border-line bg-subtle px-4 py-3">
            <x-lifna::button type="button" size="sm" variant="ghost" icon="lucide:arrow-left" class="hidden" data-question-back>Back</x-lifna::button>
            <div class="ml-auto flex items-center gap-2">
                <x-lifna::button type="button" size="sm" variant="secondary" class="hidden" data-question-skip>Skip</x-lifna::button>
                <x-lifna::button type="button" size="sm" icon="lucide:arrow-right" class="hidden" data-question-next>Next</x-lifna::button>
                <x-lifna::button size="sm" icon="lucide:send" data-question-submit>Send answers</x-lifna::button>
            </div>
        </div>
    </form>
@else
    {{-- Answered, or for people who can only follow the task: the questions as they were asked. --}}
    @if (session('question_error'))
        <x-lifna::alert tone="danger" class="mt-2" data-question-error>{{ session('question_error') }}</x-lifna::alert>
    @endif
    <div id="questions" class="mt-2 scroll-mt-20 rounded-card bg-subtle lg:scroll-mt-6 px-4 py-3 text-sm ring-1 ring-line" data-questions-asked>
        <p class="flex items-center gap-2 text-xs font-medium text-fg-muted">
            <iconify-icon icon="lucide:message-circle-question"></iconify-icon>
            {{ $open ? 'Waiting for an answer from the team' : 'Questions asked' }}
        </p>
        <ol class="mt-2 list-decimal space-y-1.5 pl-5 text-fg-muted">
            @foreach ($questions as $question)
                <li>{{ $question['question'] }} <span class="text-fg-subtle">({{ collect($question['options'])->pluck('label')->implode(', ') }})</span></li>
            @endforeach
        </ol>
    </div>
@endif
