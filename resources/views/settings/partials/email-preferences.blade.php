{{-- The four email switches (decided 21 Dec 2026). Each kind of news is emailed once, by the switch that fits it best. --}}
@php
    $switches = [
        ['email_when_needed', 'Tasks that need me', 'A plan to approve, a question to answer or a Jira comment to post. Pilot waits '.\App\Services\Tasks\AttentionEmails::DELAY_MINUTES.' minutes first, so nothing is sent if you\'ve already dealt with it.'],
        ['email_review_requests', 'Review requests', 'Someone asks you to review a plan, adds you to a task or mentions you. Sent straight away.'],
        ['email_testing_requests', 'Testing requests', 'Someone asks you to test a change on its preview, or a merged change is ready for testing. Sent straight away.'],
        ['email_failures', 'Failures on my tasks', 'A build or reply fails, or checks keep failing after Pilot\'s automatic fixes, on a task you picked up.'],
    ];
@endphp
<form method="POST" action="{{ route('settings.account.emails') }}" data-email-settings>
    @csrf
    @method('PUT')
    <x-lifna::settings-section id="emails" title="Email" :description="'Sent to '.$user->email.'. You get one email for each thing, never the same news twice. The bell in Pilot only lists what is waiting on you.'" class="scroll-mt-6">
        @foreach ($switches as [$field, $label, $description])
            <x-lifna::settings-row :label="$label" :description="$description" :for="$field">
                <x-lifna::toggle :id="$field" :name="$field" value="1" :checked="(bool) $user->{$field}" aria-describedby="{{ $field }}-description" />
            </x-lifna::settings-row>
        @endforeach
        <x-slot:footer>
            <x-lifna::button size="sm">Save email settings</x-lifna::button>
        </x-slot:footer>
    </x-lifna::settings-section>
</form>
