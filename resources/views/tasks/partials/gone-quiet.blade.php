{{-- A run says something at every step, so a long silence may mean it was cut off. Better to say so than to spin. --}}
@php($quiet = (int) $message->updated_at->diffInMinutes(now()))
@if ($quiet >= 3)
    <p class="mt-3 text-xs text-fg-muted" data-gone-quiet>Nothing new for {{ $quiet }} minutes. If Pilot has stopped, this will say so after {{ \App\Services\Tasks\TaskService::STALLED_AFTER_MINUTES }} minutes and you can try again.</p>
@endif
