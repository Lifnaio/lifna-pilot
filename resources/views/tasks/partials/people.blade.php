<x-lifna::card title="People" data-task-people>
    <ul class="space-y-2 text-sm">
        <li class="flex items-center gap-2">
            <span class="flex h-7 w-7 flex-shrink-0 items-center justify-center rounded-full bg-purple-100 text-xs font-semibold text-purple-800" aria-hidden="true">{{ $task->isWaitingForPickup() ? '?' : mb_strtoupper(mb_substr($task->creator?->name ?? '?', 0, 1)) }}</span>
            <span class="min-w-0 flex-1">
                @if ($task->isWaitingForPickup())
                    <span class="block text-slate-800">Nobody yet</span>
                    <span class="block text-xs text-slate-500">Planned ahead, waiting to be picked up</span>
                @else
                    <span class="block truncate text-slate-800">{{ $task->creator?->name ?? 'A former member' }}</span>
                    <span class="block text-xs text-slate-500">{{ $task->isImported() ? 'Picked it up' : 'Started it' }}</span>
                @endif
            </span>
        </li>
        @foreach ($collaborators as $collaborator)
            <li class="flex items-center gap-2" data-collaborator="{{ $collaborator->id }}">
                <span class="flex h-7 w-7 flex-shrink-0 items-center justify-center rounded-full bg-slate-100 text-xs font-semibold text-slate-700" aria-hidden="true">{{ mb_strtoupper(mb_substr($collaborator->name, 0, 1)) }}</span>
                <span class="min-w-0 flex-1">
                    <span class="block truncate text-slate-800">{{ $collaborator->name }}</span>
                    <span class="block text-xs text-slate-500">Working on it too</span>
                </span>
                @if ($canShare || $collaborator->is(auth()->user()))
                    <form method="POST" action="{{ route('projects.tasks.collaborators.destroy', [$project, $task, $collaborator]) }}">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="rounded p-1 text-slate-400 hover:bg-slate-100 hover:text-slate-700" title="{{ $collaborator->is(auth()->user()) ? 'Take yourself off this task' : 'Take '.$collaborator->name.' off this task' }}">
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
            <select id="collaborator" name="user_id" required class="block w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-purple-700 focus:ring-purple-700">
                <option value="">Add someone…</option>
                @foreach ($shareCandidates as $candidate)
                    <option value="{{ $candidate->id }}">{{ $candidate->name }}</option>
                @endforeach
            </select>
            <x-lifna::button size="sm" variant="secondary" icon="lucide:user-plus" class="w-full">Add to task</x-lifna::button>
        </form>
        <p class="mt-2 text-xs text-slate-500">People you add can chat with the agent and answer its questions, reviewers included. Approving the plan stays with {{ lcfirst($project->organisation->approversLabel()) }}.</p>
    @endif
</x-lifna::card>
