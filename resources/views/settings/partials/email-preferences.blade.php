{{-- The four email switches (decided 21 Dec 2026). Each kind of news is emailed once, by the switch that fits it best. --}}
@php
    $switches = [
        ['email_when_needed', 'Tasks that need me', 'The agent has questions, or a plan or Jira comment is ready for you. Pilot waits '.\App\Services\Tasks\AttentionEmails::DELAY_MINUTES.' minutes first, so nothing is sent if you\'ve already dealt with it.'],
        ['email_review_requests', 'Review requests', 'Someone asks you to review a plan, adds you to a task or mentions you.'],
        ['email_testing_requests', 'Testing requests', 'Someone asks you to test a change on its preview, or a merged change is ready for testing.'],
        ['email_failures', 'Failures on my tasks', 'A build or reply fails, or checks keep failing after Pilot\'s automatic fixes, on a task you picked up.'],
    ];
@endphp
<form method="POST" action="{{ route('settings.account.emails') }}" class="space-y-4" data-email-settings>
    @csrf
    @method('PUT')
    <fieldset class="space-y-4">
        <legend class="sr-only">Email me about</legend>
        @foreach ($switches as [$field, $label, $description])
            <x-lifna::checkbox :id="$field" :name="$field" value="1" :checked="(bool) $user->{$field}" :label="$label" :description="$description" />
        @endforeach
    </fieldset>
    <p class="text-xs text-fg-muted">You get one email for each thing, never the same news twice. The bell in Pilot only lists what is waiting on you.</p>
    <x-lifna::button variant="secondary" icon="lucide:check">Save email settings</x-lifna::button>
</form>
