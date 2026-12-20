<x-layouts.app :title="'Update '.$task->external_id" width="max-w-xl">
    <x-lifna::page-header :title="'Update '.$task->external_id" :subtitle="$task->title"
        :breadcrumbs="[['label' => 'Tasks', 'url' => route('tasks.index')], ['label' => $task->title, 'url' => route('projects.tasks.show', [$project, $task])], ['label' => 'Ticket update']]" />

    <x-lifna::card :level="2" title="Change the suggestion" :subtitle="'Pilot suggested: '.lcfirst($suggestion->summary()).'.'">
        <form method="POST" action="{{ route('projects.tasks.ticket-suggestions.accept', [$project, $task, $suggestion]) }}" class="space-y-4">
            @csrf
            <fieldset>
                <legend class="text-sm font-medium text-fg">Move {{ $task->external_id }} to</legend>
                <div class="mt-2 space-y-2 text-sm text-fg">
                    @foreach ($choices as $choice)
                        <label class="flex min-h-9 items-center gap-2">
                            <input type="radio" name="target" value="{{ $choice['id'] }}" @checked($choice['id'] === $suggestion->target) class="border-line-control text-accent-fg focus:ring-accent">
                            <span>{{ $choice['name'] }}@if ($choice['id'] === $suggestion->target) <span class="text-fg-muted">(suggested)</span>@endif</span>
                        </label>
                    @endforeach
                    <label class="flex min-h-9 items-center gap-2">
                        <input type="radio" name="target" value="" @checked($suggestion->target === null || ! collect($choices)->contains('id', $suggestion->target)) class="border-line-control text-accent-fg focus:ring-accent">
                        <span>Leave the status as it is{{ $suggestion->comments ? ' and only post the comment' : '' }}</span>
                    </label>
                </div>
                @if ($choices === [])
                    <p class="mt-2 text-xs text-fg-muted">Pilot couldn't read the statuses this ticket can move to from Jira just now. You can still leave the status as it is, or go back and accept the suggestion.</p>
                @endif
                <x-lifna::field-error :messages="$errors->get('target')" />
            </fieldset>
            <div class="flex flex-wrap items-center gap-2">
                <x-lifna::button icon="lucide:send">Send to the ticket</x-lifna::button>
                <x-lifna::button variant="ghost" :href="route('projects.tasks.show', [$project, $task])">Back to the task</x-lifna::button>
            </div>
        </form>
    </x-lifna::card>
</x-layouts.app>
