@php($composerError = session('composer_error') ?? ($errors->first('body') ?: ($errors->first('images') ?: $errors->first('images.*'))))
{{-- The shared composer (lifna-ui v0.3.0) draws the box, grows with the text and sends once. Pilot adds Enter to send,
     screenshots, mentions, the model choice and Fix and push. --}}
<x-lifna::composer id="composer" :action="route('projects.tasks.messages.store', [$project, $task])" label="Message Pilot"
    :placeholder="$openQuestions ? 'Or write a reply…' : 'Message Pilot…'" :value="old('body')" maxlength="20000"
    submit-icon="lucide:send" :error="$composerError" :focus="(bool) $composerError"
    enctype="multipart/form-data" data-chat-composer data-max-images="{{ config('pilot.chat_images.per_message') }}" data-max-bytes="{{ config('pilot.chat_images.max_bytes') }}"
    :data-mention-people="json_encode($mentionPeople)"
    data-max-files="{{ config('pilot.chat_files.per_message') }}" data-max-file-bytes="{{ config('pilot.chat_files.max_bytes') }}" data-file-extensions="{{ implode(',', config('pilot.chat_files.extensions')) }}"
    :data-design-url="$figmaAvailable ? route('projects.tasks.designs.preview', [$project, $task]) : null" :data-max-designs="\App\Services\Tasks\TaskDesigns::LIMIT"
    class="relative data-[dragging]:border-accent data-[dragging]:ring-2 data-[dragging]:ring-accent/25">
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
        @if ($figmaAvailable)
            {{-- A pasted Figma link becomes one of these (chat-composer.js). --}}
            <template data-design-chip>
                <li class="flex w-full max-w-sm items-center gap-3 rounded-control border border-line bg-surface p-2">
                    <span class="flex h-12 w-[5.3rem] flex-shrink-0 items-center justify-center overflow-hidden rounded-[4px] border border-line bg-subtle text-fg-muted" data-chip-picture><iconify-icon icon="lucide:loader-circle" class="motion-safe:animate-spin" aria-hidden="true"></iconify-icon></span>
                    <span class="min-w-0 flex-1">
                        <span class="block truncate text-sm font-medium text-fg" data-chip-name>Opening the design…</span>
                        <span class="flex items-center gap-1.5 text-xs text-fg-muted"><x-lifna::brand-logo brand="figma" size="xs" /><span class="truncate" data-chip-file>Figma</span></span>
                    </span>
                    <input type="hidden" name="designs[]" disabled>
                    <button type="button" class="flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-control text-fg-muted hover:bg-subtle hover:text-fg" data-chip-remove aria-label="Remove design"><iconify-icon icon="lucide:x" class="text-base" aria-hidden="true"></iconify-icon></button>
                </li>
            </template>
        @endif
        {{-- On a phone the tools are one button that opens a small panel over the message box, so the box stays one row
             and every tool has its name beside it. On wider screens the panel is simply the row of tools. --}}
        <button type="button" class="composer-more" data-composer-more aria-expanded="false" aria-controls="composer-panel" title="Add to your message">
            <iconify-icon icon="lucide:plus" class="text-lg transition-transform" aria-hidden="true"></iconify-icon>
            <span class="sr-only">Files, people and model</span>
        </button>
        <div id="composer-panel" class="composer-panel" role="group" aria-label="Add to your message" data-composer-panel>
            <input type="file" name="files[]" id="chat-files" accept="{{ collect(config('pilot.chat_files.extensions'))->map(fn ($e) => '.'.$e)->implode(',') }}" multiple class="sr-only" data-chat-files>
            <label for="chat-files" class="composer-tool cursor-pointer" title="Attach a text file, such as a log">
                <iconify-icon icon="lucide:paperclip" class="text-base" aria-hidden="true"></iconify-icon>
                <span class="sm:sr-only">Attach a file</span>
            </label>
            <input type="file" name="images[]" id="chat-images" accept="image/png,image/jpeg,image/gif,image/webp" multiple class="sr-only" data-chat-images>
            <label for="chat-images" class="composer-tool cursor-pointer" title="Add a screenshot. You can also paste or drop one here.">
                <iconify-icon icon="lucide:image" class="text-base" aria-hidden="true"></iconify-icon>
                <span class="sm:sr-only">Add a screenshot</span>
            </label>
            @if ($mentionPeople !== [])
                <button type="button" data-insert-mention class="composer-tool" title="Mention a teammate. They get a note the agent doesn't see.">
                    <iconify-icon icon="lucide:at-sign" class="text-base" aria-hidden="true"></iconify-icon>
                    <span class="sm:sr-only">Mention someone</span>
                </button>
            @endif
            @if ($canShare && $shareCandidates->isNotEmpty())
                @include('tasks.partials.add-person')
            @endif
            @if ($canChooseModel)
                {{-- The designed model menu: each model with what it is for, sent with the next message as before (A50). --}}
                @php($modelLabel = fn (?string $key) => $key === null ? 'Auto' : \Illuminate\Support\Str::before($chatModels[$key] ?? $key, ' ('))
                <input type="hidden" name="chat_model" value="{{ $task->chat_model }}" data-chat-model>
                <x-lifna::dropdown id="chat-model" align="left" width="lg">
                    <x-slot:trigger>
                        <button type="button" id="chat-model-button" data-lifna-menu-button aria-haspopup="menu" aria-expanded="false" aria-controls="chat-model-menu"
                            class="composer-tool composer-tool-model aria-expanded:bg-subtle">
                            <iconify-icon icon="lucide:sparkles" class="text-base sm:hidden" aria-hidden="true"></iconify-icon>
                            <span class="sm:sr-only">Model: </span><span class="truncate" data-chat-model-name>{{ $modelLabel($task->chat_model) }}</span>
                            <iconify-icon icon="lucide:chevron-down" class="flex-shrink-0 text-sm" aria-hidden="true"></iconify-icon>
                        </button>
                    </x-slot:trigger>
                    <x-slot:header>
                        <p class="px-2.5 pb-1 pt-1.5 text-xs font-medium text-fg-muted">Model for this task</p>
                    </x-slot:header>
                    <x-lifna::dropdown-item :checked="$task->chat_model === null" data-chat-model-option="" data-label="Auto"
                        :description="$teamModel ? 'Team default, currently '.\Illuminate\Support\Str::before($teamModel, ' (') : 'Team default'">Auto</x-lifna::dropdown-item>
                    @foreach ($chatModels as $key => $name)
                        <x-lifna::dropdown-item :checked="$task->chat_model === $key" :data-chat-model-option="$key" :data-label="$modelLabel($key)"
                            :description="\Illuminate\Support\Str::ucfirst(\Illuminate\Support\Str::between($name, '(', ')'))">{{ $modelLabel($key) }}</x-lifna::dropdown-item>
                    @endforeach
                    <x-slot:footer>
                        <p class="px-2.5 py-2 text-xs text-fg-muted">Your team's AI policy decides which models appear here.</p>
                    </x-slot:footer>
                </x-lifna::dropdown>
            @endif
        </div>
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
