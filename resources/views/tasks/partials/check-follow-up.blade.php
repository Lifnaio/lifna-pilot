{{-- A task of its own for a failure this one didn't cause. Once started, the way to it takes the button's place. --}}
@if ($row['followUp'])
    <x-lifna::button :variant="$variant" :size="$size" icon="lucide:arrow-right" class="max-sm:h-10" :href="route('projects.tasks.show', [$row['followUp']->project_id, $row['followUp']])" data-see-follow-up>See follow-up task</x-lifna::button>
@elseif (! $repository->isGitLab() && auth()->user()->can('createTask', $project))
    <form method="POST" action="{{ route('projects.tasks.checks.follow-up', [$project, $task, $repository->id]) }}" data-follow-up-checks>
        @csrf
        <x-lifna::button :variant="$variant" :size="$size" icon="lucide:list-plus" class="max-sm:h-10">Follow up in new task</x-lifna::button>
    </form>
@endif
