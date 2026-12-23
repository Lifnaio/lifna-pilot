@php($choosing = $accountChoices->isNotEmpty())
{{-- The tester was asked in Pilot, but the ticket isn't theirs in Jira yet. When Pilot couldn't tell which account is theirs, a person says so: it never goes by name. --}}
<x-task.decision kicker="Not assigned in Jira" tone="danger" :title="$task->external_id.' isn\'t assigned to '.$awaitingTicket->name"
    :lead="($choosing ? 'Pilot can\'t tell for certain which Jira account is theirs. ' : 'Retrying only assigns the ticket. It doesn\'t post the testing notes again. ').$awaitingTicket->name.' is still the tester in Pilot.'" data-ticket-unassigned>
    @if ($choosing)
        <form id="confirm-jira-account" method="POST" action="{{ route('projects.tasks.jira.assign', [$project, $task]) }}" class="space-y-2">
            @csrf
            <input type="hidden" name="tester_id" value="{{ $awaitingTicket->id }}">
            <fieldset class="space-y-1.5">
                <legend class="mb-1 text-xs font-medium text-fg">Which Jira account is {{ $awaitingTicket->name }}'s?</legend>
                @foreach ($accountChoices->map(fn ($one) => [
                    $one['id'], $one['name'],
                    ($one['as'] === 'assignee' ? 'Assigned to ' : 'Reported ').$one['on'].($one['updated'] ? ', updated '.\Illuminate\Support\Carbon::parse($one['updated'])->format('j M') : ''),
                ])->push([\App\Http\Controllers\TaskJiraController::ASSIGN_MYSELF, 'None of these', 'Assign the ticket in Jira yourself']) as [$value, $name, $note])
                    <label class="flex cursor-pointer items-start gap-2.5 rounded-control border border-line px-3 py-2 hover:bg-subtle">
                        <input type="radio" name="account" value="{{ $value }}" class="mt-0.5 border-line-control text-accent focus:ring-accent" required>
                        <span class="min-w-0"><span class="block text-sm text-fg">{{ $name }}</span><span class="block text-xs text-fg-muted">{{ $note }}</span></span>
                    </label>
                @endforeach
            </fieldset>
            <p class="text-xs text-fg-muted">Pilot remembers this for your team. You can remove it on the <a href="{{ route('settings.jira') }}" class="font-medium text-accent-fg hover:underline">Jira page</a>.</p>
        </form>
    @endif
    <x-slot:actions>
        @if ($choosing)
            <x-lifna::button type="submit" form="confirm-jira-account" icon="lucide:user-check" class="max-sm:h-10">Confirm and assign</x-lifna::button>
        @endif
        <form method="POST" action="{{ route('projects.tasks.jira.assign', [$project, $task]) }}">
            @csrf
            <input type="hidden" name="tester_id" value="{{ $awaitingTicket->id }}">
            <x-lifna::button :variant="$choosing ? 'secondary' : 'primary'" icon="lucide:rotate-ccw" class="max-sm:h-10">{{ $choosing ? 'Retry without choosing' : 'Retry assigning in Jira' }}</x-lifna::button>
        </form>
    </x-slot:actions>
</x-task.decision>
