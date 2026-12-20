<x-lifna::card title="People" id="task-people" padding="p-4" data-task-people>
    <ul class="space-y-2 text-sm">
        <li class="flex items-center gap-2">
            <x-avatar :user="$task->isWaitingForPickup() ? null : $task->creator" class="h-7 w-7 rounded-full bg-accent-soft text-xs font-semibold text-accent-fg" aria-hidden="true" />
            <span class="min-w-0 flex-1">
                @if ($task->isWaitingForPickup())
                    <span class="block text-fg">Nobody yet</span>
                    <span class="block text-xs text-fg-muted">Planned ahead, waiting to be picked up</span>
                @else
                    <span class="block truncate text-fg">{{ $task->creator?->name ?? 'A former member' }}</span>
                    <span class="block text-xs text-fg-muted">{{ $task->isImported() ? 'Picked it up' : 'Started it' }}</span>
                @endif
            </span>
        </li>
        @foreach ($collaborators as $collaborator)
            <li class="flex items-center gap-2" data-collaborator="{{ $collaborator->id }}">
                <x-avatar :user="$collaborator" class="h-7 w-7 rounded-full bg-subtle text-xs font-semibold text-fg-muted" aria-hidden="true" />
                <span class="min-w-0 flex-1">
                    <span class="block truncate text-fg">{{ $collaborator->name }}</span>
                    <span class="block text-xs text-fg-muted">Working on it too</span>
                </span>
                @if ($canShare || $collaborator->is(auth()->user()))
                    <form method="POST" action="{{ route('projects.tasks.collaborators.destroy', [$project, $task, $collaborator]) }}">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="rounded p-1 text-fg-subtle hover:bg-subtle hover:text-fg-muted" title="{{ $collaborator->is(auth()->user()) ? 'Take yourself off this task' : 'Take '.$collaborator->name.' off this task' }}">
                            <iconify-icon icon="lucide:x"></iconify-icon>
                            <span class="sr-only">{{ $collaborator->is(auth()->user()) ? 'Leave this task' : 'Remove '.$collaborator->name }}</span>
                        </button>
                    </form>
                @endif
            </li>
        @endforeach
    </ul>

    @if ($canShare && $shareCandidates->isNotEmpty())
        <form method="POST" action="{{ route('projects.tasks.collaborators.store', [$project, $task]) }}" class="mt-4 space-y-2">
            @csrf
            <label for="collaborator" class="sr-only">Add someone from your team</label>
            <x-lifna::select id="collaborator" name="user_id" required>
                <option value="">Add someone…</option>
                @foreach ($shareCandidates as $candidate)
                    <option value="{{ $candidate->id }}">{{ $candidate->name }}{{ ($restrictedCandidates ?? collect())->contains($candidate->id) ? ' (no access to every repository)' : '' }}</option>
                @endforeach
            </x-lifna::select>
            <x-lifna::button size="sm" variant="secondary" icon="lucide:user-plus" class="w-full">Add to task</x-lifna::button>
        </form>
        @if (($restrictedCandidates ?? collect())->isNotEmpty())
            <p class="mt-2 text-xs text-fg-muted" data-restricted-candidates>GitHub says some people can't read every repository this task works on. You can invite them, but they see only that you invited them until they have access.</p>
        @endif
        <p class="mt-2 text-xs text-fg-muted">People you add can chat with the agent and answer its questions, reviewers included. Approving the plan stays with {{ lcfirst($project->organisation->approversLabel()) }}.</p>
    @endif
</x-lifna::card>
