@php($composerError = session('composer_error') ?? ($errors->first('body') ?: ($errors->first('images') ?: $errors->first('images.*'))))
<form id="composer" method="POST" action="{{ route('projects.tasks.messages.store', [$project, $task]) }}" enctype="multipart/form-data" data-chat-composer
    data-max-images="{{ config('pilot.chat_images.per_message') }}" data-max-bytes="{{ config('pilot.chat_images.max_bytes') }}"
    class="rounded-card border border-line-control bg-surface shadow-surface transition-colors focus-within:border-accent focus-within:ring-2 focus-within:ring-accent/25 data-[dragging]:border-accent data-[dragging]:ring-2 data-[dragging]:ring-accent/25">
    @csrf
    <template data-sending-template>
        <x-task.message :author="auth()->user()->name" :user="auth()->user()" class="scroll-mb-4" data-sending-message>
            <x-slot:meta><span class="inline-flex items-center gap-1"><iconify-icon icon="lucide:loader-circle" class="motion-safe:animate-spin" aria-hidden="true"></iconify-icon> Sending…</span></x-slot:meta>
            <div class="whitespace-pre-line break-words" data-sending-body></div>
            <div class="mt-2 flex flex-wrap gap-2 empty:hidden" data-sending-images></div>
        </x-task.message>
    </template>
    <label for="body" class="sr-only">Message Pilot</label>
    <textarea id="body" name="body" rows="1" maxlength="20000" placeholder="{{ $openQuestions ? 'Or reply in your own words…' : 'Message Pilot…' }}" data-submit-on-enter data-autogrow
        data-mention-people='@json($mentionPeople)' aria-describedby="composer-hint"
        class="block max-h-[40dvh] min-h-[2.75rem] w-full resize-none border-0 bg-transparent px-3 pb-1 pt-2.5 text-base text-fg placeholder:text-fg-subtle focus:outline-none focus:ring-0 sm:text-sm">{{ old('body') }}</textarea>
    <input type="file" name="images[]" id="chat-images" accept="image/png,image/jpeg,image/gif,image/webp" multiple class="sr-only" data-chat-images>
    <ul class="flex flex-wrap gap-2 px-3 pt-1 empty:hidden" data-chat-image-previews></ul>
    <p @class(['px-3 pt-1 text-xs text-danger-fg', 'hidden' => ! $composerError]) data-chat-image-error role="alert">{{ $composerError }}</p>
    <div class="flex items-center justify-between gap-2 px-1.5 pb-1.5 pt-1" data-composer-bar>
        <div class="flex min-w-0 items-center gap-0.5">
            <label for="chat-images" class="inline-flex h-9 w-9 flex-shrink-0 cursor-pointer items-center justify-center rounded-control text-fg-muted transition-colors hover:bg-subtle hover:text-fg sm:h-8 sm:w-8" title="Attach screenshots. You can also paste or drop them here.">
                <iconify-icon icon="lucide:paperclip" class="text-base" aria-hidden="true"></iconify-icon>
                <span class="sr-only">Attach screenshots</span>
            </label>
            @if ($mentionPeople !== [])
                <button type="button" data-insert-mention class="inline-flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-control text-fg-muted transition-colors hover:bg-subtle hover:text-fg sm:h-8 sm:w-8" title="Mention a teammate. They get a note the agent doesn't see.">
                    <iconify-icon icon="lucide:at-sign" class="text-base" aria-hidden="true"></iconify-icon>
                    <span class="sr-only">Mention a teammate</span>
                </button>
            @endif
            @if ($canShare && $shareCandidates->isNotEmpty())
                @include('tasks.partials.add-person')
            @endif
            @if ($canChooseModel)
                <label for="chat-model" class="sr-only">Model for this task</label>
                <select id="chat-model" name="chat_model" data-chat-model title="Model for this task"
                    class="h-9 min-w-0 max-w-[11rem] truncate rounded-control border-0 bg-transparent py-0 pl-2 pr-7 text-xs font-medium text-fg-muted transition-colors hover:bg-subtle hover:text-fg focus:outline-none focus:ring-2 focus:ring-accent/25 sm:h-8">
                    <option value="" @selected($task->chat_model === null)>Team model</option>
                    @foreach ($chatModels as $key => $name)
                        <option value="{{ $key }}" @selected($task->chat_model === $key)>{{ \Illuminate\Support\Str::before($name, ' (') }}</option>
                    @endforeach
                </select>
            @endif
            <p id="composer-hint" class="hidden truncate pl-2 text-xs text-fg-subtle lg:block" data-composer-hint>Enter to send, Shift+Enter for a new line</p>
        </div>
        <div class="flex flex-shrink-0 items-center gap-1.5">
            @if ($canFixAndPush)
                {{-- The agent's plan for this message is approved as the sender and pushed to the pull request (A35). --}}
                @php($checks = in_array($task->checks_state, [\App\Models\Task::CHECKS_PASSING, \App\Models\Task::CHECKS_FAILING], true) ? $task->checks_state : null)
                <x-lifna::button size="sm" variant="secondary" icon="lucide:git-commit-horizontal" name="fix_and_push" value="1" class="max-sm:h-9"
                    title="{{ match ($checks) { 'passing' => 'Checks passed on pull request #'.$task->pull_request_number.'. ', 'failing' => 'Checks failed on pull request #'.$task->pull_request_number.'. Press with nothing typed to have them fixed. ', default => '' } }}Pilot plans the change and pushes it to pull request #{{ $task->pull_request_number }} without waiting for approval"
                    data-fix-and-push data-fix-and-push-checks="{{ $checks ?? 'unknown' }}">Fix and push</x-lifna::button>
            @endif
            <x-lifna::button size="sm" icon="lucide:arrow-up" class="max-sm:h-9 max-sm:px-3.5" data-send>Send</x-lifna::button>
        </div>
    </div>
</form>
@if ($canShare)
    @foreach ($shareCandidates as $candidate)
        <form id="add-person-{{ $candidate->id }}" method="POST" action="{{ route('projects.tasks.collaborators.store', [$project, $task]) }}" class="hidden">
            @csrf
            <input type="hidden" name="user_id" value="{{ $candidate->id }}">
            <input type="hidden" name="from" value="chat">
        </form>
    @endforeach
@endif
