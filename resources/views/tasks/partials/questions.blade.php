@php($questions = $message->questions)
@php($open = $openQuestions?->id === $message->id)
@php($total = count($questions))
@if ($open && $canChat)
    <form id="questions" method="POST" action="{{ route('projects.tasks.messages.answer', [$project, $task, $message]) }}" data-question-card
        class="mt-2 scroll-mt-20 rounded-2xl bg-white lg:scroll-mt-6 shadow-sm ring-2 ring-amber-300">
        @csrf
        <div class="flex items-center justify-between gap-3 border-b border-slate-100 px-4 py-3">
            <p class="flex items-center gap-2 text-sm font-semibold text-slate-900">
                <iconify-icon icon="lucide:message-circle-question" class="text-lg text-amber-600"></iconify-icon>
                {{ $total === 1 ? 'The agent has a question for you' : "The agent has {$total} questions for you" }}
            </p>
            @if ($total > 1)
                <p class="hidden text-xs text-slate-500" data-question-counter>Question <span data-question-number>1</span> of {{ $total }}</p>
            @endif
        </div>

        @if (session('question_error'))
            <x-lifna::alert tone="danger" class="mx-4 mt-4" data-question-error>{{ session('question_error') }}</x-lifna::alert>
        @endif

        @foreach ($questions as $i => $question)
            <fieldset class="p-4" data-question-step="{{ $i }}">
                <legend class="sr-only">Question {{ $i + 1 }} of {{ $total }}</legend>
                <p class="text-sm font-medium text-slate-900">@if ($total > 1)<span class="text-slate-400">{{ $i + 1 }}.</span> @endif{{ $question['question'] }}</p>
                @if ($question['context'])
                    <p class="mt-1 text-xs text-slate-500">{{ $question['context'] }}</p>
                @endif
                <div class="mt-3 space-y-2">
                    @foreach ($question['options'] as $j => $option)
                        <label class="flex cursor-pointer items-start gap-3 rounded-xl px-3 py-2.5 ring-1 ring-slate-200 hover:bg-slate-50 has-[:checked]:bg-purple-50 has-[:checked]:ring-2 has-[:checked]:ring-purple-600">
                            <input type="radio" name="answers[{{ $i }}][choice]" value="{{ $j }}" class="peer sr-only" @checked(old("answers.{$i}.choice") === (string) $j)>
                            <span class="mt-0.5 flex h-5 w-5 flex-shrink-0 items-center justify-center rounded-md bg-slate-100 text-[11px] font-semibold text-slate-600 peer-checked:bg-purple-700 peer-checked:text-white">{{ $j + 1 }}</span>
                            <span class="min-w-0 flex-1">
                                <span class="flex flex-wrap items-center gap-2 text-sm font-medium text-slate-800">
                                    {{ $option['label'] }}
                                    @if ($question['recommended'] === $j)
                                        <x-lifna::badge tone="success">Recommended</x-lifna::badge>
                                    @endif
                                </span>
                                @if ($option['description'])
                                    <span class="mt-0.5 block text-xs text-slate-500">{{ $option['description'] }}</span>
                                @endif
                            </span>
                        </label>
                    @endforeach
                    {{-- The answer box sits under the option, not inside it, and only once it is picked, so the card stays calm. --}}
                    <div class="group rounded-xl ring-1 ring-slate-200 has-[:checked]:bg-purple-50 has-[:checked]:ring-2 has-[:checked]:ring-purple-600">
                        <label class="flex cursor-pointer items-start gap-3 rounded-xl px-3 py-2.5 hover:bg-slate-50 group-has-[:checked]:hover:bg-transparent">
                            <input type="radio" name="answers[{{ $i }}][choice]" value="{{ \App\Services\Tasks\AgentQuestions::OTHER }}" class="peer sr-only" data-other-choice @checked(old("answers.{$i}.choice") === \App\Services\Tasks\AgentQuestions::OTHER)>
                            <span class="mt-0.5 flex h-5 w-5 flex-shrink-0 items-center justify-center rounded-md bg-slate-100 text-slate-600 peer-checked:bg-purple-700 peer-checked:text-white"><iconify-icon icon="lucide:pencil" class="text-[11px]"></iconify-icon></span>
                            <span class="min-w-0 flex-1 text-sm font-medium text-slate-800">Something else</span>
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
                <label for="answer-note" class="text-xs font-medium text-slate-600">Anything else the agent should know? <span class="font-normal text-slate-400">(optional)</span></label>
                <textarea id="answer-note" name="note" rows="2" maxlength="5000" class="mt-1 block w-full resize-none rounded-lg border-slate-200 text-sm focus:border-purple-500 focus:ring-purple-500">{{ old('note') }}</textarea>
            </div>
            <p class="text-xs text-slate-500">Questions you leave blank are left to the agent's judgement.</p>
        </div>

        <div class="flex items-center justify-between gap-2 rounded-b-2xl border-t border-slate-100 bg-slate-50 px-4 py-3">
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
    <div id="questions" class="mt-2 scroll-mt-20 rounded-2xl bg-slate-50 lg:scroll-mt-6 px-4 py-3 text-sm ring-1 ring-slate-200" data-questions-asked>
        <p class="flex items-center gap-2 text-xs font-medium text-slate-500">
            <iconify-icon icon="lucide:message-circle-question"></iconify-icon>
            {{ $open ? 'Waiting for an answer from the team' : 'Questions asked' }}
        </p>
        <ol class="mt-2 list-decimal space-y-1.5 pl-5 text-slate-700">
            @foreach ($questions as $question)
                <li>{{ $question['question'] }} <span class="text-slate-400">({{ collect($question['options'])->pluck('label')->implode(', ') }})</span></li>
            @endforeach
        </ol>
    </div>
@endif
