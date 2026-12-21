@php
    $access = app(\App\Services\Tasks\TaskCollaborators::class);
    $everyone = collect([$task->isWaitingForPickup() ? null : $task->creator])->filter()->merge($collaborators);
    $restricted = $everyone->reject(fn ($person) => $access->canOpen($task, $person));
    $repositoryCount = max(1, $repositories->count());
@endphp
{{-- Who is on the task and in what role, as designed. People are added from the composer's add-person button, a plan
     reviewer from the plan card. --}}
<x-task.details-card title="People" id="task-people" data-task-people collapsible :open="false" :summary="trans_choice('{1} :count person|[2,*] :count people', max(1, $everyone->count()))">
    <ul class="space-y-2 px-3.5 py-3">
        <li class="flex items-center gap-2.5 text-sm">
            <x-avatar :user="$task->isWaitingForPickup() ? null : $task->creator" class="h-6 w-6 rounded-full bg-subtle text-2xs font-medium text-fg-muted" aria-hidden="true" />
            <span class="min-w-0 flex-1 truncate text-fg">{{ $task->isWaitingForPickup() ? 'Nobody yet' : ($task->creator?->name ?? 'A former member') }}</span>
            <span class="flex-shrink-0 text-xs text-fg-muted">{{ $task->isWaitingForPickup() ? 'Waiting to be picked up' : 'Owner' }}</span>
        </li>
        @foreach ($collaborators as $collaborator)
            <li class="flex items-center gap-2.5 text-sm" data-collaborator="{{ $collaborator->id }}">
                <x-avatar :user="$collaborator" class="h-6 w-6 rounded-full bg-subtle text-2xs font-medium text-fg-muted" aria-hidden="true" />
                <span class="min-w-0 flex-1 truncate text-fg">{{ $collaborator->name }}</span>
                <span class="flex-shrink-0 text-xs text-fg-muted">{{ $collaborator->id === $task->plan_reviewer_id ? 'Plan reviewer' : 'On the task' }}</span>
                @if ($canShare || $collaborator->is(auth()->user()))
                    <form method="POST" action="{{ route('projects.tasks.collaborators.destroy', [$project, $task, $collaborator]) }}" class="-my-1">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="flex h-8 w-8 items-center justify-center rounded-control text-fg-subtle hover:bg-subtle hover:text-fg-muted" title="{{ $collaborator->is(auth()->user()) ? 'Take yourself off this task' : 'Take '.$collaborator->name.' off this task' }}">
                            <iconify-icon icon="lucide:x" aria-hidden="true"></iconify-icon>
                            <span class="sr-only">{{ $collaborator->is(auth()->user()) ? 'Leave this task' : 'Remove '.$collaborator->name }}</span>
                        </button>
                    </form>
                @endif
            </li>
        @endforeach
    </ul>
    <p class="flex items-start gap-1.5 border-t border-line px-3.5 py-2 text-xs text-fg-muted" data-people-access>
        <iconify-icon icon="lucide:lock" class="mt-0.5 flex-shrink-0 text-xs" aria-hidden="true"></iconify-icon>
        <span>
            @if ($restricted->isEmpty())
                Everyone here can access {{ $repositoryCount === 1 ? 'the repository' : ($repositoryCount === 2 ? 'both repositories' : 'all '.$repositoryCount.' repositories') }}.
            @else
                {{ $restricted->pluck('name')->join(', ', ' and ') }} can't read every repository, so {{ $restricted->count() === 1 ? 'they see' : 'they see' }} only who invited them until GitHub gives them access.
            @endif
        </span>
    </p>
</x-task.details-card>
