@use(App\Services\Tasks\WaitingMessages)
{{-- Written while Pilot was busy. They sit where they will go in the conversation, in quieter text, until they are sent. --}}
@foreach ($waitingMessages as $message)
    @php($sendable = app(WaitingMessages::class)->mayStillSend($task, $message))
    <x-task.message :author="$message->user?->name ?? 'A former member'" :user="$message->user" id="waiting-{{ $message->id }}" data-waiting-message>
        <x-slot:meta>
            <span class="inline-flex items-center gap-1"><iconify-icon icon="lucide:clock" aria-hidden="true"></iconify-icon> {{ match (true) {
                ! $sendable => 'Not sent: they can no longer chat on this task',
                $waitingHeldBy === WaitingMessages::HELD_QUESTIONS => 'Waiting, sends with your answers',
                $waitingHeldBy === WaitingMessages::HELD_RETRY => 'Waiting, sends when you try again',
                $waitingHeldBy === WaitingMessages::HELD_CHANGE => 'Waiting for you to send it',
                default => 'Waiting, sends when Pilot finishes',
            } }}</span>
        </x-slot:meta>
        @if (filled($message->body))
            <div class="whitespace-pre-line break-words text-fg-muted" data-waiting-body>{{ $message->body }}</div>
        @endif
        @include('tasks.partials.message-attachments')
        @php($mine = $canChat && $message->user_id === auth()->id())
        @if ($mine || $canClearWaiting)
            <div class="-ml-2 mt-1 flex flex-wrap gap-1">
                @if ($mine)
                    <form method="POST" action="{{ route('projects.tasks.waiting.edit', [$project, $task, $message]) }}" data-edit-waiting>
                        @csrf
                        <x-lifna::button type="submit" size="sm" variant="ghost" icon="lucide:pencil" class="!px-2 max-sm:h-10">Edit<span class="sr-only"> waiting message</span></x-lifna::button>
                    </form>
                @endif
                <form method="POST" action="{{ route('projects.tasks.waiting.destroy', [$project, $task, $message]) }}">
                    @csrf
                    @method('DELETE')
                    <x-lifna::button type="submit" size="sm" variant="ghost" icon="lucide:trash-2" class="!px-2 max-sm:h-10">Remove<span class="sr-only"> waiting message</span></x-lifna::button>
                </form>
            </div>
        @endif
    </x-task.message>
@endforeach
@if ($canChat && $waitingHeldBy === WaitingMessages::HELD_CHANGE && $waitingMessages->isNotEmpty())
    <form method="POST" action="{{ route('projects.tasks.waiting.send', [$project, $task]) }}" class="sm:pl-11">
        @csrf
        <x-lifna::button type="submit" size="sm" variant="secondary" icon="lucide:send" class="max-sm:h-10">{{ $waitingMessages->count() > 1 ? 'Send '.$waitingMessages->count().' waiting messages' : 'Send now' }}</x-lifna::button>
    </form>
@endif
