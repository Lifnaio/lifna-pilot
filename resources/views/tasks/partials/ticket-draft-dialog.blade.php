{{-- The ticket as it will be sent. It may draw on the team's conversation, so a person reads it before it leaves Pilot. --}}
@if ($ticketDraft)
    <x-lifna::dialog id="create-ticket" size="lg" :title="'Create '.$ticketDraft['label']" :description="$ticketDraft['note'] ?? 'Pilot wrote this from the task\'s conversation and plan. Check it, and change anything you like, before it leaves Pilot.'" data-ticket-draft data-open-on-load="">
        <form id="ticket-draft-form" method="POST" action="{{ route('projects.tasks.ticket', [$project, $task]) }}" class="space-y-4" data-busy-on-submit>
            @error('ticket')
                <x-lifna::alert tone="danger">{{ $message }}</x-lifna::alert>
            @enderror
            <div>
                @csrf
                <input type="hidden" name="destination" value="{{ $ticketDraft['destination'] }}">
                <x-lifna::label for="ticket-draft-title">Title</x-lifna::label>
                <x-lifna::input id="ticket-draft-title" name="ticket_title" :value="old('ticket_title', $ticketDraft['title'])" :maxlength="\App\Services\Tasks\TicketCreator::MAX_TITLE" required :error="$errors->get('ticket_title')" />
            </div>
            <div>
                <x-lifna::label for="ticket-draft-description">Description</x-lifna::label>
                <x-lifna::textarea id="ticket-draft-description" name="ticket_description" rows="16" :maxlength="\App\Services\Tasks\TicketCreator::MAX_BODY" data-lifna-initial-focus hint="Markdown is kept as formatting. Pilot adds a link back to this task." :error="$errors->get('ticket_description')">{{ old('ticket_description', $ticketDraft['description']) }}</x-lifna::textarea>
            </div>
        </form>
        <x-slot:footer>
            <x-lifna::button variant="secondary" type="button" data-lifna-close>Cancel</x-lifna::button>
            <x-lifna::button icon="lucide:ticket-plus" type="submit" form="ticket-draft-form">Create ticket</x-lifna::button>
        </x-slot:footer>
    </x-lifna::dialog>
@endif
