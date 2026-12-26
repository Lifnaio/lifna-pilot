@props(['task' => null, 'size' => 'md'])
{{-- Starts the Figma sign-in, and comes back to the task it was started from. --}}
<form method="POST" action="{{ route('figma.connect') }}" {{ $attributes }}>
    @csrf
    @if ($task)
        <input type="hidden" name="task" value="{{ $task->id }}">
    @endif
    <x-lifna::button :size="$size" class="max-sm:h-10"><x-lifna::brand-logo brand="figma" size="sm" class="-ml-0.5" />Connect Figma</x-lifna::button>
</form>
