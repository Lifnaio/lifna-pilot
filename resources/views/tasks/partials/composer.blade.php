@php($composerError = session('composer_error') ?? ($errors->first('body') ?: ($errors->first('images') ?: $errors->first('images.*'))))
{{-- The shared composer (lifna-ui v0.3.0) draws the box, grows with the text and sends once. Pilot adds Enter to send,
     screenshots, mentions, the model choice and Fix and push. --}}
<x-lifna::composer id="composer" :action="route('projects.tasks.messages.store', [$project, $task])" label="Message Pilot"
    :placeholder="$openQuestions ? 'Or reply in your own words…' : 'Message Pilot…'" :value="old('body')" maxlength="20000"
    submit-icon="lucide:send" :error="$composerError" :focus="(bool) $composerError"
    enctype="multipart/form-data" data-chat-composer data-max-images="{{ config('pilot.chat_images.per_message') }}" data-max-bytes="{{ config('pilot.chat_images.max_bytes') }}"
    :data-mention-people="json_encode($mentionPeople)"
    class="data-[dragging]:border-accent data-[dragging]:ring-2 data-[dragging]:ring-accent/25">
    {{-- Filled with screenshot previews as they are chosen, so it stays hidden while empty. --}}
    <x-slot:attachments></x-slot:attachments>
    <x-slot:tools>
        <template data-sending-template>
            <x-task.message :author="auth()->user()->name" :user="auth()->user()" class="scroll-mb-4" data-sending-message>
                <x-slot:meta><span class="inline-flex items-center gap-1"><iconify-icon icon="lucide:loader-circle" class="motion-safe:animate-spin" aria-hidden="true"></iconify-icon> Sending…</span></x-slot:meta>
                <div class="whitespace-pre-line break-words" data-sending-body></div>
                <div class="mt-2 flex flex-wrap gap-2 empty:hidden" data-sending-images></div>
            </x-task.message>
        </template>
        <input type="file" name="images[]" id="chat-images" accept="image/png,image/jpeg,image/gif,image/webp" multiple class="sr-only" data-chat-images>
        <label for="chat-images" class="inline-flex h-9 w-9 flex-shrink-0 cursor-pointer items-center justify-center rounded-control text-fg-muted transition-colors hover:bg-subtle hover:text-fg sm:h-8 sm:w-8" title="Add a screenshot. You can also paste or drop one here.">
            <iconify-icon icon="lucide:image" class="text-base" aria-hidden="true"></iconify-icon>
            <span class="sr-only">Add a screenshot</span>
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
                <option value="" @selected($task->chat_model === null)>Auto</option>
                @foreach ($chatModels as $key => $name)
                    <option value="{{ $key }}" @selected($task->chat_model === $key)>{{ \Illuminate\Support\Str::before($name, ' (') }}</option>
                @endforeach
            </select>
        @endif
    </x-slot:tools>
    @if ($canStop || $canFixAndPush)
        <x-slot:actions>
            @if ($canStop)
                {{-- While Pilot writes and nothing is typed, Stop takes Send's place, as designed. Typing brings Send back. --}}
                <x-lifna::button type="submit" form="stop-pilot" size="sm" variant="secondary" icon="lucide:square" data-composer-stop
                    title="Stop Pilot before it pushes anything more">Stop</x-lifna::button>
            @endif
            @if ($canFixAndPush)
            {{-- The agent's plan for this message is approved as the sender and pushed to the pull request (A35). --}}
            @php($checks = in_array($task->checks_state, [\App\Models\Task::CHECKS_PASSING, \App\Models\Task::CHECKS_FAILING], true) ? $task->checks_state : null)
            <x-lifna::button size="sm" variant="secondary" icon="lucide:git-commit-horizontal" name="fix_and_push" value="1"
                title="{{ match ($checks) { 'passing' => 'Checks passed on pull request #'.$task->pull_request_number.'. ', 'failing' => 'Checks failed on pull request #'.$task->pull_request_number.'. Press with nothing typed to have them fixed. ', default => '' } }}Pilot plans the change and pushes it to pull request #{{ $task->pull_request_number }} without waiting for approval"
                data-fix-and-push data-fix-and-push-checks="{{ $checks ?? 'unknown' }}">Fix and push</x-lifna::button>
            @endif
        </x-slot:actions>
    @endif
</x-lifna::composer>
@if ($canStop)
    <form id="stop-pilot" method="POST" action="{{ route('projects.tasks.stop', [$project, $task]) }}" class="hidden">@csrf</form>
@endif
@if ($canShare)
    @foreach ($shareCandidates as $candidate)
        <form id="add-person-{{ $candidate->id }}" method="POST" action="{{ route('projects.tasks.collaborators.store', [$project, $task]) }}" class="hidden">
            @csrf
            <input type="hidden" name="user_id" value="{{ $candidate->id }}">
            <input type="hidden" name="from" value="chat">
        </form>
    @endforeach
@endif
